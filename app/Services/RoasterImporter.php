<?php

namespace App\Services;

use App\Models\AdminLog;
use App\Models\Roaster;
use App\Models\ScraperRejectionLog;
use App\Services\CoffeeFieldExtractor;
use App\Services\FrenchToEnglish;
use App\Services\OriginGazetteer;
use App\Services\Scraping\AboutPageScraper;
use App\Services\Scraping\FaviconScraper;
use App\Services\Scraping\PlaceholderIcons;
use App\Services\Scraping\RateLimitedException;
use App\Services\Scraping\ScraperRegistry;
use App\Services\Scraping\Shared;
use App\Services\Scraping\ShippingPolicyScraper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class RoasterImporter
{
    /**
     * Coffees fully out of stock for at least this many days are treated as
     * discontinued and soft-removed. Some roasters never unpublish their
     * sold-out products (49th Parallel is the canonical case — they also
     * re-list repeat coffees as brand-new products), so those rows never
     * disappear from the feed and the normal missing-row soft-remove in
     * syncCoffees never fires, ballooning the catalogue with long-dead
     * sold-outs and stale duplicate copies.
     */
    private const STALE_OOS_DAYS = 60;

    private ScraperRegistry $registry;
    private AboutPageScraper $about;
    private ShippingPolicyScraper $shipping;
    private FaviconScraper $favicon;

    public function __construct(
        ?ScraperRegistry $registry = null,
        ?AboutPageScraper $about = null,
        ?ShippingPolicyScraper $shipping = null,
        ?FaviconScraper $favicon = null
    ) {
        $this->registry = $registry ?? new ScraperRegistry();
        $this->about = $about ?? new AboutPageScraper();
        $this->shipping = $shipping ?? new ShippingPolicyScraper();
        $this->favicon = $favicon ?? new FaviconScraper();
    }

    /**
     * Import (or refresh) a roaster from any supported platform URL.
     * Detects platform on first run via ScraperRegistry, caches the result
     * on roasters.platform, and dispatches directly on subsequent runs.
     *
     * On failure it records roasters.last_import_status='error' +
     * last_import_error (so the admin index surfaces it) AND re-throws — the
     * caller (admin action / queued job / cron command) decides how to report.
     */
    public function import(string $url, ?string $name = null, ?string $city = null, ?string $region = null): Roaster
    {
        $name ??= CoffeeTextNormalizer::inferNameFromUrl($url);
        $slug = Str::slug($name);
        $website = Shared::origin($url);

        // Match by slug first (cheap exact match). If that misses, match by
        // website to handle rebrands/renames where the slug shifts but the
        // URL is stable. Without the fallback, a rename creates a duplicate.
        $roaster = Roaster::where('slug', $slug)->first()
            ?: Roaster::where('website', $website)->first();

        if ($roaster) {
            // Only push the new slug if no OTHER roaster already owns it
            // (defensive: avoids the unique-constraint crash if the user
            // already manually created a row with the new slug).
            $newSlug = Roaster::where('slug', $slug)->where('id', '!=', $roaster->id)->exists()
                ? $roaster->slug
                : $slug;

            $roaster->fill([
                'name' => $name,
                'slug' => $newSlug,
                'city' => $city ?? $roaster->city ?? 'Unknown',
                'region' => $region ?? $roaster->region,
                'website' => $website,
                'is_active' => true,
            ])->save();
        } else {
            $roaster = Roaster::create([
                'slug' => $slug,
                'name' => $name,
                'city' => $city ?? 'Unknown',
                'region' => $region,
                'website' => $website,
                'has_shipping' => true,
                'is_active' => true,
            ]);
        }

        try {
            $scraper = $this->registry->detect($website, $roaster->platform);
            $coffees = $scraper->fetch($website);
        } catch (RateLimitedException $e) {
            // Tonight's run tripped the platform's per-IP throttle. That says
            // nothing about this roaster, so leave last_import_status, the
            // error text and the failure streak exactly as they were — a 429
            // must not read as "failing" in the ops email or start the
            // auto-deactivation clock. The nightly command defers and retries.
            AdminLog::warning('import.roaster.rate_limited', "Import skipped (rate limited): {$roaster->name} — {$e->getMessage()}", [
                'roaster_id' => $roaster->id, 'website' => $website, 'retry_after' => $e->retryAfterSeconds,
            ]);
            throw $e;
        } catch (\Throwable $e) {
            // Stale-cache recovery: a CACHED platform that now hard-errors
            // (e.g. Shopify /products.json 404 after the roaster migrated to
            // Squarespace) is a strong signal the cache is wrong. Try a fresh
            // re-detect before recording failure; adopt it only if a
            // different, more-specific platform actually returns coffees.
            $recovered = $roaster->platform
                ? $this->attemptRedetect($roaster, $website, $roaster->platform)
                : null;
            if ($recovered === null) {
                $roaster->forceFill([
                    'last_imported_at' => Carbon::now(),
                    'last_import_status' => 'error',
                    'last_import_error' => $e->getMessage(),
                    // Stamp the start of the failure streak once; leave it be
                    // on subsequent failures so the 7-day dead-domain window
                    // measures from the FIRST failure.
                    'import_failing_since' => $roaster->import_failing_since ?? Carbon::now(),
                ])->save();
                AdminLog::error('import.roaster.failed', "Import failed: {$roaster->name} — {$e->getMessage()}", [
                    'roaster_id' => $roaster->id, 'website' => $website,
                ]);
                throw $e;
            }
            [$scraper, $coffees] = $recovered;
        }

        // Self-healing platform re-detection: a cached platform that fetched
        // EMPTY (no error, just nothing) can also be stale — Prototype was
        // cached as 'generic' but is really Squarespace, so every import
        // returned zero coffees. Re-probe fresh and switch if a more-specific
        // platform yields a real catalog. Skipped on first import (no cache),
        // where detect() already probed fresh.
        if (empty($coffees) && $roaster->platform) {
            $recovered = $this->attemptRedetect($roaster, $website, $roaster->platform);
            if ($recovered !== null) {
                [$scraper, $coffees] = $recovered;
            }
        }

        // Persist the detected platform on first successful fetch.
        if (!$roaster->platform) {
            $roaster->platform = $scraper->platformKey();
        }

        // Backfill description from the about/homepage og:description ONLY when
        // there's no admin override. Best-effort; failure here doesn't block.
        if (!$roaster->description) {
            try {
                $blurb = $this->about->fetch($website);
                if ($blurb) {
                    $roaster->description = $blurb;
                }
            } catch (\Throwable) {
                // ignore — about-page scraping is best-effort
            }
        }

        // Backfill favicon when missing, or when the stored one is a platform
        // default / parked-domain logo (PlaceholderIcons). Cheap one-shot HTML
        // scrape; null result falls through to Google's S2 service at API
        // render time. A real icon, scraped or set in the admin, is kept.
        $placeholder = PlaceholderIcons::isPlaceholder($roaster->favicon_url);
        if (!$roaster->favicon_url || $placeholder) {
            try {
                $fav = $this->favicon->fetch($website);
                if ($fav) {
                    $roaster->favicon_url = $fav;
                } elseif ($placeholder) {
                    $roaster->favicon_url = null;
                }
            } catch (\Throwable) {
                // best-effort — never block the import on icon scraping
            }
        }

        // Backfill shipping policy when missing. Heuristic regex over the
        // /policies/shipping-policy or /shipping page. Admin can override
        // anything — we never overwrite existing non-null values.
        try {
            $sp = $this->shipping->fetch($website);
            if ($roaster->shipping_cost === null && $sp['shipping_cost'] !== null) {
                $roaster->shipping_cost = $sp['shipping_cost'];
            }
            if ($roaster->free_shipping_over === null && $sp['free_shipping_over'] !== null) {
                $roaster->free_shipping_over = $sp['free_shipping_over'];
            }
            if (!$roaster->shipping_notes && $sp['shipping_notes']) {
                $roaster->shipping_notes = Shared::sanitizeUtf8($sp['shipping_notes']);
            }
        } catch (\Throwable) {
            // shipping scrape is best-effort
        }

        $this->syncCoffees($roaster, $coffees);
        $this->pruneStaleOutOfStock($roaster);

        // A response (even an empty catalog) means the domain is alive — end
        // any failure streak so the dead-domain timer resets.
        $roaster->forceFill([
            'last_imported_at' => Carbon::now(),
            'last_import_status' => empty($coffees) ? 'empty' : 'success',
            'last_import_error' => null,
            'import_failing_since' => null,
        ])->save();

        if (empty($coffees)) {
            AdminLog::warning('import.roaster.empty', "Import returned no coffees: {$roaster->name}", [
                'roaster_id' => $roaster->id, 'platform' => $roaster->platform,
            ]);
        } else {
            AdminLog::info('import.roaster.finished', "Imported {$roaster->name}: " . count($coffees) . ' coffees', [
                'roaster_id' => $roaster->id, 'platform' => $roaster->platform,
                'coffees' => count($coffees),
            ]);
        }

        return $roaster->fresh('coffees.variants');
    }

    /**
     * Re-probe the platform from scratch and adopt it ONLY if a different,
     * more-specific platform actually returns a non-empty catalog. Used to
     * self-heal a stale roasters.platform cache (e.g. a roaster migrated
     * Shopify→Squarespace, or was seeded as 'generic' before a dedicated
     * scraper could handle it).
     *
     * Returns [$scraper, $coffees] on a successful heal, or null to leave the
     * cached platform untouched. We deliberately refuse to heal toward
     * 'generic': GenericHtmlScraper::canHandle() always returns true, so a
     * fresh detect falling through to 'generic' just means "no dedicated
     * platform matched right now" — adopting it during a transient
     * Shopify/Woo outage would wrongly erase a good cached platform.
     *
     * @return array{0: \App\Services\Scraping\RoasterScraper, 1: array}|null
     */
    private function attemptRedetect(Roaster $roaster, string $website, string $currentPlatform): ?array
    {
        try {
            $fresh = $this->registry->detect($website, null);
        } catch (\Throwable) {
            return null;
        }

        $freshKey = $fresh->platformKey();
        if ($freshKey === $currentPlatform || $freshKey === 'generic') {
            return null;
        }

        try {
            $coffees = $fresh->fetch($website);
        } catch (\Throwable) {
            return null;
        }
        if (empty($coffees)) {
            return null;
        }

        $roaster->platform = $freshKey;
        return [$fresh, $coffees];
    }

    /**
     * Reconcile this roaster's coffees with the freshly-scraped set.
     *
     * Q1+Q2 invariant: user tastings/wishlists (FK on coffee_id) must survive
     * a re-import. So:
     *  - Match each scraped coffee to an existing row by (roaster_id, source_id).
     *  - If that misses, fall back to a case-insensitive (roaster_id, name)
     *    match against legacy rows whose source_id is NULL (older code paths
     *    didn't populate it). Re-binding lets the fresh import backfill
     *    source_id onto the existing row instead of creating a duplicate.
     *  - If found: update it in place; clear removed_at if previously soft-removed.
     *  - If not found: create a new row.
     *  - Coffees that existed before this run but didn't appear in the fetch
     *    (matched by neither source_id nor name): set removed_at to the
     *    current timestamp (soft-remove). The row stays; foreign keys hold.
     *
     * Variants don't have user FKs (tastings link to the coffee, not the
     * variant), so they keep the simpler delete-and-recreate per coffee.
     */
    private function syncCoffees(Roaster $roaster, array $coffees): void
    {
        $now = Carbon::now();
        // ALL existing coffees (including NULL source_id) keyed by id so we
        // can track which rows the run touched and soft-remove the rest.
        $existing = $roaster->coffees()->get()->keyBy('id');
        $touchedIds = [];

        // SAFETY: if the scraper returned nothing AND the roaster already has
        // a catalog, do nothing. An empty fetch is almost always a transient
        // failure (DNS blip, rate limit, platform-shape shift, password-
        // protected suddenly) and we should NOT wipe an entire roaster's
        // catalog over one bad poll. The importer's `last_import_status`
        // already records 'empty' so the admin surface flags this for
        // investigation; meanwhile users keep seeing the inventory.
        if (empty($coffees) && $existing->isNotEmpty()) {
            return;
        }

        // Trust#9: rejection logs are a snapshot of the LATEST import, not a
        // growing daily-cron history. Clear this roaster's prior rows here —
        // after the empty-fetch guard so a transient empty poll doesn't wipe
        // the breadcrumbs — then syncVariants re-logs whatever it drops below.
        // Remember when each drop was first seen / whether an operator reviewed
        // it, keyed by (coffee, bag size, reason), so the fresh rows below keep
        // that history and the ops email can tell "new today" from "ongoing".
        $this->priorRejections = ScraperRejectionLog::where('roaster_id', $roaster->id)->get()
            ->keyBy(fn (ScraperRejectionLog $row) => $row->identity());
        ScraperRejectionLog::where('roaster_id', $roaster->id)->delete();

        foreach ($coffees as $c) {
            $sourceId = (string) ($c['source_id'] ?? '');
            $name = (string) ($c['name'] ?? '');

            // 1) source_id match (fast path, stable across renames).
            $row = $sourceId !== ''
                ? $existing->first(fn ($r) => (string) $r->source_id === $sourceId)
                : null;

            // 2) Name fallback for legacy NULL-source_id rows. Case-insensitive
            //    so import-time title-case fixups don't fork the row. Skip
            //    rows already claimed in this run by another scraped coffee.
            if (!$row && $name !== '') {
                $row = $existing->first(fn ($r) =>
                    $r->source_id === null
                    && !isset($touchedIds[$r->id])
                    && strcasecmp((string) $r->name, $name) === 0
                );
            }

            $upserted = $this->upsertCoffee($roaster, $c, $row);
            $touchedIds[$upserted->id] = true;
        }

        // Soft-remove anything that existed before this run but wasn't
        // touched — covers both vanished source_id rows AND legacy
        // NULL-source_id rows whose name no longer matches any scraped
        // product (the Costa Rican Tarrazú class of stale entry).
        foreach ($existing as $coffee) {
            if (isset($touchedIds[$coffee->id])) continue;
            if ($coffee->removed_at === null) {
                $coffee->forceFill(['removed_at' => $now])->save();
            }
        }
    }

    /**
     * Soft-remove coffees that have been FULLY out of stock for at least
     * STALE_OOS_DAYS. The missing-row soft-remove in syncCoffees only fires
     * when a product vanishes from the feed; roasters that keep their
     * sold-outs published (and re-list repeats as new products) defeat it, so
     * their catalogue accumulates long-dead coffees and stale duplicate copies.
     *
     * A coffee qualifies when every variant is out of stock AND the most recent
     * variant stock change (in_stock_changed_at — stamped whenever stock flips)
     * is older than the cutoff. The remove is SOFT (removed_at), so user
     * tastings survive and a genuine restock un-removes the row on the next
     * import. This also clears the old copy of a re-listed coffee while leaving
     * the current one in place.
     */
    private function pruneStaleOutOfStock(Roaster $roaster): void
    {
        $cutoff = Carbon::now()->subDays(self::STALE_OOS_DAYS);

        foreach ($roaster->coffees()->whereNull('removed_at')->with('variants')->get() as $coffee) {
            $variants = $coffee->variants;

            // No variants, or any variant still in stock → not a stale
            // sold-out; leave it alone.
            if ($variants->isEmpty() || $variants->contains(fn ($v) => $v->in_stock)) {
                continue;
            }

            // It became fully out of stock at its most recent variant
            // stock-change. No timestamp anywhere → no staleness signal, keep.
            $lastChange = $variants->pluck('in_stock_changed_at')->filter()->max();
            if ($lastChange && $lastChange->lessThan($cutoff)) {
                $coffee->forceFill(['removed_at' => Carbon::now()])->save();
            }
        }
    }

    private function upsertCoffee(Roaster $roaster, array $c, ?\App\Models\Coffee $existing): \App\Models\Coffee
    {
        // Translate French → English up front so all downstream
        // extraction + cleaning sees a uniform English string.
        $rawDescription = FrenchToEnglish::translate((string) ($c['description'] ?? ''));
        if (isset($c['name'])) $c['name'] = FrenchToEnglish::translate($c['name']);
        if (isset($c['tasting_notes'])) $c['tasting_notes'] = FrenchToEnglish::translate($c['tasting_notes']);

        // Run extractors against the RAW description first — cleanDescription
        // strips labelled blocks ("Tasting Notes:", "Process:", etc.) and
        // running the extractors on the cleaned output would miss everything.
        // Description first (richest, labelled), then notes many roasters put
        // in the title itself ("Guji – Blueberry, Jasmine"), then flavour
        // tags — each gated so a miss returns null rather than a guess.
        $extractedNotes = CoffeeTextNormalizer::extractTastingNotes($rawDescription)
            ?? CoffeeFieldExtractor::extractTastingNotesFromTitle($c['name'] ?? null)
            ?? CoffeeFieldExtractor::extractTastingNotesFromTags(is_array($c['tags'] ?? null) ? $c['tags'] : []);
        $extractedVarietal = CoffeeFieldExtractor::extractVarietal($rawDescription)
            ?? CoffeeFieldExtractor::extractVarietal($c['name'] ?? '');
        $extractedProcess = CoffeeFieldExtractor::extractProcess($rawDescription)
            ?? CoffeeFieldExtractor::extractProcess($c['name'] ?? '');
        $extractedRoast = CoffeeFieldExtractor::extractRoastLevel($rawDescription)
            ?? CoffeeFieldExtractor::extractRoastLevel($c['name'] ?? '');
        $extractedElevation = CoffeeFieldExtractor::extractElevation($rawDescription);

        // NOW clean for storage/display.
        $description = CoffeeTextNormalizer::cleanDescription($rawDescription);

        // Normalize an empty platform id to NULL. Storing '' lets a second
        // id-less product on the same roaster collide on the
        // (roaster_id, source_id) UNIQUE index and abort the entire sync;
        // NULLs are distinct in that index, so id-less products coexist and
        // route through the name-fallback match instead.
        $sourceId = $c['source_id'] ?? null;
        if ($sourceId === '') {
            $sourceId = null;
        }

        $payload = [
            'source_id' => $sourceId,
            'name' => CoffeeTextNormalizer::cleanCoffeeName($c['name']),
            // Honor a scraper-provided origin (the documented contract key in
            // docs/developer-guide.md) before falling back to title inference
            // — previously inference silently overwrote it (review P3).
            'origin' => ($c['origin'] ?? null) ?: CoffeeTextNormalizer::inferOrigin($c['name']),
            'description' => $description,
            'tasting_notes' => ($c['tasting_notes'] ?? null) ?: $extractedNotes,
            'process' => ($c['process'] ?? null) ?: $extractedProcess,
            'varietal' => ($c['varietal'] ?? null) ?: $extractedVarietal,
            'roast_level' => ($c['roast_level'] ?? null) ?: $extractedRoast,
            'elevation_meters' => $extractedElevation,
            // Scheme-validate scraped URLs (only http(s) survive) — they render
            // as href/src in the SPA, so a javascript:/data: URL would be XSS.
            'product_url' => Shared::safeHttpUrl($c['product_url'] ?? null),
            'image_url' => Shared::safeHttpUrl($c['image_url'] ?? null),
            'is_blend' => $c['is_blend'] ?? false,
            'removed_at' => null, // un-remove if it had been soft-removed
        ];

        // Sanitize every user-visible string field. Audits on the live API
        // surfaced 43 fields with leading/trailing whitespace, 31 with
        // multi-spaces, 15 with literal "&amp;", 9 with curly apostrophes —
        // all of which sanitizeText fixes in one pass. Skipped: description
        // (already runs through cleanDescription), URLs, source_id, removed_at.
        $textFields = ['tasting_notes', 'process', 'varietal', 'roast_level', 'origin'];
        foreach ($textFields as $f) {
            if (is_string($payload[$f] ?? null) && $payload[$f] !== '') {
                $sanitized = CoffeeTextNormalizer::sanitizeText($payload[$f]);
                $payload[$f] = $sanitized === '' ? null : $sanitized;
            }
        }

        // Scrub bad bytes out of every string field — scraped product
        // feeds occasionally return Latin-1 / Windows-1252 / mixed
        // encodings whose raw bytes break json_encode at read time.
        // No-op on clean UTF-8; replaces invalid sequences with U+FFFD.
        $payload = array_map(
            fn ($v) => is_string($v) ? Shared::sanitizeUtf8($v) : $v,
            $payload
        );

        if ($existing) {
            $existing->fill($payload)->save();
            $coffee = $existing;
        } else {
            $coffee = $roaster->coffees()->create($payload);
        }

        $this->syncVariants($coffee, $c['variants'] ?? [], $c['product_url'] ?? $roaster->website);

        // Keep the indexed best_cents_per_gram (used for DB-side sort/filter on
        // /api/coffees) in lockstep with the freshly-synced variant prices.
        $coffee->load('variants');
        $coffee->refreshBestCentsPerGram();

        return $coffee;
    }

    /**
     * ¢/g band for a retail bag. Canadian specialty coffee runs roughly 3.5¢/g
     * (cheapest commodity) to 200¢/g (rare Geisha lots). Below the floor is
     * almost always a misread bag size; above the ceiling is a sample or a
     * portion pack.
     */
    public const CPG_MIN = 2.5;
    /**
     * Bulk bags legitimately price lower per gram — 3 kg office bags and 5 lb
     * café bags run 2.2–2.4¢/g at real roasters — so from 2 lb up the floor
     * drops. Kept above 1¢/g, where genuine mis-parses cluster.
     */
    public const CPG_MIN_BULK = 1.5;
    public const BULK_GRAMS = 907;
    public const CPG_MAX = 250;
    /**
     * Sibling consistency: a variant that claims at least this many times the
     * grams of another variant of the SAME coffee for no more money is a unit
     * mis-parse ("200 g" read as 2 kg), not a bargain. No real roaster sells
     * 4× the coffee for the same price.
     */
    public const SIBLING_GRAMS_RATIO = 4.0;
    public const SIBLING_PRICE_SLACK = 1.1;

    /** Prior snapshot of this roaster's rejections, keyed by identity, for history carry-over. */
    private \Illuminate\Support\Collection $priorRejections;

    public static function cpgFloor(int $grams): float
    {
        return $grams >= self::BULK_GRAMS ? self::CPG_MIN_BULK : self::CPG_MIN;
    }

    /**
     * Upsert variants by (coffee_id, bag_weight_grams). Tracks in_stock
     * transitions on in_stock_changed_at so Q14's restock-alerts cron
     * can find OOS→in-stock deltas.
     *
     * Variants that no longer appear in the import are deleted (no FK
     * from anywhere else points at variants — tastings link to coffees).
     */
    private function syncVariants(\App\Models\Coffee $coffee, array $scrapedVariants, ?string $purchaseLink): void
    {
        $existing = $coffee->variants()->get()->keyBy('bag_weight_grams');
        $now = Carbon::now();
        $seen = [];

        // Reference siblings for the consistency check below: priced, sized,
        // and inside their own ¢/g band — a variant that is itself garbage
        // ($30 for "10 g") must not indict the good ones.
        $siblings = [];
        foreach ($scrapedVariants as $i => $v) {
            $g = (int) ($v['grams'] ?? 0);
            $pr = (float) ($v['price'] ?? 0);
            if ($g > 0 && $pr > 0) {
                $c = ($pr / $g) * 100;
                if ($c >= self::cpgFloor($g) && $c <= self::CPG_MAX) {
                    $siblings[$i] = ['grams' => $g, 'price' => $pr];
                }
            }
        }

        foreach ($scrapedVariants as $i => $v) {
            $grams = $v['grams'];
            $price = (float) ($v['price'] ?? 0);
            if ($price <= 0) {
                // defense in depth — never persist $0 variants; log so a feed
                // that suddenly reports every price as 0 is visible (Trust#9).
                $this->logRejection($coffee, ScraperRejectionLog::REASON_PRICE_NON_POSITIVE, [
                    'price' => $v['price'] ?? null,
                    'grams' => $grams,
                    'source_size_label' => $v['source_size_label'] ?? null,
                    'suspected' => $this->suspectCause($coffee->name, $grams, null, ScraperRejectionLog::REASON_PRICE_NON_POSITIVE),
                ]);
                continue;
            }
            if ($grams > 0) {
                $cpg = ($price / $grams) * 100;
                $floor = self::cpgFloor((int) $grams);
                if ($cpg < $floor || $cpg > self::CPG_MAX) {
                    $this->logRejection($coffee, ScraperRejectionLog::REASON_CPG_OUT_OF_BAND, [
                        'price' => $v['price'] ?? null,
                        'grams' => $grams,
                        'cpg' => round($cpg, 1),
                        'floor' => $floor,
                        'source_size_label' => $v['source_size_label'] ?? null,
                        'suspected' => $this->suspectCause($coffee->name, (int) $grams, $cpg, ScraperRejectionLog::REASON_CPG_OUT_OF_BAND),
                    ]);
                    continue;
                }
                // Inside the band, but implausible next to its own siblings:
                // ≥4× the grams of another size for no more money. A 3 kg bag at
                // half the ¢/g of the 250 g is normal; one at a tenth is a
                // mis-parse, and the flat band alone can't see it.
                $ref = $this->cheaperSmallerSibling($siblings, $i, (int) $grams, $price);
                if ($ref !== null) {
                    $this->logRejection($coffee, ScraperRejectionLog::REASON_CPG_INCONSISTENT, [
                        'price' => $v['price'] ?? null,
                        'grams' => $grams,
                        'cpg' => round($cpg, 1),
                        'sibling_grams' => $ref['grams'],
                        'sibling_price' => $ref['price'],
                        'source_size_label' => $v['source_size_label'] ?? null,
                        'suspected' => ScraperRejectionLog::SUSPECT_UNIT_ERROR,
                    ]);
                    continue;
                }
            }
            $newInStock = (bool) ($v['available'] ?? true);
            $seen[$grams] = true;
            // Per-variant link from the scraper (Shopify ?variant=<id> pattern)
            // takes precedence; fall back to the coffee-level URL otherwise.
            // Scheme-validated — this renders as the "Buy" href in the SPA.
            $variantLink = Shared::safeHttpUrl($v['purchase_link'] ?? $purchaseLink);

            $row = $existing->get($grams);
            if ($row) {
                $stockTransitioned = $row->in_stock !== $newInStock;
                $row->fill([
                    'price' => $v['price'],
                    'in_stock' => $newInStock,
                    'purchase_link' => $variantLink,
                    'source_size_label' => $v['source_size_label'] ?? null,
                ]);
                if ($stockTransitioned) {
                    $row->in_stock_changed_at = $now;
                }
                $row->save();
            } else {
                $coffee->variants()->create([
                    'bag_weight_grams' => $grams,
                    'source_size_label' => $v['source_size_label'] ?? null,
                    'price' => $v['price'],
                    'in_stock' => $newInStock,
                    'in_stock_changed_at' => $now,  // first-seen counts as a transition
                    'purchase_link' => $variantLink,
                ]);
            }
        }

        // Variants that vanished from the import — drop them.
        $existing->reject(fn ($v) => isset($seen[$v->bag_weight_grams]))
            ->each(fn ($v) => $v->delete());
    }

    /**
     * The sibling that proves variant $i is a mis-parse: one with far fewer
     * grams that costs at least as much. Null when no such sibling exists.
     *
     * @param  array<int, array{grams:int, price:float}>  $siblings
     * @return array{grams:int, price:float}|null
     */
    private function cheaperSmallerSibling(array $siblings, int $i, int $grams, float $price): ?array
    {
        foreach ($siblings as $j => $s) {
            if ($j === $i) {
                continue;
            }
            if ($grams >= $s['grams'] * self::SIBLING_GRAMS_RATIO && $price <= $s['price'] * self::SIBLING_PRICE_SLACK) {
                return $s;
            }
        }

        return null;
    }

    /**
     * Best guess at WHY a variant tripped the gate, so the ops email can say
     * "probably not coffee" or "probably a bag-size mis-parse" instead of
     * leaving the operator to work it out from the numbers every morning.
     */
    private function suspectCause(string $coffeeName, ?int $grams, ?float $cpg, string $reason): string
    {
        if ($reason === ScraperRejectionLog::REASON_CPG_INCONSISTENT) {
            return ScraperRejectionLog::SUSPECT_UNIT_ERROR;
        }
        if (Shared::looksLikeNonCoffeeName($coffeeName)) {
            return ScraperRejectionLog::SUSPECT_NON_COFFEE;
        }
        if ($cpg !== null && $cpg > self::CPG_MAX) {
            return ($grams !== null && $grams <= 100)
                ? ScraperRejectionLog::SUSPECT_SAMPLE_OR_PORTION
                : ScraperRejectionLog::SUSPECT_UNIT_ERROR;
        }
        if ($cpg !== null && $cpg < 1.0) {
            return ScraperRejectionLog::SUSPECT_UNIT_ERROR;
        }
        if ($grams !== null && $grams >= self::BULK_GRAMS && $cpg !== null) {
            return ScraperRejectionLog::SUSPECT_BULK_PRICING;
        }

        return ScraperRejectionLog::SUSPECT_UNKNOWN;
    }

    /**
     * Trust#9: record one dropped variant. Best-effort — telemetry must never
     * break an import, so a write failure here is swallowed. coffee_name is
     * snapshotted alongside the FK so the log reads cleanly even if the coffee
     * is later removed or renamed. first_seen_at / reviewed_at are carried
     * over from the previous snapshot for the same (coffee, size, reason).
     */
    private function logRejection(\App\Models\Coffee $coffee, string $reason, array $context): void
    {
        try {
            $prior = ($this->priorRejections ?? collect())
                ->get(ScraperRejectionLog::identityKey($coffee->id, $context['grams'] ?? null, $reason));

            ScraperRejectionLog::create([
                'roaster_id' => $coffee->roaster_id,
                'coffee_id' => $coffee->id,
                'coffee_name' => $coffee->name,
                'reason' => $reason,
                'context' => $context,
                'first_seen_at' => $prior?->first_seen_at ?? $prior?->created_at ?? Carbon::now(),
                'reviewed_at' => $prior?->reviewed_at,
            ]);
        } catch (\Throwable) {
            // never let a telemetry write abort the catalog sync
        }
    }

}

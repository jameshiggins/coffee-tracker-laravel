<?php

namespace App\Services;

use App\Models\Roaster;
use App\Models\ScraperRejectionLog;
use App\Services\Scraping\PlaceholderIcons;
use Illuminate\Support\Carbon;

/**
 * Trust#2: roll the directory's data-quality signals into one structured
 * report for the weekly ops digest. Composes the per-concern tools built for
 * Trust#6/#7/#9 plus the import-status columns (Trust#1):
 *
 *   imports     — last-import outcome across active roasters (success / empty /
 *                 error / never) and how many have gone stale.
 *   rejections  — variants the importer dropped at the sanity gate (Trust#9),
 *                 totalled, broken down by reason, with the worst offenders.
 *   duplicates  — likely-duplicate roaster counts (Trust#7).
 *   addresses   — address-quality bucket counts and names (Trust#6).
 *   icons       — roasters whose avatar is a builder default or parked-domain logo.
 *   deltas      — change in each headline number since last week's digest.
 *
 * Pure read: builds a plain array, mutates nothing.
 */
class DataQualityReport
{
    /** Cap the itemized dropped-bean list so a runaway feed can't bloat the email. */
    public const MAX_REJECTION_ITEMS = 50;

    /** Cap each named roaster list (empty imports, address gaps, ...). */
    public const MAX_NAMES = 30;

    public function __construct(
        private DuplicateRoasterDetector $duplicates = new DuplicateRoasterDetector(),
        private AddressQualityChecker $addresses = new AddressQualityChecker(),
    ) {
    }

    /**
     * @param  array|null  $previous  last week's counts() snapshot, for the
     *                                week-over-week change on each number.
     */
    public function build(int $staleDays = 7, ?array $previous = null): array
    {
        $staleCutoff = Carbon::now()->subDays($staleDays);

        // --- Imports (Trust#1) -------------------------------------------------
        $total = Roaster::where('is_active', true)->count();
        $success = Roaster::where('is_active', true)->where('last_import_status', 'success')->count();
        $empty = Roaster::where('is_active', true)->where('last_import_status', 'empty')->count();
        $error = Roaster::where('is_active', true)->where('last_import_status', 'error')->count();
        $never = Roaster::where('is_active', true)->whereNull('last_imported_at')->count();
        $stale = Roaster::where('is_active', true)
            ->whereNotNull('last_imported_at')
            ->where('last_imported_at', '<', $staleCutoff)
            ->count();

        // Names behind the counts, so the digest says WHICH roasters.
        $names = fn ($q) => $q->orderBy('name')->limit(self::MAX_NAMES)->get(['name', 'slug'])
            ->map(fn (Roaster $r) => ['name' => $r->name, 'slug' => $r->slug])->all();
        $active = fn () => Roaster::where('is_active', true);
        $importLists = [
            'empty' => $names($active()->where('last_import_status', 'empty')),
            'error' => $names($active()->where('last_import_status', 'error')),
            'never' => $names($active()->whereNull('last_imported_at')),
            'stale' => $names($active()->whereNotNull('last_imported_at')->where('last_imported_at', '<', $staleCutoff)),
        ];

        // --- Icons: avatars showing a site builder's or parking page's logo ---
        $placeholderIcons = $active()->whereNotNull('favicon_url')->orderBy('name')->get(['name', 'slug', 'favicon_url'])
            ->filter(fn (Roaster $r) => PlaceholderIcons::isPlaceholder($r->favicon_url))
            ->map(fn (Roaster $r) => ['name' => $r->name, 'slug' => $r->slug, 'favicon_url' => $r->favicon_url])
            ->values()->all();

        // --- Rejections (Trust#9) ---------------------------------------------
        // The table is a snapshot of the latest import per roaster, so these
        // are "currently outstanding" drops rather than a historical tally.
        // Reviewed rows (an operator looked and said "that's fine") stay out of
        // the counts and the list; they're reported as a single hidden tally.
        $rejectionTotal = ScraperRejectionLog::unreviewed()->count();
        $rejectionReviewed = ScraperRejectionLog::reviewed()->count();
        $rejectionByReason = ScraperRejectionLog::unreviewed()
            ->selectRaw('reason, COUNT(*) as cnt')
            ->groupBy('reason')
            ->pluck('cnt', 'reason')
            ->map(fn ($c) => (int) $c)
            ->all();
        $rejectionTopRoasters = ScraperRejectionLog::unreviewed()
            ->selectRaw('roaster_id, COUNT(*) as cnt')
            ->groupBy('roaster_id')
            ->orderByDesc('cnt')
            ->limit(5)
            ->with('roaster:id,name')
            ->get()
            ->map(fn ($row) => [
                'roaster' => $row->roaster?->name ?? "#{$row->roaster_id}",
                'count' => (int) $row->cnt,
            ])
            ->all();

        // --- Duplicates (Trust#7) ---------------------------------------------
        $dup = $this->duplicates->detect(
            Roaster::where('is_active', true)->get(['id', 'name', 'slug', 'website', 'is_active'])
        );

        // --- Addresses (Trust#6) ----------------------------------------------
        $addr = $this->addresses->check(
            Roaster::where('is_active', true)->get([
                'id', 'name', 'slug', 'city', 'region', 'latitude', 'longitude',
                'address_source', 'street_address', 'postal_code', 'address_verified_at', 'is_online_only',
            ])
        );

        $report = [
            'generated_at' => Carbon::now()->toIso8601String(),
            'window_days' => $staleDays,
            'imports' => [
                'total' => $total,
                'success' => $success,
                'empty' => $empty,
                'error' => $error,
                'never' => $never,
                'stale' => $stale,
                'lists' => $importLists,
            ],
            'icons' => [
                'placeholder' => $placeholderIcons,
            ],
            'rejections' => [
                'total' => $rejectionTotal,
                'reviewed' => $rejectionReviewed,
                'by_reason' => $rejectionByReason,
                'top_roasters' => $rejectionTopRoasters,
                // Itemized dropped beans (name + reason + offending numbers) so
                // the digest names WHICH beans were dropped, not just how many.
                'items' => ScraperRejectionLog::itemizedSnapshot(self::MAX_REJECTION_ITEMS),
            ],
            'duplicates' => [
                'host_groups' => count($dup['host_groups']),
                'name_groups' => count($dup['name_groups']),
                'similar_pairs' => count($dup['similar_pairs']),
            ],
            'addresses' => [
                'flagged' => $addr['flagged'],
                'buckets' => array_map('count', $addr['buckets']),
                'names' => array_map(fn ($rows) => array_map(
                    fn ($r) => ['name' => $r['name'], 'slug' => $r['slug']],
                    array_slice($rows, 0, self::MAX_NAMES)
                ), $addr['buckets']),
                'online_only' => $addr['online_only'],
                'ok' => $addr['ok'],
            ],
        ];

        // Change since last week's digest, per number (null when no baseline).
        $now = $this->counts($report);
        $report['deltas'] = $previous
            ? array_map(fn ($k) => isset($previous[$k]) ? $now[$k] - $previous[$k] : null, array_combine(array_keys($now), array_keys($now)))
            : null;

        return $report;
    }

    /** The headline numbers, saved after each send as next week's baseline. */
    public function counts(array $report): array
    {
        return [
            'success' => $report['imports']['success'],
            'empty' => $report['imports']['empty'],
            'error' => $report['imports']['error'],
            'never' => $report['imports']['never'],
            'stale' => $report['imports']['stale'],
            'rejections' => $report['rejections']['total'],
            'address_flagged' => $report['addresses']['flagged'],
            'placeholder_icons' => count($report['icons']['placeholder']),
        ];
    }

    /** True when the report surfaces anything an operator should act on. */
    public function hasIssues(array $report): bool
    {
        return $report['imports']['error'] > 0
            || $report['imports']['empty'] > 0
            || $report['imports']['stale'] > 0
            || $report['imports']['never'] > 0
            || $report['rejections']['total'] > 0
            || $report['duplicates']['host_groups'] > 0
            || $report['duplicates']['name_groups'] > 0
            || $report['duplicates']['similar_pairs'] > 0
            || $report['addresses']['flagged'] > 0
            || count($report['icons']['placeholder'] ?? []) > 0;
    }
}

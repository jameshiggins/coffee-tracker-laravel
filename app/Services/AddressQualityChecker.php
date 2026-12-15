<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Trust#6: read-only audit of how good each roaster's map placement is.
 *
 * Online-only roasters are excluded — they intentionally have no address. Every
 * other (physical) roaster is sorted into exactly ONE bucket via a most-severe-
 * wins cascade:
 *
 *   junk_street    street_address holds scraped page text rather than an
 *                  address (e.g. "Our Coffee, Our Cups, Wholesale, Shop,
 *                  Terms of Service, ... 6782 Veyaness Rd"): website nav
 *                  links the address scraper swept up with the real line.
 *                  Checked first: the site displays it, and it is usually
 *                  why the row never geocoded.
 *   unplaced       no lat/lng at all → invisible on the map.
 *   centroid_only  has coordinates but address_source IS NULL → the lat/lng is
 *                  the seeder's CITY centroid, never resolved to a real street.
 *                  (The cascade stamps a source — jsonld/website/osm/google —
 *                  whenever it finds a precise address, so a null source on a
 *                  placed roaster means "centroid placeholder".)
 *   missing_street resolved to a point but no street_address to display.
 *   missing_postal has a street but no postal code.
 *   stale          complete, but address_verified_at is missing or older than
 *                  the staleness window → re-verify candidate.
 *
 * Anything that passes all six is "ok". Pure detection: never mutates a row.
 */
class AddressQualityChecker
{
    /** Reporting order — most severe first. */
    public const BUCKETS = ['junk_street', 'unplaced', 'centroid_only', 'missing_street', 'missing_postal', 'stale'];

    /**
     * Words that show up in storefront navigation and footers but never in a
     * street address. One is enough when the line is also long or comma-heavy.
     */
    private const NAV_WORDS = [
        'terms of service', 'refund policy', 'privacy policy', 'shipping policy',
        'wholesale', 'subscribe', 'subscription', 'gift card', 'contact us',
        'about us', 'our story', 'locations', 'cart', 'log in', 'sign in', 'shop',
    ];

    /**
     * @param  Collection  $roasters  rows exposing the address columns + is_online_only
     * @return array{
     *   buckets: array<string, array<int, array>>,
     *   ok: int, online_only: int, flagged: int, stale_months: int
     * }
     */
    public function check(Collection $roasters, int $staleMonths = 12): array
    {
        $cutoff = Carbon::now()->subMonths($staleMonths);
        $buckets = array_fill_keys(self::BUCKETS, []);
        $ok = 0;
        $onlineOnly = 0;

        foreach ($roasters as $r) {
            if ($r->is_online_only) {
                $onlineOnly++;
                continue;
            }
            $cat = $this->classify($r, $cutoff);
            if ($cat === 'ok') {
                $ok++;
                continue;
            }
            $buckets[$cat][] = [
                'id' => $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
                'city' => $r->city,
                'region' => $r->region,
                'address_source' => $r->address_source,
                'address_verified_at' => $r->address_verified_at?->toIso8601String(),
            ];
        }

        return [
            'buckets' => $buckets,
            'ok' => $ok,
            'online_only' => $onlineOnly,
            'flagged' => array_sum(array_map('count', $buckets)),
            'stale_months' => $staleMonths,
        ];
    }

    /**
     * True when a stored street address is really scraped page text. A real
     * line is short with at most a couple of commas ("Unit 4, 123 Main St");
     * nav text is long, comma-heavy, or names storefront pages, and markup or
     * a sentence is never an address.
     */
    public static function looksLikePageText(string $street): bool
    {
        $lower = mb_strtolower($street);
        $commas = substr_count($street, ',');
        $long = mb_strlen($street) > 80;

        $navHits = 0;
        foreach (self::NAV_WORDS as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/u', $lower)) $navHits++;
        }

        // Markup or sentences never appear in a street line: "='rgb(103, 104"
        // (CSS), "Have a comment or a question? Send us a message..." (a form).
        $markupOrProse = (bool) preg_match('/[{}=;<>?!]|rgb\(|https?:|@/i', $street);

        return $markupOrProse
            || $navHits >= 2
            || ($navHits >= 1 && ($long || $commas >= 3))
            || ($long && $commas >= 4);
    }

    private function classify($r, Carbon $cutoff): string
    {
        // Junk text is checked first: the site shows it as the address, and
        // it's usually why geocoding failed, so fixing it fixes the pin too.
        if (!blank($r->street_address) && self::looksLikePageText($r->street_address)) return 'junk_street';
        $hasCoords = $r->latitude !== null && $r->longitude !== null;
        if (!$hasCoords) return 'unplaced';
        if ($r->address_source === null) return 'centroid_only';
        if (blank($r->street_address)) return 'missing_street';
        if (blank($r->postal_code)) return 'missing_postal';
        if ($r->address_verified_at === null || $r->address_verified_at->lt($cutoff)) return 'stale';
        return 'ok';
    }
}

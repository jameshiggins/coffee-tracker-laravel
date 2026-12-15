<?php

namespace App\Services\Scraping;

/**
 * Icons that look like a favicon but don't belong to the roaster: a site
 * builder's stock default, or the logo of a domain-parking page.
 *
 * They show up when a shop never set its own favicon (Wix and Squarespace
 * serve their own), or when the icon was scraped while the roaster's domain
 * was parked or mid-migration. Either way the avatar ends up showing someone
 * else's brand, so the scraper rejects them and the importer re-scrapes a
 * stored one instead of keeping it forever.
 */
class PlaceholderIcons
{
    /** Exact host + path pairs for platform default icons. */
    private const DEFAULT_ICONS = [
        'static.parastorage.com/client/pfavico.ico',               // Wix
        'www.wix.com/favicon.ico',                                 // Wix
        'assets.squarespace.com/universal/default-favicon.ico',    // Squarespace
        'static1.squarespace.com/static/images/favicon.ico',       // Squarespace (legacy)
    ];

    /** Any icon served from these hosts comes from a parked-domain page. */
    private const PARKING_HOSTS = [
        'sedoparking.com',
        'parkingcrew.net',
        'bodis.com',
        'afternic.com',
        'dan.com',
        'hugedomains.com',
        'above.com',
    ];

    public static function isPlaceholder(?string $url): bool
    {
        if (!$url) return false;

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if ($host === '') return false;

        if (in_array($host . $path, self::DEFAULT_ICONS, true)) return true;

        foreach (self::PARKING_HOSTS as $parking) {
            if ($host === $parking || str_ends_with($host, '.' . $parking)) return true;
        }

        return false;
    }
}

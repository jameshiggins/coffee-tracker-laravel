<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-off data fix for roaster avatars showing someone else's icon:
 *
 *   creekmores-coffee  Wix's stock favicon, scraped before the shop moved to
 *       Shopify. The new site declares no favicon at all, so a re-scrape
 *       would find nothing; point it at the shop's own oval badge logo.
 *   rooftop-coffee-roasters  Squarespace's stock default favicon.
 *   hatch-coffee  Sedo's parking-page logo, scraped from the dead
 *       hatch.coffee domain before URL_FIXES repointed the row.
 *
 * Rooftop and Hatch are cleared so the next import re-scrapes with the new
 * PlaceholderIcons filter (or falls back to S2 / the monogram). Each update
 * is guarded on the exact stale value, so a logo set in the admin since is
 * never overwritten, and a second run matches zero rows.
 */
return new class extends Migration
{
    private const FIXES = [
        'creekmores-coffee' => [
            'from' => 'https://static.parastorage.com/client/pfavico.ico',
            'to' => 'https://www.creekmorescoffee.com/cdn/shop/files/Full-Logo.svg',
        ],
        'rooftop-coffee-roasters' => [
            'from' => 'https://assets.squarespace.com/universal/default-favicon.ico',
            'to' => null,
        ],
        'hatch-coffee' => [
            'from' => 'https://img.sedoparking.com/templates/logos/sedo_logo.png',
            'to' => null,
        ],
    ];

    public function up(): void
    {
        foreach (self::FIXES as $slug => $fix) {
            DB::table('roasters')
                ->where('slug', $slug)
                ->where('favicon_url', $fix['from'])
                ->update([
                    'favicon_url' => $fix['to'],
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Irreversible data correction: restoring placeholder icons would
        // only put the wrong brand back on these avatars.
    }
};

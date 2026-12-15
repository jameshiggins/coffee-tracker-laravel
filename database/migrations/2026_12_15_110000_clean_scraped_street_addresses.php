<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-off data fix: ten roasters whose stored street address is scraped
 * page text, not an address. The contact-page extractor took everything in
 * the 160 characters before the city as the street, so footer menus, a
 * contact-form blurb and (for 94 Celcius) a CSS fragment came along with it.
 * ContactPageAddressExtractor::streetLine now keeps only the street line;
 * this cleans the rows already stored.
 *
 * Each street is replaced with the real line from the end of the junk text.
 * 94 Celcius had no real address: its "postal code" E4E 4E4 was the hex
 * colour #E4E4E4, so both are cleared.
 *
 * Eight of these have no map pin today and the other two sit on their city's
 * centre. With a clean street they can be geocoded: run
 * `php artisan roasters:geocode --unplaced pilot-coffee-roasters
 * iconoclast-koffiehuis` after deploy. address_source is
 * left alone on purpose. Clearing it would re-run the full address cascade,
 * which marks a roaster online-only (off the map) if its site can't be
 * fetched.
 *
 * Guarded on slug plus the start of the stored junk text, so a row fixed by
 * hand in the meantime is never overwritten, and a second run is a no-op.
 */
return new class extends Migration
{
    private const FIXES = [
        '2-jazz-coffee' => [
            'from' => 'Our Coffee, Our Cups, Wholesale, Locations, Shop, Terms of Service, Refund policy, 2%Jazz Coffee Roaster (Beans Only) 6782 Veyaness Rd',
            'to' => '6782 Veyaness Rd',
        ],
        '94-celcius' => [
            'from' => '=\'rgb(103, 104',
            'to' => null,
            'clear_postal' => true, // 'E4E 4E4' is the hex colour #E4E4E4
        ],
        'caffe-fantastico' => [
            'from' => '& Return, Terms and Conditions, Terms of Service, Refund policy, Contact info@caffefantastico.com, 250-385-2326, 965 Kings Road',
            'to' => '965 Kings Road',
        ],
        'french-press-coffee-roasters' => [
            'from' => 'ping., Shop our latest roasts →,  ,  , French Press Coffee Roasters, Menu Qualicum Beach692 Primrose Street',
            'to' => '692 Primrose Street',
        ],
        'level-ground-coffee-roasters' => [
            'from' => 'Fair Trade, Roastery Services, Careers, Terms of Service, Privacy Policy, Shipping Policy, Refund policy, Contact Us, 1757 Sean Heights',
            'to' => '1757 Sean Heights',
        ],
        'mile-zero-coffee-co' => [
            'from' => 'About Us, Ingredients Gallery, Where To Find Intro, Quality Ingredients, Batch 2, Mile Zero Coffee Co., 2612 Bridge Street',
            'to' => '2612 Bridge Street',
        ],
        // These two carry a business name or nav label in front of the street.
        // Their pins sit on the city centre, so they re-geocode too.
        'iconoclast-koffiehuis' => [
            'from' => 'Iconoclast Coffee Roasters, 12021 102 Ave Northwest, Edmonton',
            'to' => '12021 102 Ave NW',
        ],
        'pilot-coffee-roasters' => [
            'from' => 'VIEW CAFE INFO, Ossington, 117 Ossington Avenue',
            'to' => '117 Ossington Avenue',
        ],
        'rhodos-coffee' => [
            'from' => 'kHave a comment or a question? Send us a message, and we will get back to you as soon as possible., Rhodos Coffee & Bistro 364 8th St., #103',
            'to' => '364 8th St, #103',
        ],
        'the-stick-in-the-mud-coffee-house' => [
            'from' => 'r east of Sooke,  Thursday in Sooke. , Call 778-352-0077, leave your deets and we’ll call back if we need to., 6711 Eustace Road (PO Box 191), Sooke',
            'to' => '6711 Eustace Road',
        ],
    ];

    public function up(): void
    {
        foreach (self::FIXES as $slug => $fix) {
            $row = DB::table('roasters')->where('slug', $slug)->first(['id', 'street_address', 'postal_code']);
            if (! $row || $row->street_address === null) continue;

            $stored = (string) $row->street_address;
            $prefix = mb_substr($fix['from'], 0, 15);
            if ($stored !== $fix['from'] && ! str_starts_with($stored, $prefix)) continue;

            $update = [
                'street_address' => $fix['to'],
                'updated_at' => now(),
            ];
            if (($fix['clear_postal'] ?? false) && $row->postal_code === 'E4E 4E4') {
                $update['postal_code'] = null;
            }

            DB::table('roasters')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // Irreversible data correction: restoring scraped menu text as an
        // address would only put it back on the site.
    }
};

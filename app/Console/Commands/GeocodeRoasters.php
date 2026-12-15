<?php

namespace App\Console\Commands;

use App\Models\Roaster;
use App\Services\RoasterGeocoder;
use Illuminate\Console\Command;

/**
 * Place map pins from stored street addresses: the admin Geocode button, for
 * several roasters at once. Pass slugs, or --unplaced for every active,
 * physical roaster that has a street address but no pin.
 *
 * Safe to re-run: a hit stamps address_source='manual'; a miss changes nothing
 * and never marks a roaster online-only. Nominatim calls are throttled to one
 * a second by NominatimGeocoder.
 */
class GeocodeRoasters extends Command
{
    protected $signature = 'roasters:geocode
                            {slugs?* : Roaster slugs to geocode}
                            {--unplaced : Also geocode every physical roaster with a street address but no pin}';

    protected $description = 'Geocode roasters from their stored street address (same as the admin Geocode button).';

    public function handle(RoasterGeocoder $geocoder): int
    {
        $slugs = (array) $this->argument('slugs');
        $unplaced = (bool) $this->option('unplaced');

        if (! $slugs && ! $unplaced) {
            $this->error('Pass one or more roaster slugs, or --unplaced.');

            return self::FAILURE;
        }

        $roasters = Roaster::query()
            ->where(function ($q) use ($slugs, $unplaced) {
                if ($slugs) {
                    $q->orWhereIn('slug', $slugs);
                }
                if ($unplaced) {
                    $q->orWhere(fn ($u) => $u->where('is_active', true)
                        ->where(fn ($o) => $o->where('is_online_only', false)->orWhereNull('is_online_only'))
                        ->whereNotNull('street_address')
                        ->where(fn ($c) => $c->whereNull('latitude')->orWhereNull('longitude')));
                }
            })
            ->orderBy('name')
            ->get();

        foreach (array_diff($slugs, $roasters->pluck('slug')->all()) as $missing) {
            $this->warn("Not found: {$missing}");
        }

        $placed = 0;
        foreach ($roasters as $roaster) {
            $result = $geocoder->geocode($roaster);
            $this->line(($result['ok'] ? '✓ ' : '✗ ').$result['message']);
            $placed += $result['ok'] ? 1 : 0;
        }

        $this->info("Placed {$placed} of {$roasters->count()} roaster(s).");

        return self::SUCCESS;
    }
}

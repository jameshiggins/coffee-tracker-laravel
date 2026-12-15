<?php

namespace App\Services;

use App\Models\AdminLog;
use App\Models\Roaster;

/**
 * Place a roaster's pin from its stored street address. Shared by the admin
 * Geocode button and `roasters:geocode`.
 *
 * On a hit the pin is stamped address_source='manual', so the monthly address
 * sweep treats it as resolved and never overwrites it (the same convention
 * ApplyRoasterCorrections uses). On a miss nothing changes: a Nominatim block,
 * rate limit or outage must not look like a bad address, and a roaster is
 * never pushed off the map.
 */
class RoasterGeocoder
{
    public function __construct(private NominatimGeocoder $nominatim = new NominatimGeocoder())
    {
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function geocode(Roaster $roaster): array
    {
        if (! $roaster->street_address) {
            return ['ok' => false, 'message' => 'No street address to geocode. Edit the roaster first.'];
        }

        $hit = $this->nominatim->geocode($roaster->street_address, $roaster->city, $roaster->region, 'Canada');
        if (! $hit) {
            $reason = $this->nominatim->lastError() ?? 'no match for that address';
            AdminLog::warning('admin.roaster.geocode_failed', "Geocode failed for {$roaster->name}: {$reason}", [
                'roaster_id' => $roaster->id, 'street_address' => $roaster->street_address, 'reason' => $reason,
            ]);

            return ['ok' => false, 'message' => "Geocode failed for {$roaster->name}: {$reason}"];
        }

        $roaster->update([
            'latitude' => $hit['lat'],
            'longitude' => $hit['lng'],
            'address_source' => 'manual',
            'address_verified_at' => now(),
        ]);

        AdminLog::info('admin.roaster.geocoded', "Geocoded {$roaster->name} → {$hit['display_name']}", [
            'roaster_id' => $roaster->id, 'lat' => $hit['lat'], 'lng' => $hit['lng'],
        ]);

        return ['ok' => true, 'message' => "Geocoded {$roaster->name} → {$hit['display_name']}"];
    }
}

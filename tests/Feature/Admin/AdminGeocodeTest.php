<?php

namespace Tests\Feature\Admin;

use App\Models\Roaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The admin "Geocode" button. The failure path matters most: a Nominatim
 * usage-policy block (403) or rate limit (429) must surface as such, not as
 * "no match" — the operator's fix (contact email / wait) is different from
 * the fix for a bad street address.
 */
class AdminGeocodeTest extends TestCase
{
    use RefreshDatabase;

    private function roaster(): Roaster
    {
        return Roaster::factory()->create([
            'street_address' => '111 Main St', 'city' => 'Vancouver', 'region' => 'BC',
            'latitude' => null, 'longitude' => null,
        ]);
    }

    public function test_success_stores_coordinates_and_marks_the_pin_manual(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
            ['lat' => '49.2827', 'lon' => '-123.1207', 'display_name' => '111 Main St, Vancouver'],
        ], 200)]);
        $roaster = $this->roaster();

        $this->actingAsAdmin()
            ->post("/admin/roasters/{$roaster->slug}/geocode")
            ->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, '111 Main St, Vancouver'));

        $roaster->refresh();
        $this->assertSame(49.2827, (float) $roaster->latitude);
        $this->assertSame(-123.1207, (float) $roaster->longitude);
        $this->assertSame('manual', $roaster->address_source);
        $this->assertNotNull($roaster->address_verified_at);
        $this->assertDatabaseHas('admin_logs', ['event' => 'admin.roaster.geocoded']);
    }

    public function test_nominatim_block_is_reported_as_the_reason_not_as_no_match(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response('Access blocked', 403)]);
        $roaster = $this->roaster();

        $this->actingAsAdmin()
            ->post("/admin/roasters/{$roaster->slug}/geocode")
            ->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Nominatim returned HTTP 403'));

        $this->assertNull($roaster->fresh()->latitude);
        $this->assertDatabaseHas('admin_logs', [
            'event' => 'admin.roaster.geocode_failed',
            'message' => "Geocode failed for {$roaster->name}: Nominatim returned HTTP 403: Access blocked",
        ]);
    }

    public function test_genuine_no_match_still_says_so(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);
        $roaster = $this->roaster();

        $this->actingAsAdmin()
            ->post("/admin/roasters/{$roaster->slug}/geocode")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'no match for that address'));
    }

    public function test_requires_a_street_address(): void
    {
        Http::fake();
        $roaster = Roaster::factory()->create(['street_address' => null]);

        $this->actingAsAdmin()
            ->post("/admin/roasters/{$roaster->slug}/geocode")
            ->assertSessionHasErrors(['street_address']);

        Http::assertNothingSent();
    }

    public function test_command_geocodes_named_and_unplaced_roasters(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
            ['lat' => '49.2827', 'lon' => '-123.1207', 'display_name' => 'somewhere'],
        ], 200)]);
        $unplaced = $this->roaster();
        $centroid = Roaster::factory()->create([
            'street_address' => '117 Ossington Avenue', 'city' => 'Toronto', 'region' => 'ON',
            'latitude' => 43.6532, 'longitude' => -79.3832, 'address_source' => 'website',
        ]);
        $online = Roaster::factory()->create([
            'street_address' => '1 Web Way', 'latitude' => null, 'longitude' => null, 'is_online_only' => true,
        ]);

        $this->artisan('roasters:geocode', ['slugs' => [$centroid->slug], '--unplaced' => true])
            ->expectsOutputToContain('Placed 2 of 2')
            ->assertExitCode(0);

        $this->assertSame('manual', $unplaced->fresh()->address_source);
        $this->assertSame(49.2827, (float) $centroid->fresh()->latitude);
        $this->assertNull($online->fresh()->latitude, 'online-only roasters are left alone');
    }

    public function test_command_miss_leaves_the_roaster_on_the_map(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);
        $r = Roaster::factory()->create(['street_address' => '1 Nowhere Rd', 'latitude' => 43.65, 'longitude' => -79.38, 'address_source' => 'website', 'is_online_only' => false]);

        $this->artisan('roasters:geocode', ['slugs' => [$r->slug]])->assertExitCode(0);

        $r->refresh();
        $this->assertSame(43.65, (float) $r->latitude);
        $this->assertFalse((bool) $r->is_online_only);
        $this->assertSame('website', $r->address_source);
    }

    public function test_command_needs_a_target(): void
    {
        $this->artisan('roasters:geocode')->assertExitCode(1);
    }
}

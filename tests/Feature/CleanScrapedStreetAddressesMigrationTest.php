<?php

namespace Tests\Feature;

use App\Models\Roaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The one-off cleanup of street addresses that were scraped page text.
 */
class CleanScrapedStreetAddressesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_15_110000_clean_scraped_street_addresses.php'))->up();
    }

    public function test_cleans_junk_streets_and_keeps_everything_else(): void
    {
        $jazz = Roaster::factory()->create(['slug' => '2-jazz-coffee', 'address_source' => 'website',
            'street_address' => 'Our Coffee, Our Cups, Wholesale, Locations, Shop, Terms of Service, Refund policy, 2%Jazz Coffee Roaster (Beans Only) 6782 Veyaness Rd']);
        $celcius = Roaster::factory()->create(['slug' => '94-celcius', 'street_address' => "='rgb(103, 104", 'postal_code' => 'E4E 4E4']);
        $handFixed = Roaster::factory()->create(['slug' => 'pilot-coffee-roasters', 'street_address' => '117 Ossington Ave, Unit 1']);

        $this->runMigration();

        $this->assertSame('6782 Veyaness Rd', $jazz->fresh()->street_address);
        $this->assertSame('website', $jazz->fresh()->address_source, 'source left alone: no cascade re-run');
        $this->assertNull($celcius->fresh()->street_address);
        $this->assertNull($celcius->fresh()->postal_code, 'the hex colour is not a postal code');
        $this->assertSame('117 Ossington Ave, Unit 1', $handFixed->fresh()->street_address, 'a hand-fixed row is not touched');

        $this->runMigration(); // idempotent
        $this->assertSame('6782 Veyaness Rd', $jazz->fresh()->street_address);
    }
}

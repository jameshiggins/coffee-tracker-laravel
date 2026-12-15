<?php

namespace Tests\Feature;

use App\Models\Roaster;
use App\Services\RoasterImporter;
use App\Services\Scraping\AboutPageScraper;
use App\Services\Scraping\FaviconScraper;
use App\Services\Scraping\ShippingPolicyScraper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The importer only backfills an empty favicon_url, except when the stored
 * value is a platform default or parked-domain logo: those get re-scraped,
 * and cleared if the site has no icon of its own.
 */
class ImporterPlaceholderIconTest extends TestCase
{
    use RefreshDatabase;

    private const WIX_DEFAULT = 'https://static.parastorage.com/client/pfavico.ico';

    private function importer(?string $scraped): RoasterImporter
    {
        $about = new class extends AboutPageScraper {
            public function fetch(string $url): ?string { return null; }
        };
        $shipping = new class extends ShippingPolicyScraper {
            public function fetch(string $url): array {
                return ['shipping_cost' => null, 'free_shipping_over' => null, 'shipping_notes' => null];
            }
        };
        $favicon = new class($scraped) extends FaviconScraper {
            public function __construct(private ?string $result) {}
            public function fetch(string $url): ?string { return $this->result; }
        };
        return new RoasterImporter(null, $about, $shipping, $favicon);
    }

    private function fakeShop(): void
    {
        Http::fake(['*' => Http::response(['products' => [[
            'id' => 1, 'title' => 'House Blend', 'product_type' => 'Coffee', 'tags' => [],
            'body_html' => '', 'handle' => 'house-blend',
            'variants' => [['id' => 10, 'title' => '340g', 'price' => '24.00', 'available' => true]],
        ]]], 200)]);
    }

    private function roaster(?string $favicon): Roaster
    {
        return Roaster::factory()->create([
            'name' => 'Example', 'slug' => 'example', 'city' => 'Vancouver',
            'website' => 'https://example.com', 'favicon_url' => $favicon,
        ]);
    }

    public function test_placeholder_icon_is_replaced_by_a_fresh_scrape(): void
    {
        $this->fakeShop();
        $roaster = $this->roaster(self::WIX_DEFAULT);

        $this->importer('https://example.com/icon.png')
            ->import('https://example.com', name: 'Example', city: 'Vancouver');

        $this->assertSame('https://example.com/icon.png', $roaster->fresh()->favicon_url);
    }

    public function test_placeholder_icon_is_cleared_when_nothing_better_is_found(): void
    {
        $this->fakeShop();
        $roaster = $this->roaster(self::WIX_DEFAULT);

        $this->importer(null)->import('https://example.com', name: 'Example', city: 'Vancouver');

        $this->assertNull($roaster->fresh()->favicon_url);
    }

    public function test_real_icon_is_never_rescraped(): void
    {
        $this->fakeShop();
        $roaster = $this->roaster('https://cdn.example.com/logo.svg');

        $this->importer('https://example.com/other.png')
            ->import('https://example.com', name: 'Example', city: 'Vancouver');

        $this->assertSame('https://cdn.example.com/logo.svg', $roaster->fresh()->favicon_url);
    }
}

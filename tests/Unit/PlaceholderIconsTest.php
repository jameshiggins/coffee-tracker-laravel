<?php

namespace Tests\Unit;

use App\Services\Scraping\PlaceholderIcons;
use PHPUnit\Framework\TestCase;

class PlaceholderIconsTest extends TestCase
{
    public function test_flags_platform_default_icons(): void
    {
        $this->assertTrue(PlaceholderIcons::isPlaceholder('https://static.parastorage.com/client/pfavico.ico'));
        $this->assertTrue(PlaceholderIcons::isPlaceholder('https://assets.squarespace.com/universal/default-favicon.ico'));
    }

    public function test_flags_parked_domain_logos(): void
    {
        $this->assertTrue(PlaceholderIcons::isPlaceholder('https://img.sedoparking.com/templates/logos/sedo_logo.png'));
        $this->assertTrue(PlaceholderIcons::isPlaceholder('https://www.hugedomains.com/favicon.ico'));
    }

    public function test_keeps_real_icons_on_platform_cdns(): void
    {
        // A shop's own uploaded icon on a builder CDN is fine.
        $this->assertFalse(PlaceholderIcons::isPlaceholder(
            'https://images.squarespace-cdn.com/content/v1/551b257ee4b072084061481f/1476304177290-SGYXMTX1SOAXOIFVPWCL/favicon.ico'
        ));
        $this->assertFalse(PlaceholderIcons::isPlaceholder('https://static.wixstatic.com/media/beb58c_8a35616e.png'));
        $this->assertFalse(PlaceholderIcons::isPlaceholder('https://www.creekmorescoffee.com/cdn/shop/files/Full-Logo.svg'));
    }

    public function test_handles_empty_and_garbage(): void
    {
        $this->assertFalse(PlaceholderIcons::isPlaceholder(null));
        $this->assertFalse(PlaceholderIcons::isPlaceholder(''));
        $this->assertFalse(PlaceholderIcons::isPlaceholder('not a url'));
    }
}

<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Tests\TestCase;

class PanelUiConfigurationTest extends TestCase
{
    public function test_admin_panel_uses_bps_institutional_layout_settings(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertSame(Width::ScreenTwoExtraLarge, $panel->getMaxContentWidth());
        $this->assertNotNull($panel->getBrandLogo());
    }

    public function test_brand_logo_view_renders_app_name_and_bps_subtitle(): void
    {
        $html = view('filament.brand-logo', [
            'appName' => 'DINAMIT',
            'subtitle' => 'BPS Kabupaten Demak',
        ])->render();

        $this->assertStringContainsString('DINAMIT', $html);
        $this->assertStringContainsString('BPS Kabupaten Demak', $html);
        $this->assertStringContainsString('images/logo_bps.png', $html);
    }
}

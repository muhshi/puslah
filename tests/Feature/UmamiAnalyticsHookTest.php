<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Tests\TestCase;

class UmamiAnalyticsHookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    public function test_umami_script_is_not_rendered_when_unconfigured(): void
    {
        config()->set('services.umami.script_url', null);
        config()->set('services.umami.website_id', null);

        $html = FilamentView::renderHook('panels::head.end')->toHtml();

        $this->assertStringNotContainsString('data-website-id', $html);
    }

    public function test_umami_script_is_rendered_with_escaped_attributes_when_configured(): void
    {
        config()->set('services.umami.script_url', 'https://analytics.bpsdemak.com/script.js');
        config()->set('services.umami.website_id', 'abc-123-website-id');

        $html = FilamentView::renderHook('panels::head.end')->toHtml();

        $this->assertStringContainsString(
            '<script defer src="https://analytics.bpsdemak.com/script.js" data-website-id="abc-123-website-id"></script>',
            $html
        );
    }
}

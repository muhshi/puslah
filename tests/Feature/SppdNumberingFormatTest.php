<?php

namespace Tests\Feature;

use App\Services\SppdService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SppdNumberingFormatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
    }

    public function test_formats_sppd_without_middle_code_by_default(): void
    {
        $settings = app(SystemSettings::class);
        $settings->surat_prefix = 'B';
        $settings->office_code = '33210';
        $settings->sppd_middle_code = null;
        $settings->save();

        $this->assertSame(
            'B-0001/33210/KP.650/2027',
            SppdService::formatNomorSppd(1, 'KP.650', 2027)
        );
        $this->assertSame(
            'B-{urut}/33210/KP.650/2027',
            SppdService::formatNomorSppdTemplate('KP.650', 2027)
        );
    }

    public function test_formats_sppd_with_optional_middle_code_when_configured(): void
    {
        $settings = app(SystemSettings::class);
        $settings->surat_prefix = 'B';
        $settings->office_code = '33210';
        $settings->sppd_middle_code = 'ST2033';
        $settings->save();

        $this->assertSame(
            'B-0012/33210/ST2033/KP.650/2033',
            SppdService::formatNomorSppd(12, 'KP.650', 2033)
        );
    }
}

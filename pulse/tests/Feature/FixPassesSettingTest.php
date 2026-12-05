<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\EditorialPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixPassesSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_fix_passes_follow_the_setting_with_a_default_of_two_and_a_cap(): void
    {
        $this->assertSame(2, EditorialPipeline::maxFixPasses());

        Setting::put('max_fix_passes', '4');
        $this->assertSame(4, EditorialPipeline::maxFixPasses());

        Setting::put('max_fix_passes', '50');
        $this->assertSame(6, EditorialPipeline::maxFixPasses());

        Setting::put('max_fix_passes', '-1');
        $this->assertSame(0, EditorialPipeline::maxFixPasses());
    }
}

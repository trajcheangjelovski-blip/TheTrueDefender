<?php

namespace Tests\Unit;

use App\Support\VerificationProfile;
use PHPUnit\Framework\TestCase;

class VerificationProfileTest extends TestCase
{
    public function test_profiles_distinguish_weather_and_regulatory_status(): void
    {
        $this->assertContains('weather', VerificationProfile::types(['headline' => 'Forecasters warn of possible storm']));
        $this->assertFalse(VerificationProfile::mandatory(['headline' => 'Senate passes farm bill']));
        $this->assertTrue(VerificationProfile::mandatory(['headline' => 'California approves quartz ban', 'body' => 'The regulation takes effect next year.']));
        $this->assertContains('court', VerificationProfile::types(['headline' => 'Judge issues temporary ruling']));
        $this->assertContains('crime', VerificationProfile::types(['headline' => 'Suspect arrested']));
    }

    public function test_official_domain_cannot_be_spoofed_by_a_suffix_or_query(): void
    {
        $this->assertTrue(VerificationProfile::official(['url' => 'https://dir.ca.gov/example.pdf']));
        $this->assertFalse(VerificationProfile::official(['url' => 'https://ca.gov.example.com/doc']));
        $this->assertFalse(VerificationProfile::official(['url' => 'https://news.example/?url=ca.gov']));
    }

    public function test_primary_sources_must_be_relevant_and_readable(): void
    {
        $draft = ['headline' => 'California adopts engineered stone ban', 'body' => 'The emergency regulation takes effect soon.'];
        $this->assertSame([], VerificationProfile::primarySources([
            ['url' => 'https://dir.ca.gov/', 'text' => str_repeat('Welcome to the agency homepage. ', 20)],
        ], $draft));
    }
}

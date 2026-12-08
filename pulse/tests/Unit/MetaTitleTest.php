<?php

namespace Tests\Unit;

use App\Support\MetaTitle;
use PHPUnit\Framework\TestCase;

/** 8 Dec 2026: search titles cut mid-word at 60 characters ("…Senate seat in 202"). */
class MetaTitleTest extends TestCase
{
    public function test_a_long_title_is_cut_at_a_whole_word(): void
    {
        $this->assertSame("Ocasio-Cortez announces run for Schumer's Senate seat", MetaTitle::fit("Ocasio-Cortez announces run for Schumer's Senate seat in 2028"));
        $this->assertSame('North Carolina HOA Fees Jump to $2,500 Monthly', MetaTitle::fit('North Carolina HOA Fees Jump to $2,500 Monthly Amid Foreclosure Fears'));
        $this->assertSame('Calabasas girl narrowly avoids mountain lion on way', MetaTitle::fit('Calabasas girl narrowly avoids mountain lion on way to school'));
    }

    public function test_a_title_within_the_limit_is_unchanged_and_never_too_long(): void
    {
        $this->assertSame('Schumer Won\'t Seek Senate Reelection; Open to Rules Overhaul', MetaTitle::fit('Schumer Won\'t Seek Senate Reelection; Open to Rules Overhaul'));
        foreach (['A ' . str_repeat('x', 80), str_repeat('word ', 30)] as $t) {
            $this->assertLessThanOrEqual(60, mb_strlen(MetaTitle::fit($t)));
        }
    }
}

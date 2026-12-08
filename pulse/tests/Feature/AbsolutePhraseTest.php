<?php

namespace Tests\Feature;

use App\Support\HeadlineClaimCheck;
use Tests\TestCase;

/** 8 Dec 2026: the absolute-word check compared the rest of the sentence, not the phrase the word describes. */
class AbsolutePhraseTest extends TestCase
{
    private function flags(string $excerpt, string $source): array
    {
        return HeadlineClaimCheck::findings('Headline without superlatives', '<p>' . $excerpt . '</p>', [['text' => $source]], $excerpt);
    }

    public function test_the_phrase_after_the_term_ends_at_a_clause_or_preposition(): void
    {
        $this->assertSame([], $this->flags(
            'Logan Guy Taylor, 28, was confirmed as the sole occupant who died when the plane crashed.',
            'Authorities said Logan Guy Taylor, 28, was the aircraft\'s sole occupant. The plane crashed near the airport.'));
        $this->assertSame([], $this->flags(
            'Prosecutors re-indicted the oldest suspect in chef Jacky Liang\'s death on murder charges.',
            'Prosecutors on Monday re-indicted the oldest suspect on murder charges in the subway beating.'));
    }

    public function test_a_stronger_claim_than_the_sources_is_still_flagged(): void
    {
        $this->assertNotSame([], $this->flags(
            'Thomas Begay was the last original Navajo Code Talker.',
            'Thomas Begay was one of the last surviving Navajo Code Talkers.'));
        $this->assertNotSame([], $this->flags(
            'She was the sole survivor of the crash.',
            'She was one of two survivors of the crash.'));
    }
}

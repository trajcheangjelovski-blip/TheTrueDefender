<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Services\SeoBooster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SEO scores stopped at 45-73: the focus keyword was a headline phrase the article never
 * used (failing keyword-in-intro and density), and articles had no subheadings.
 */
class SeoBoostTest extends TestCase
{
    use RefreshDatabase;

    private function body(): string
    {
        $p = [
            'Adm. Samuel Paparo said China tested a space weapon on Oct. 31, calling the test brazen.',
            'Paparo, who leads U.S. Indo-Pacific Command, spoke at a defense forum in California.',
            'He said the space weapon could disable satellites that American forces rely on.',
            'The Pentagon has warned for years that China is building weapons for use in orbit.',
            'Officials did not say where the test took place or what it targeted.',
            'Lawmakers from both parties called for more spending on satellite defense.',
            'China\'s foreign ministry did not respond to a request for comment on the test.',
            'Paparo said the United States must keep pace with the space weapon programs of rivals.',
        ];

        // Plus paragraphs on other topics, so key phrases appear at a natural rate.
        $filler = 'Allies in the region met this week to discuss security, trade and the next steps for their forces. ';
        $p = array_merge($p, array_fill(0, 6, str_repeat($filler, 3)));

        return '<p>' . implode("</p>\n<p>", array_map(fn ($s) => str_repeat($s . ' ', 3), $p)) . '</p>';
    }

    public function test_the_focus_keyword_is_a_headline_phrase_the_article_uses_in_its_opening(): void
    {
        $kw = SeoBooster::pickKeyword('US Admiral Says China Brazenly Tested First Space Weapon', $this->body());

        $this->assertSame('space weapon', $kw, 'used in the lead and at a natural density; "space-based weapon" was never in the text');
        $this->assertNull(SeoBooster::pickKeyword('Completely Unrelated Headline Words', $this->body()));

        // The headline says "Space-Based Weapon", the article "space weapon" (post #62).
        $this->assertSame('space weapon', SeoBooster::pickKeyword('US Admiral Says China Brazenly Tested First Space-Based Weapon', $this->body()));
    }

    public function test_abbreviations_and_possessives_never_make_a_fragment_and_a_name_is_the_last_resort(): void
    {
        $body = '<p>President Trump signed a determination declaring Syria eligible for U.S. military assistance on Thursday.</p>'
            . str_repeat('<p>Officials said Syria would receive training and equipment under the plan announced this week.</p>', 2)
            . str_repeat('<p>Critics in Congress warned that weapons could reach armed groups in the region over time.</p>', 25);

        // Posts #29 and #61: "U.S." became "u s", so the old picker chose "s military"; "Trump's" broke the headline phrase.
        $this->assertSame('syria', SeoBooster::pickKeyword('Trump Clears Syria for U.S. Military Aid Despite Infiltration Warnings', $body));
        $this->assertSame('syria', SeoBooster::pickKeyword("Trump's Syria Gamble: Security or Another Arsenal for Extremists?", $body));
    }

    public function test_meta_title_carries_the_keyword_and_the_description_fits_160_characters(): void
    {
        $post = new Post(['title' => 'China tested a space weapon, US admiral says']);
        $meta = SeoBooster::checkedMeta($post, [
            'focus_keyword' => 'space weapon',
            'meta_title' => 'Admiral warns of Chinese test',
            'meta_description' => str_repeat('China tested a weapon in orbit. ', 4) . 'More words follow here to push it past the limit for sure.',
        ]);

        $this->assertSame('China tested a space weapon, US admiral says', $meta['meta_title']);
        $this->assertLessThanOrEqual(160, mb_strlen($meta['meta_description']));
        $this->assertStringEndsWith('.', $meta['meta_description'], 'cut at a full sentence');
    }

    public function test_only_short_subheadings_with_names_from_the_article_are_kept(): void
    {
        $kept = SeoBooster::validSubheadings([
            ['before_paragraph' => 1, 'text' => 'Too early in the story'],
            ['before_paragraph' => 3, 'text' => 'Threat to American satellites'],
            ['before_paragraph' => 4, 'text' => 'Too close to the last one'],
            ['before_paragraph' => 6, 'text' => 'Reaction in Beijing and Taipei'],     // names not in the article
            ['before_paragraph' => 7, 'text' => 'What China has said'],
        ], $this->body(), 14);

        $this->assertSame([3 => 'Threat to American satellites', 7 => 'What China has said'], $kept);

        // Title Case: ordinary words the article uses are lowercased, names kept, unknown words rejected.
        $this->assertSame([3 => 'Threat to American satellites'], SeoBooster::validSubheadings([['before_paragraph' => 3, 'text' => 'Threat To American Satellites']], $this->body(), 14));
        $this->assertSame([], SeoBooster::validSubheadings([['before_paragraph' => 3, 'text' => 'Response From Taipei']], $this->body(), 14));
    }

    public function test_subheadings_are_inserted_between_paragraphs_without_changing_any_sentence(): void
    {
        \App\Models\Setting::put('openai_key', 'test-key');
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['subheadings' => [
            ['before_paragraph' => 3, 'text' => 'Threat to American satellites'],
            ['before_paragraph' => 6, 'text' => 'Calls for more spending'],
        ]])]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10]])]);

        $post = new Post(['title' => 'US Admiral Says China Tested Space Weapon', 'body' => $this->body()]);
        $out = app(SeoBooster::class)->withSubheadings($post);

        $this->assertNotNull($out);
        $this->assertSame(2, substr_count($out, '<h2>'));
        $this->assertSame(strip_tags($this->body()), strip_tags(preg_replace('#<h2>.*?</h2>\n#', '', $out)), 'the article text is unchanged');
        $this->assertLessThan(strpos($out, 'He said the space weapon'), strpos($out, '<h2>Threat to American satellites</h2>'));
        $this->assertNull(app(SeoBooster::class)->withSubheadings(new Post(['title' => 'T', 'body' => $out])), 'never twice');
    }
}

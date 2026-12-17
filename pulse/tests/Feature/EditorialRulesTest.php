<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Services\AiClient;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\ImageService;
use App\Services\SeoBooster;
use App\Support\EditorialPolicy;
use App\Support\EditorialStandards;
use App\Support\Publisher;
use App\Support\PublishGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 8 Dec 2026: the mandatory editorial rules for every article (policy section 13), and the code checks
 * behind them: a summary is a complete sentence, the URL follows the published headline, and the
 * fact-check sees the summary and the rules on terms, actions and who did what.
 */
class EditorialRulesTest extends TestCase
{
    use RefreshDatabase;

    private const LEAD = 'Judge Martin Edmunds KC sentenced Captain Wayne Sigler, 64, at Isleworth Crown Court on Monday, Dec. 7.';
    private const SECOND = 'Sigler was arrested on Nov. 1, 2026, while wearing full uniform at the staff security lane in Terminal 3, the court heard.';

    public function test_the_policy_has_the_mandatory_rules_and_a_new_version(): void
    {
        $this->assertSame('2026.12.08-2', EditorialPolicy::version());
        $text = EditorialPolicy::forPrompt();
        foreach (['court costs, fines and', 'planned, attempted and completed', 'a pilot arrested before a flight did not fly',
            'headline, summary, URL and body state the same verified facts', 'Tags name what the article is actually about'] as $rule) {
            $this->assertStringContainsString($rule, $text);
        }
    }

    public function test_sentences_are_not_split_after_abbreviations(): void
    {
        $s = EditorialStandards::sentences(self::SECOND . ' Gov. Kathy Hochul and U.S. officials spoke. Dr. Lee said "It is over." He left.');
        $this->assertSame(self::SECOND, $s[0]);
        $this->assertSame('Gov. Kathy Hochul and U.S. officials spoke.', $s[1]);
        $this->assertSame('Dr. Lee said "It is over."', $s[2]);
        $this->assertSame('He left.', $s[3]);

        $this->assertTrue(EditorialStandards::isFragment('1, 2026, while wearing full uniform at the staff security lane in Terminal Three.'));
        $this->assertTrue(EditorialStandards::isFragment('while wearing full uniform at the staff security lane.'));
        $this->assertTrue(EditorialStandards::isFragment('Sigler was arrested on'));
        $this->assertFalse(EditorialStandards::isFragment('E'), 'a summary without a final period is not a fragment');
        $this->assertFalse(EditorialStandards::isFragment(self::SECOND));
    }

    public function test_a_fragment_summary_blocks_and_code_replaces_it_with_a_whole_sentence(): void
    {
        $body = '<p>' . self::LEAD . '</p><p>' . self::SECOND . ' Staff noticed that his speech was slurred.</p>';
        $post = new Post(['title' => 'American Airlines pilot sentenced after Heathrow arrest', 'body' => $body,
            'excerpt' => '1, 2026, while wearing full uniform at the staff security lane in Terminal Three.']);
        $post->review_status = 'ready';
        $this->assertArrayHasKey('excerpt-fragment', PublishGate::originality($post));
        $this->assertFalse(PublishGate::isSoft('excerpt-fragment'), 'an incomplete sentence is not wording polish');

        $wordingOf = fn (array $d) => PublishGate::originality(new Post(['title' => $d['headline'], 'body' => $d['body'], 'excerpt' => $d['excerpt']]));
        $draft = ['headline' => $post->title, 'body' => $body, 'excerpt' => $post->excerpt];
        $fixed = EditorialPipeline::excerptFromBody($draft, $wordingOf($draft), $wordingOf);
        $this->assertNotNull($fixed);
        $this->assertSame(self::SECOND, $fixed['excerpt'], 'the whole sentence, not "1, 2026, while..."');
    }

    public function test_the_url_follows_the_published_headline_only_at_first_publication(): void
    {
        // This scenario isolates a non-SEO rule. Supply a passing on-page assessment.
        $this->partialMock(\App\Services\SeoAnalyzer::class)->shouldReceive('reviewedScore')->andReturn(['score' => 91]);
        Queue::fake();
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);
        $post = Post::create(['title' => 'American Airlines pilot sentenced after arriving at Heathrow under the influence',
            'slug' => 'american-airlines-pilot-sentenced-after-drunk-flight-with-cocaine', 'excerpt' => 'x.', 'body' => '<p>x.</p>',
            'category_id' => $cat->id, 'status' => 'draft', 'push_notified_at' => now(), 'social_posted_at' => now()]);
        $images = \Mockery::mock(ImageService::class);
        $images->shouldReceive('forPost')->andReturn(null);
        $booster = \Mockery::mock(SeoBooster::class);
        $booster->shouldReceive('boost');

        Publisher::publish($post, $images, $booster);
        $this->assertSame('american-airlines-pilot-sentenced-after-arriving-at-heathrow-under-the-influence', $post->fresh()->slug);

        $post->forceFill(['title' => 'A later headline edit'])->save();
        $post->forceFill(['status' => 'draft'])->save();
        Publisher::publish($post->fresh(), $images, $booster);
        $this->assertSame('american-airlines-pilot-sentenced-after-arriving-at-heathrow-under-the-influence', $post->fresh()->slug,
            'a URL that has been public is never changed by publishing again');
    }

    public function test_the_fact_check_sees_the_summary_and_the_rules_on_terms_and_actions(): void
    {
        $sent = [];
        $ai = \Mockery::mock(AiClient::class);
        $ai->shouldReceive('json')->andReturnUsing(function ($stage, $system, $user) use (&$sent) {
            $sent = ['system' => $system, 'user' => $user];

            return ['claims_checked' => 3, 'issues' => [], 'source_conflicts' => [], 'unverified' => [], 'sensitive' => false, 'summary' => 'ok'];
        });
        $evidence = [['name' => 'BBC News', 'url' => 'https://www.bbc.com/x', 'text' => self::SECOND . ' ' . str_repeat('Further reporting. ', 40)]];
        app(FactChecker::class)->check($ai, 'Pilot sentenced', '<p>' . self::LEAD . '</p>', $evidence, null, false, null, 'He was ordered to pay £1,000 in court costs.');

        $this->assertStringContainsString('SUMMARY: He was ordered to pay £1,000 in court costs.', $sent['user']);
        $this->assertStringContainsString('court costs called a fine', $sent['system']);
        $this->assertStringContainsString('a planned or attempted action written as', $sent['system']);
        $this->assertStringContainsString('HEADLINE AND SUMMARY', $sent['system']);
    }
}

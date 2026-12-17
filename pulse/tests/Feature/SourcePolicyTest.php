<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\EditorialOverride;
use App\Models\Post;
use App\Models\Setting;
use App\Services\StorySynthesizer;
use App\Support\EditorialDesk;
use App\Support\PublishGate;
use App\Support\SourcePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 7 Dec 2026: one official source or one established outlet is enough (attributed in the
 * text and still fact-checked); sensitive single-source claims go to manual review; held
 * stories get a few FREE re-checks (a web search, no AI) and are skipped after the last one.
 */
class SourcePolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'America/New_York')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function story(string $url, array $over = []): Post
    {
        $cat = Category::firstOrCreate(['slug' => 'us-news'], ['name' => 'US News']);

        return Post::create($over + [
            'title' => 'Texas A&M military leader retires after failing to report assault claim', 'slug' => 'story-' . uniqid(),
            'body' => '<p>Report.</p>', 'category_id' => $cat->id, 'status' => 'draft', 'source_url' => $url,
            'queued_at' => now()->subMinutes(30), 'editorial_score' => 80,
        ]);
    }

    public function test_source_tiers(): void
    {
        $this->assertSame(1, SourcePolicy::tier('https://www.justice.gov/opa/pr/x'));
        $this->assertSame(1, SourcePolicy::tier('https://www.whitehouse.gov/briefings/x'));
        $this->assertSame(2, SourcePolicy::tier('https://apnews.com/article/x'));
        $this->assertSame(2, SourcePolicy::tier('https://www.foxnews.com/politics/x'));
        $this->assertSame(2, SourcePolicy::tier('https://nypost.com/2026/12/07/x'));
        $this->assertSame(3, SourcePolicy::tier('https://example-local-blog.com/x'));
        $this->assertSame(4, SourcePolicy::tier('https://www.msn.com/en-us/news/x'), 'syndication copies are never a source');
        $this->assertSame(4, SourcePolicy::tier('https://www.paprclips.com/x'));
    }

    public function test_one_source_is_enough_only_for_official_and_established_outlets(): void
    {
        $this->assertSame(1, SourcePolicy::requiredSources($this->story('https://www.foxnews.com/a'), 2));
        $this->assertSame(1, SourcePolicy::requiredSources($this->story('https://www.justice.gov/a'), 2));
        $this->assertSame(2, SourcePolicy::requiredSources($this->story('https://example-local-blog.com/a'), 2));

        Setting::put('single_source_enabled', '0');
        $this->assertSame(2, SourcePolicy::requiredSources($this->story('https://www.foxnews.com/b'), 2));
    }

    public function test_decisions_explain_themselves(): void
    {
        $fox = $this->story('https://www.foxnews.com/a');
        $this->assertSame('verified', SourcePolicy::decide($fox, [], 2, 2)['decision']);
        $this->assertSame('approved_single', SourcePolicy::decide($fox, ['sensitivity' => 'none'], 1, 2)['decision']);
        $exclusive = SourcePolicy::decide($fox, ['sensitivity' => 'none', 'exclusive' => true], 1, 2);
        $this->assertSame('approved_exclusive', $exclusive['decision']);
        $this->assertStringContainsString('Exclusive report by Fox News', $exclusive['reason']);
        $this->assertSame('approved_official', SourcePolicy::decide($this->story('https://www.justice.gov/a'), [], 1, 2)['decision']);

        $accusation = SourcePolicy::decide($fox, ['sensitivity' => 'unconfirmed_allegation'], 1, 2);
        $this->assertSame('approved_single', $accusation['decision'], 'a trusted outlet stands on its own report');
        $this->assertStringContainsString('alleged', SourcePolicy::writerNote($accusation));
        $review = SourcePolicy::decide($fox, ['sensitivity' => 'private_person'], 1, 2);
        $this->assertSame('manual_review', $review['decision']);
        $this->assertStringContainsString('private person', $review['reason']);
        $this->assertSame('verified', SourcePolicy::decide($fox, ['sensitivity' => 'unconfirmed_allegation'], 2, 2)['decision'], 'corroborated: no review needed');
        $this->assertSame('approved_manual', SourcePolicy::decide($fox, ['sensitivity' => 'anonymous_sources'], 1, 2, manual: true)['decision']);

        $this->assertSame('awaiting', SourcePolicy::decide($this->story('https://example-local-blog.com/a'), [], 1, 2)['decision']);
    }

    public function test_an_approved_single_source_story_may_publish_and_others_may_not(): void
    {
        $sources = [['name' => 'Fox News', 'url' => 'https://www.foxnews.com/a', 'group' => 1]];
        $held = $this->story('https://www.foxnews.com/a', ['sources' => $sources]);
        $this->assertArrayHasKey('single-source', PublishGate::failures($held, 2));

        $approved = $this->story('https://www.foxnews.com/b', ['sources' => $sources,
            'research_package' => ['verification' => ['decision' => 'approved_exclusive', 'outlet' => 'Fox News']]]);
        $this->assertArrayNotHasKey('single-source', PublishGate::failures($approved, 2));
    }

    public function test_the_writer_and_fact_check_are_told_to_attribute_everything(): void
    {
        $note = SourcePolicy::writerNote(['decision' => 'approved_exclusive', 'outlet' => 'New York Post']);
        $this->assertStringContainsString('according to an exclusive report by New York Post', $note);
        $this->assertStringContainsString('Never say or imply that other outlets confirmed it', $note);
        $this->assertSame('', SourcePolicy::writerNote(['decision' => 'verified']));
        $this->assertStringContainsString('CRITICAL', SourcePolicy::checkerNote(['verification' => ['decision' => 'approved_single', 'outlet' => 'Fox News']]));
    }

    public function test_a_trusted_outlets_story_is_not_held_for_missing_extras(): void
    {
        // The research wants court papers and finds no exact date: a Fox News / NYT / CBS report is still written.
        $package = ['packets' => [['packet' => 1, 'same_event' => true], ['packet' => 2, 'same_event' => true]],
            'newsworthiness' => 'new_event', 'needs_more_research' => true, 'missing_evidence' => ['Official court documents'],
            'event' => ['event_date' => ''], 'latest_development' => ['date' => '']];
        $this->assertNull(\App\Services\ResearchAnalyst::assess($package, 1, trusted: true)['hold']);
        $this->assertNotNull(\App\Services\ResearchAnalyst::assess($package, 2)['hold'], 'an unknown outlet still needs the facts');
        $this->assertNotNull(\App\Services\ResearchAnalyst::assess(['packets' => [['packet' => 2, 'same_event' => true]]] + $package, 1, trusted: true)['hold'],
            'the original report must still describe the event');
        $this->assertNotNull(\App\Services\ResearchAnalyst::assess(['newsworthiness' => 'republished_old_event'] + $package, 1, trusted: true)['reject'],
            'old news is still rejected');

        $this->assertTrue(SourcePolicy::trusted($this->story('https://www.nytimes.com/a')));
        $this->assertTrue(SourcePolicy::trusted($this->story('https://www.cbsnews.com/a')));
        $this->assertFalse(SourcePolicy::trusted($this->story('https://example-local-blog.com/a')));
        $this->assertStringContainsString('smaller and local outlets', SourcePolicy::writerNote(SourcePolicy::decide($this->story('https://www.foxnews.com/a'), [], 1, 2)));
    }

    public function test_a_single_source_story_names_its_outlet(): void
    {
        $v = SourcePolicy::decide($this->story('https://www.foxnews.com/a'), [], 1, 2);
        $body = '<p>According to the report, the rule could change. Later, the report says more; the article says so.</p>';
        $this->assertSame('<p>According to Fox News, the rule could change. Later, Fox News reported more; Fox News reported so.</p>',
            SourcePolicy::nameOutlet($body, $v));
        $this->assertSame($body, SourcePolicy::nameOutlet($body, []), 'no known outlet: unchanged');
    }

    public function test_a_fact_check_hold_with_fixable_mistakes_gets_one_rewrite(): void
    {
        $fc = ['verdict' => 'needs_research', 'claims_checked' => 40, 'critical' => 0, 'unverified' => [],
            'issues' => [['claim' => 'NPR reported he was roughly 101', 'problem' => 'wrong outlet', 'severity' => 'minor', 'fix' => 'Attribute the age to CBS News.']]];
        $post = $this->story('https://www.cbsnews.com/a', ['review_status' => 'needs_research', 'fact_check' => $fc,
            'web_researched_at' => now()->subMinutes(5), 'research_package' => ['verification' => ['decision' => 'verified']]]);

        $this->assertTrue(StorySynthesizer::retryDue($post, 30), 'rewritten at once, no new source needed');
        $this->assertStringContainsString('Attribute the age to CBS News.', StorySynthesizer::previousFindings($post));
        StorySynthesizer::noteRetry($post);
        $this->assertFalse(StorySynthesizer::retryDue($post, 30), 'only once');

        $unfixable = $fc;
        $unfixable['issues'][] = ['claim' => 'x', 'problem' => 'wrong event', 'severity' => 'critical', 'fix' => ''];
        $this->assertFalse(StorySynthesizer::retryDue($this->story('https://www.cbsnews.com/b', ['review_status' => 'needs_research',
            'fact_check' => $unfixable, 'web_researched_at' => now()->subMinutes(5)]), 30), 'a critical error with no fix is not retried');
        $this->assertFalse(StorySynthesizer::retryDue($this->story('https://www.cbsnews.com/c', ['review_status' => 'needs_research',
            'fact_check' => $fc, 'web_researched_at' => now()->subMinutes(5), 'research_package' => ['hold_reason' => 'No source establishes when the event happened.']]), 30),
            'held by the research, not the fact-check');
    }

    public function test_864_new_coverage_cannot_reopen_a_failed_factual_rewrite(): void
    {
        $post = $this->story('https://www.cbsnews.com/a', ['review_status' => 'needs_research',
            'web_researched_at' => now()->subHour(), 'research_package' => ['hold_reason' => 'Fact-check still failed after one automatic rewrite: attribution']]);
        SourcePolicy::saveRecheckState($post, ['found_at' => now()->toIso8601String()]);
        $this->assertFalse(StorySynthesizer::retryDue($post, 30));
        $this->artisan('posts:reverify --dry')->assertSuccessful();
        $this->assertSame('needs_research', $post->refresh()->review_status);
        $this->artisan('posts:reverify')->assertSuccessful();
        $this->assertSame('manual_review', $post->refresh()->review_status);
        EditorialDesk::apply($post, 'retry');
        $this->assertFalse(StorySynthesizer::exhaustedFactCheck($post->refresh()));
        $this->assertNull($post->web_researched_at);
    }

    public function test_reviewed_post_uses_no_model_for_seo_or_caption(): void
    {
        Http::fake();
        $post = $this->story('https://www.cbsnews.com/a', ['review_status' => 'ready',
            'research_package' => ['openai_editor' => ['final_review' => true]]]);
        $body = $post->body;
        $result = app(\App\Services\SeoOptimizer::class)->optimizePost($post);
        $this->assertSame('local', $result['engine']);
        $this->assertSame($post->title, app(\App\Services\SocialCaptionService::class)->for($post));
        $this->assertSame($body, $post->refresh()->body);
        Http::assertNothingSent();
    }

    public function test_same_story_matching(): void
    {
        $this->assertTrue(SourcePolicy::sameStory('Thomas Begay, last of original Navajo Code Talkers, dies at 101', 'Navajo Code Talker Thomas Begay dies at 101'));
        $this->assertFalse(SourcePolicy::sameStory('Thomas Begay, Navajo Code Talker, dies', 'Transcript delivery system for tax professionals'));
    }

    private function fakeSearch(array $results): void
    {
        Setting::put('searxng_url', 'http://searx.test');
        Http::fake(['searx.test/*' => Http::response(['results' => $results])]);
    }

    public function test_a_free_recheck_finds_a_new_source_and_only_then_the_ai_retries(): void
    {
        $post = $this->story('https://example-local-blog.com/a', ['review_status' => 'needs_research', 'web_researched_at' => now()->subMinutes(11)]);
        $this->assertFalse(StorySynthesizer::retryDue($post, 30), 'no blind AI retry');

        $this->fakeSearch([
            ['url' => 'https://www.msn.com/x', 'title' => 'Texas A&M military leader retires after failing to report assault'],   // a copy
            ['url' => 'https://www.cbsnews.com/news/x', 'title' => 'Texas A&M military leader retires after he failed to report assault claim'],
        ]);
        $this->artisan('posts:reverify')->assertSuccessful();

        $this->assertSame(['cbsnews.com'], SourcePolicy::recheckState($post)['found']);
        $this->assertTrue(StorySynthesizer::retryDue($post->fresh(), 30));
    }

    public function test_without_a_new_source_it_is_skipped_after_the_last_check(): void
    {
        $post = $this->story('https://example-local-blog.com/a', ['review_status' => 'needs_research', 'web_researched_at' => now()->subMinutes(11)]);
        $this->fakeSearch([['url' => 'https://www.irs.gov/x', 'title' => 'Transcript delivery system']]);

        $this->artisan('posts:reverify')->assertSuccessful();           // check 1 (10 min)
        $this->assertSame(1, SourcePolicy::recheckState($post)['checks']);
        $this->artisan('posts:reverify')->assertSuccessful();           // not due yet
        $this->assertSame(1, SourcePolicy::recheckState($post)['checks']);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->artisan('posts:reverify')->assertSuccessful();           // check 2 (30 min)
        Carbon::setTestNow(now()->addMinutes(61));
        $this->artisan('posts:reverify')->assertSuccessful();           // check 3 (60 min)
        $this->assertSame('needs_research', $post->fresh()->review_status);
        $this->assertFalse(StorySynthesizer::retryDue($post->fresh(), 30), 'the AI never re-ran it');

        $this->artisan('posts:reverify')->assertSuccessful();           // all checks used → skipped
        $post->refresh();
        $this->assertSame('rejected', $post->review_status);
        $this->assertNull($post->queued_at);
        $this->assertSame('skipped', $post->research_package['verification']['decision']);
    }

    public function test_manual_review_waits_for_the_editor_and_every_override_is_logged(): void
    {
        $post = $this->story('https://www.foxnews.com/a', ['review_status' => 'manual_review', 'web_researched_at' => now()->subHours(3)]);
        Setting::put('reverify_minutes', '10');
        $this->fakeSearch([]);
        SourcePolicy::saveRecheckState($post, ['checks' => 1]);
        $this->artisan('posts:reverify')->assertSuccessful();
        $this->assertSame('manual_review', $post->fresh()->review_status, 'not skipped: the editor decides');

        $user = \App\Models\User::factory()->create();
        EditorialDesk::apply($post->fresh(), 'approve', $user->id, 'Checked the documents');
        $post->refresh();
        $this->assertNull($post->review_status);
        $this->assertNull($post->web_researched_at, 'written by the AI next');
        $this->assertSame('approved_manual', $post->research_package['verification']['decision']);
        $this->assertSame(1, SourcePolicy::requiredSources($post, 2));

        EditorialDesk::apply($post, 'prioritize', $user->id);
        $this->assertSame(90, (int) $post->fresh()->editorial_score);
        EditorialDesk::apply($post->fresh(), 'reject', $user->id, 'Not for us');
        $this->assertSame('rejected', $post->fresh()->review_status);

        $log = EditorialOverride::where('post_id', $post->id)->orderBy('id')->get();
        $this->assertSame(['approve', 'prioritize', 'reject'], $log->pluck('action')->all());
        $this->assertSame('manual_review', $log[0]->from_status);
        $this->assertSame($user->id, $log[0]->user_id);
    }
}

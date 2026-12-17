<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Post;
use App\Models\Setting;
use App\Services\ArticleFetcher;
use App\Services\EditorialPipeline;
use App\Services\FactChecker;
use App\Services\ResearchAnalyst;
use App\Services\Rewriter;
use App\Services\WebResearcher;
use App\Support\AiModels;
use App\Support\ArticleSections;
use App\Support\FinalCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * BRAVE → GPT-5.4 RESEARCH → GPT-5.4-mini WRITING → GPT-5.4 FACT-CHECK → FINAL CHECK.
 * The eight regression scenarios from the brief, run through the real pipeline
 * with the AI and page fetching faked (no network).
 */
class ResearchPipelineTest extends TestCase
{
    use RefreshDatabase, Concerns\ResearchFixtures;

    private Category $news;

    /** @var array<string,array> stage => request data */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->news = Category::create(['name' => 'US News', 'slug' => 'us-news']);
        Category::create(['name' => 'Opinion', 'slug' => 'opinion']);
        Setting::put('openai_key', 'test');
        Setting::put('min_publish_words', '150');
        Setting::put('openai_editor_articles_per_day', '12');   // budget pacing independent of the test date
    }

    /** Pages by URL: [url => text]. */
    private function pages(array $pages): void
    {
        $fetcher = \Mockery::mock(ArticleFetcher::class);
        // Each outlet has its own headline and opening (identical ones are treated as republished copies).
        $fetcher->shouldReceive('extract')->andReturnUsing(fn ($url) => [
            'text' => isset($pages[$url]) ? 'Reporting by ' . parse_url($url, PHP_URL_HOST) . '. ' . $pages[$url] : null,
            'title' => 'Report from ' . parse_url($url, PHP_URL_HOST), 'image' => null,
            'published_at' => now()->toIso8601String(), 'modified_at' => null,
        ]);
        $this->app->instance(ArticleFetcher::class, $fetcher);
    }

    private static int $textCalls = 0;

    /** Each call yields distinct wording (separate outlets do not copy each other word for word). */
    private function text(string $topic, int $n = 30): string
    {
        $k = ++self::$textCalls;
        $out = '';
        for ($i = 1; $i <= $n; $i++) {
            $out .= "Officials{$k} said detail {$i} of the {$topic} was{$k}a confirmed{$k}b on Monday by{$k}c investigators at{$k}d the scene{$k}e. ";
        }

        return $out;
    }

    private function article(string $extra = ''): string
    {
        $b = '';
        for ($i = 1; $i <= 12; $i++) {
            $b .= "<p>Police confirmed point {$i} about the shooting near Farragut Square on Monday, according to <a href=\"https://mpdc.dc.gov/x\">the Metropolitan Police Department</a>.</p>";
        }

        return $b . $extra;
    }

    private array $research = [];

    private array $responses = [];

    private bool $faked = false;

    private int $cuts = 0;

    private bool $recheckFailsAfterEditor = false;

    private int $editorCalls = 0;

    private int $factChecks = 0;

    private array $cutRequests = [];

    /** Fake every AI stage; $research is the package, $responses per stage. Re-callable within a test. */
    private function ai(array $research, array $responses = []): void
    {
        $this->research = $research;
        $this->responses = $responses;
        if ($this->faked) {
            return;   // Http fakes stack; the one closure reads the current responses
        }
        $this->faked = true;
        Http::fake(['api.openai.com/*' => function ($request) {
            $research = $this->research;
            $responses = $this->responses;
            $stage = $request['response_format']['json_schema']['name'] ?? 'other';
            $this->sent[$stage] = $request->data();
            if ($stage === 'openai_source_editor') {
                $this->editorCalls++;
            }
            if ($stage === 'fact_check') {
                $this->factChecks++;
            }
            if ($stage === 'fact_check' && $this->recheckFailsAfterEditor && isset($this->sent['openai_source_editor'])) {
                return Http::response(['choices' => [['message' => ['content' => json_encode(['claims_checked' => 8,
                    'issues' => [['severity' => 'critical', 'claim' => 'Officials said detail 1', 'problem' => 'Not what the source says.', 'fix' => 'Remove it.']],
                    'source_conflicts' => [], 'unverified' => [], 'sensitive' => true, 'summary' => 'Unsupported.'])], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]]);
            }
            if (array_key_exists($stage, $responses) && $responses[$stage] === 500) {
                return Http::response(['error' => ['message' => 'server error']], 500);
            }
            // 'fact_check_cut' => N: the first N fact-check answers run past the output limit.
            if ($stage === 'fact_check' && ($responses['fact_check_cut'] ?? 0) > $this->cuts) {
                $this->cuts++;
                $this->cutRequests[] = $request->data();

                return Http::response(['choices' => [['message' => ['content' => '{"claims_checked": 9, "issues": [{"claim": "'], 'finish_reason' => 'length']],
                    'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 8192]]);
            }
            // '_other_incident' => URL: mark whichever packet carries that URL as a different
            // incident, by the numbering the research model actually sees (sources are tier-sorted).
            if ($stage === 'research' && isset($research['_other_incident'])) {
                preg_match_all('/--- PACKET (\d+) .*?\nURL: (\S+)/s', (string) $request['messages'][1]['content'], $m, PREG_SET_ORDER);
                $research['packets'] = array_map(fn ($p) => ['packet' => (int) $p[1], 'same_event' => $p[2] !== $research['_other_incident'],
                    'published' => '', 'updated' => '', 'note' => $p[2] === $research['_other_incident'] ? 'Different incident (Nov 2025).' : ''], $m);
                unset($research['_other_incident']);
            }
            $data = match ($stage) {
                'research' => $research,
                'article_write', 'article_fix' => $responses[$stage] ?? ['headline' => 'Police say National Guard member was shot in Washington, DC',
                    'body' => $this->article(), 'excerpt' => 'Police confirmed the shooting.', 'story_type' => 'crime', 'meta_title' => 'Guard member shot',
                    'meta_description' => 'Police confirmed a National Guard member was shot in Washington, D.C.', 'corrections' => [], 'update_note' => '', 'change_summary' => '',
                    'status' => 'ready', 'reporting_gaps' => []],
                'fact_check' => $this->recheckFailsAfterOwnWords && isset($this->sent['own_words']) ? ['claims_checked' => 8, 'issues' => [['severity' => 'critical', 'claim' => 'police had confirmed', 'problem' => 'Not in any source.', 'fix' => 'Remove it.']],
                    'source_conflicts' => [], 'unverified' => [], 'source_support' => [], 'sensitive' => true, 'summary' => 'Unsupported.'] : ($responses['fact_check'] ?? ['claims_checked' => 8, 'issues' => [], 'source_conflicts' => [], 'unverified' => [],
                    'source_support' => [['source' => 1, 'claims' => ['shooting confirmed']]], 'sensitive' => true, 'summary' => 'Verified.']),
                'own_words' => $responses['own_words'] ?? [],
                'openai_source_editor' => $responses['openai_source_editor'] ?? ['decision' => 'approved', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [], 'edits' => []],
                default => [],
            };

            return Http::response(['choices' => [['message' => ['content' => json_encode($data)], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]]);
        }]);
    }

    private function story(array $sourceUrls, array $attrs = []): Post
    {
        return Post::create($attrs + [
            'title' => 'Police say National Guard member was shot in Washington, DC', 'slug' => 'guard-' . uniqid(),
            'body' => $this->article(), 'category_id' => $this->news->id, 'status' => 'draft', 'queued_at' => now(),
            'source_url' => $sourceUrls[0], 'is_breaking' => true,
            'sources' => array_map(fn ($u) => ['name' => parse_url($u, PHP_URL_HOST), 'url' => $u], $sourceUrls),
        ]);
    }

    // ── TEST 1 — two different National Guard shootings ────────────────────

    public function test_1_a_different_incident_is_excluded_before_writing(): void
    {
        $oct = 'https://www.foxnews.com/us/guard-shot-oct-2026';
        $nov = 'https://www.oldnews.com/guard-shot-white-house-nov-2025';
        $wapo = 'https://www.washingtonpost.com/dc/guard-shot-farragut';
        $this->pages([$oct => $this->text('Farragut Square shooting'), $nov => $this->text('November 2025 White House shooting'), $wapo => $this->text('Farragut shooting')]);
        $this->ai($this->researchPackage() + ['_other_incident' => $nov]);
        $post = $this->story([$oct, $nov, $wapo]);

        $this->assertNull(app(EditorialPipeline::class)->processDraft($post, 2));
        $post->refresh();

        $writerPrompt = $this->sent['article_write']['messages'][1]['content'];
        $this->assertStringNotContainsString($nov, $writerPrompt);           // never reaches the writer
        $this->assertStringContainsString($oct, $writerPrompt);
        $this->assertStringContainsString('VERIFIED RESEARCH PACKAGE', $writerPrompt);
        $this->assertStringContainsString('AP style ("Oct. 13"', $writerPrompt);
        $this->assertNotContains($nov, array_column($post->sources, 'url'));
        $this->assertSame('ready', $post->review_status);
        $this->assertSame(now()->toDateString() . '|washington-dc|shooting', $post->event_key);
        $this->assertStringContainsString('DIFFERENT incident', $this->sent['fact_check']['messages'][0]['content'] ?? '');
        $this->assertNotSame(
            ResearchAnalyst::eventKey(['event_date' => '2025-11-26', 'where' => 'Washington, D.C.', 'event_type' => 'shooting']),
            $post->event_key,
        );
    }

    // ── TEST 2 — El Niño: the newer development leads, the September item is dated background ──

    public function test_2_newer_development_leads_and_older_announcement_is_dated_background(): void
    {
        $package = $this->researchPackage([
            'event' => ['title' => 'California El Niño outlook', 'where' => 'California', 'event_type' => 'weather-outlook', 'event_date' => now()->subDay()->toDateString(), 'ongoing' => true],
            'newsworthiness' => 'new_development', 'breaking_eligible' => false,
            'latest_development' => ['date' => now()->toDateString(), 'summary' => 'NOAA raised the odds of a strong El Niño.'],
            'background' => [['fact' => 'On Sept. 12 the governor declared a preparedness emergency.', 'packets' => [2]]],
        ]);
        $block = ResearchAnalyst::writerBlock($package);
        $this->assertStringContainsString('NOAA raised the odds', $block);
        $this->assertStringContainsString('BACKGROUND (older — always give its date, never present as new)', $block);
        $this->assertStringContainsString('Sept. 12', $block);
        $this->assertNull(ResearchAnalyst::assess($package)['hold']);

        // Its newest development being 3 weeks old makes it NOT current news.
        $stale = array_replace_recursive($package, ['latest_development' => ['date' => now()->subWeeks(3)->toDateString()]]);
        $this->assertStringContainsString('not current news', (string) ResearchAnalyst::assess($stale)['hold']);
    }

    // ── TEST 3 — Norte Fire: superseded evacuation info is caught before publishing ──

    public function test_3_developing_story_with_newer_coverage_is_sent_back_before_publication(): void
    {
        $post = $this->story(['https://www.ktla.com/norte-fire'], [
            'title' => 'Norte Fire evacuation orders issued', 'review_status' => 'ready', 'web_researched_at' => now()->subHour(),
            'research_package' => $this->researchPackage([
                'event' => ['title' => 'Norte Fire', 'where' => 'California', 'event_type' => 'wildfire', 'ongoing' => true],
                'researched_at' => now()->subHour()->toIso8601String(),
            ]),
        ]);
        $research = \Mockery::mock(WebResearcher::class)->makePartial();
        $research->shouldReceive('newerCoverage')->once()->andReturn([['name' => 'CAL FIRE', 'url' => 'https://www.fire.ca.gov/norte']]);
        $this->app->instance(WebResearcher::class, $research);

        $fails = FinalCheck::failures($post);
        $this->assertArrayHasKey('superseded', $fails);
        $this->assertStringContainsString('CAL FIRE', $fails['superseded']);
        $this->assertNull($post->fresh()->web_researched_at);                  // back through research
    }

    public function test_a_ready_draft_written_before_research_existed_is_sent_through_research_once(): void
    {
        $post = $this->story(['https://www.nypost.com/a'], ['review_status' => 'ready', 'web_researched_at' => now()->subHour()]);

        $this->assertArrayHasKey('not-researched', FinalCheck::failures($post));
        $this->assertNull($post->fresh()->web_researched_at);                  // posts:synthesize picks it up

        $post->forceFill(['web_researched_at' => now()])->saveQuietly();
        FinalCheck::failures($post->fresh());
        $this->assertNotNull($post->fresh()->web_researched_at);               // only once
    }

    // ── Length from research, expand pass, Story of Hope freshness ─────────

    public function test_writer_gets_a_research_backed_length_target_and_short_verified_stories_are_expanded(): void
    {
        Setting::put('min_publish_words', '500');
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $long = '';
        for ($i = 1; $i <= 40; $i++) {
            $long .= "<p>Investigators described step {$i} of the response near Farragut Square on Monday, according to <a href=\"https://mpdc.dc.gov/x\">the police</a>.</p>";
        }
        $this->ai($this->researchPackage(), [
            'article_write' => ['headline' => 'Police say National Guard member was shot in Washington, DC', 'body' => $this->article(),
                'excerpt' => 'E', 'story_type' => 'political', 'meta_title' => 'M', 'meta_description' => 'D', 'corrections' => [],
                'update_note' => '', 'change_summary' => '', 'status' => 'ready', 'reporting_gaps' => []],
            'article_fix' => ['headline' => 'Police say National Guard member was shot in Washington, DC', 'body' => $long,
                'excerpt' => 'E', 'story_type' => 'political', 'meta_title' => 'M', 'meta_description' => 'D', 'corrections' => [],
                'update_note' => '', 'change_summary' => '', 'status' => 'ready', 'reporting_gaps' => []],
        ]);
        $post = $this->story([$url, $other], ['is_breaking' => false]);

        $this->assertNull(app(EditorialPipeline::class)->processDraft($post, 2));
        $this->assertStringContainsString('at least 500 words', $this->sent['article_write']['messages'][1]['content']);
        $this->assertStringContainsString('[MUST FIX — length]', $this->sent['article_fix']['messages'][1]['content']);
        $post->refresh();
        $this->assertGreaterThanOrEqual(500, str_word_count(strip_tags($post->body)));    // regular story, expanded
        $this->assertSame('ready', $post->review_status);
        $this->assertArrayHasKey('article_fix', $post->ai_usage['by_stage']);            // its cost is added, not lost
        $this->assertArrayHasKey('research', $post->ai_usage['by_stage']);
    }

    public function test_story_of_hope_is_judged_as_human_interest_not_breaking_news(): void
    {
        $days = fn (int $n) => now()->subDays($n)->toDateString();
        $hope = $this->researchPackage(['section' => 'story-of-hope', 'newsworthiness' => 'republished_old_event', 'breaking_eligible' => true,
            'event' => ['event_date' => ''], 'latest_development' => ['date' => $days(3)]]);
        $check = ResearchAnalyst::assess($hope);
        $this->assertNull($check['reject']);                 // a 3-day-old feel-good story is current
        $this->assertNull($check['hold']);
        $this->assertFalse($check['breaking']);              // never "breaking"

        // Over-cautious "needs more research" (no exact date / no primary statement) doesn't
        // hold a feel-good story that two independent reports confirm…
        $cautious = array_replace_recursive($hope, ['needs_more_research' => true, 'missing_evidence' => ['An exact date.']]);
        $this->assertNull(ResearchAnalyst::assess($cautious)['hold']);
        // …nor hard news whose dated event, dated latest development and two agreeing
        // sources are established (side gaps stay in missing_evidence for the writer)…
        $hard = array_replace_recursive($cautious, ['section' => 'us-news', 'newsworthiness' => 'new_event', 'event' => ['event_date' => $days(0)], 'latest_development' => ['date' => $days(0)]]);
        $this->assertNull(ResearchAnalyst::assess($hard)['hold']);
        // …but hard news is still held when what it rests on is missing: no event date…
        $undated = array_replace_recursive($hard, ['event' => ['event_date' => '']]);
        $this->assertStringContainsString('could not establish', (string) ResearchAnalyst::assess($undated)['hold']);
        // …or only one source about this event.
        $single = array_replace_recursive($hard, ['packets' => [1 => ['same_event' => false]]]);
        $this->assertStringContainsString('could not establish', (string) ResearchAnalyst::assess($single)['hold']);

        $news = array_replace_recursive($hope, ['section' => 'us-news', 'newsworthiness' => 'new_event', 'event' => ['event_date' => $days(3)]]);
        $this->assertStringContainsString('not current news', (string) ResearchAnalyst::assess($news)['hold']);

        $old = array_replace_recursive($hope, ['latest_development' => ['date' => $days(20)]]);
        $this->assertNotNull(ResearchAnalyst::assess($old)['reject']);   // over two weeks: republished

        $hopeCat = Category::create(['name' => 'Story of Hope', 'slug' => 'story-of-hope']);
        $this->assertNull(\App\Support\PublishGate::staleness(new Post(['category_id' => $hopeCat->id, 'source_published_at' => now()->subDays(2)])));
        $this->assertNotNull(\App\Support\PublishGate::staleness(new Post(['category_id' => $this->news->id, 'source_published_at' => now()->subDays(2)])));

        // The research model is told which section it is judging.
        $this->ai($this->researchPackage());
        $post = $this->story(['https://www.sunnyskyz.com/a'], ['category_id' => $hopeCat->id]);
        app(ResearchAnalyst::class)->analyze(new \App\Services\AiClient, $post, []);
        $this->assertStringContainsString('HUMAN-INTEREST, not breaking news', $this->sent['research']['messages'][0]['content']);
    }

    // ── TEST 4 — similar headlines, different events / same event again ────

    public function test_4_event_identity_not_headline_decides_duplicates(): void
    {
        $url = 'https://www.foxnews.com/us/guard-a';
        $other = 'https://www.washingtonpost.com/dc/guard-b';
        $this->pages([$url => $this->text('Farragut shooting'), $other => $this->text('Farragut shooting')]);

        // Already published: the same event (same date, place, type), same latest development.
        Post::create(['title' => 'Guard member shot in DC', 'slug' => 'old-' . uniqid(), 'body' => '<p>x</p>', 'category_id' => $this->news->id,
            'status' => 'published', 'published_at' => now()->subHour(), 'event_key' => now()->toDateString() . '|washington-dc|shooting',
            'research_package' => $this->researchPackage(), 'push_notified_at' => now(), 'social_posted_at' => now()]);

        $this->ai($this->researchPackage());
        $dup = $this->story([$url, $other]);
        $this->assertStringContainsString('Same event already covered', (string) app(EditorialPipeline::class)->processDraft($dup, 2));
        $this->assertSame('rejected', $dup->fresh()->review_status);

        // Similar headline, but a different incident (other date) → its own story.
        $this->ai($this->researchPackage(['event' => ['event_date' => now()->subYear()->toDateString()], 'newsworthiness' => 'new_development',
            'latest_development' => ['date' => now()->toDateString()]]));
        $different = $this->story([$url, $other], ['slug' => 'diff-' . uniqid()]);
        $this->assertNull(app(EditorialPipeline::class)->processDraft($different, 2));
        $this->assertSame('ready', $different->fresh()->review_status);
    }

    // ── TEST 5 — an old incident republished with today's date ─────────────

    public function test_5_republished_old_event_is_rejected_not_published_as_new(): void
    {
        $url = 'https://www.recycled.com/guard-shooting';
        $other = 'https://www.nbc.com/guard-2025';
        $this->pages([$url => $this->text('November 2025 shooting'), $other => $this->text('November 2025 shooting')]);
        $this->ai($this->researchPackage([
            'event' => ['event_date' => '2025-11-26'], 'newsworthiness' => 'republished_old_event', 'breaking_eligible' => false,
            'latest_development' => ['date' => '2025-11-27'],
        ]));
        $post = $this->story([$url, $other]);

        $why = (string) app(EditorialPipeline::class)->processDraft($post, 2);
        $this->assertStringContainsString('Republished old event', $why);
        $post->refresh();
        $this->assertSame('rejected', $post->review_status);
        $this->assertNull($post->queued_at);
        $this->assertFalse($post->is_breaking);                               // misleading label removed
        $this->assertArrayNotHasKey('article_write', $this->sent);            // nothing was written
        $this->assertArrayHasKey('research', FinalCheck::failures($post));
    }

    // ── TEST 6 — research / fact-check / model failures hold the article ────

    public function test_6_research_failure_holds_the_article_and_records_why(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai([], ['research' => 500]);
        $post = $this->story([$url, $other]);

        $this->assertStringContainsString('research stage failed', (string) app(EditorialPipeline::class)->processDraft($post, 2));
        $post->refresh();
        $this->assertSame('draft', $post->status);
        $this->assertSame('needs_research', $post->review_status);
        $this->assertStringContainsString('gpt-5.4', $post->research_package['error']);
        $this->assertArrayNotHasKey('article_write', $this->sent);
    }

    public function test_6_fact_check_failure_is_never_a_pass(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage(), ['fact_check' => 500]);
        $post = $this->story([$url, $other]);

        app(EditorialPipeline::class)->processDraft($post, 2);
        $post->refresh();
        $this->assertSame('needs_research', $post->review_status);
        $this->assertNotEmpty($post->fact_check['error']);
        $this->assertSame('draft', $post->status);
    }

    public function test_6_unavailable_model_holds_instead_of_falling_back(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5.4-mini']]])]);
        $error = null;
        $package = app(ResearchAnalyst::class)->analyze(new \App\Services\AiClient, $this->story(['https://a.test/x']), [], $error);
        $this->assertNull($package);
        $this->assertStringContainsString('gpt-5.4 is not available', $error);
    }

    // ── TEST 7 — the writer stays gpt-5.4-mini ──────────────────────────────

    public function test_7_models_are_separate_and_the_writer_stays_mini(): void
    {
        $this->assertSame('gpt-5.4', AiModels::research());
        $this->assertSame('gpt-5.4-mini', AiModels::writer());
        $this->assertSame('gpt-5.4', AiModels::factCheck());
        $this->assertSame('medium', AiModels::researchEffort());
        $this->assertSame([2.50, 0.25, 15.00], AiModels::price('gpt-5.4-2026-03-05'));
        $this->assertSame([0.75, 0.075, 4.50], AiModels::price('gpt-5.4-mini'));

        // Utility calls (e.g. the editorial score) use the writing model, not gpt-5.4.
        $model = null;
        Http::fake(['api.openai.com/*' => function ($r) use (&$model) {
            $model = $r['model'];
            return Http::response(['choices' => [['message' => ['content' => json_encode(['score' => 70, 'urgent' => false, 'reason' => 'ok'])]]]]);
        }]);
        app(Rewriter::class)->score('Headline', 'Summary', 'politics');
        $this->assertSame('gpt-5.4-mini', $model);

        // Saved settings win over the defaults.
        Setting::put('research_model', 'gpt-5.5');
        $this->assertSame('gpt-5.5', AiModels::research());
    }

    // ── TEST 8 — formatting rules hold through the pipeline ─────────────────

    public function test_8_pipeline_output_has_no_disabled_sections_and_keeps_inline_attribution(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage(), ['article_write' => ['headline' => 'Police say National Guard member was shot in Washington, DC',
            'body' => $this->article('<h2>Key Takeaways</h2><ul><li>Shot.</li></ul><h2>Our Take</h2><p>We think so.</p><h2>Sources</h2><ul><li>AP</li></ul>'),
            'excerpt' => 'E', 'story_type' => 'crime', 'meta_title' => 'M', 'meta_description' => 'D', 'takeaways' => ['x'], 'corrections' => [],
            'update_note' => '', 'change_summary' => '', 'status' => 'ready', 'reporting_gaps' => []]]);
        $post = $this->story([$url, $other]);

        app(EditorialPipeline::class)->processDraft($post, 2);
        $post->refresh();
        $this->assertSame([], ArticleSections::found($post->body));
        $this->assertEmpty($post->takeaways);
        $this->assertStringContainsString('href="https://mpdc.dc.gov/x"', $post->body);   // inline attribution kept
    }

    // ── Cost tracking per model ─────────────────────────────────────────────

    public function test_costs_are_recorded_per_model_at_each_models_price(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage());
        $post = $this->story([$url, $other]);

        app(EditorialPipeline::class)->processDraft($post, 2);
        $u = $post->fresh()->ai_usage;
        // research + fact-check on gpt-5.4: 1000 in × $2.50 + 200 out × $15 per 1M = $0.0055 each.
        $this->assertEqualsWithDelta(0.0110, $u['by_model']['gpt-5.4']['usd'], 0.00001);
        // writing on gpt-5.4-mini: 1000 × $0.75 + 200 × $4.50 per 1M = $0.00165.
        $this->assertEqualsWithDelta(0.00165, $u['by_model']['gpt-5.4-mini']['usd'], 0.00001);
        $this->assertEqualsWithDelta(0.01265, $u['estimated_usd'], 0.0001);
        $this->assertArrayHasKey('brave_requests', $u);
        $this->assertArrayNotHasKey('openai_source_editor', $this->sent);   // the editor is off by default
    }

    // ── Optional OpenAI editor ──────────────────────────────────────────────

    private function throughEditor(mixed $editorReply): Post
    {
        config(['services.openai.editor_enabled' => true, 'services.openai.editor_key' => 'editor-test']);
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage(), ['openai_source_editor' => $editorReply]);
        $post = $this->story([$url, $other]);
        app(EditorialPipeline::class)->processDraft($post, 2);

        return $post->refresh();
    }

    /** Our article without links: twelve plain paragraphs. */
    private function plainArticle(): string
    {
        $b = '';
        for ($i = 1; $i <= 12; $i++) {
            $b .= "<p>Police confirmed point {$i} about the shooting near Farragut Square on Monday, officials told reporters at a briefing near the White House.</p>";
        }

        return $b;
    }

    /** Runs a plain-text draft whose first four paragraphs a source repeats word for word. */
    private function throughOwnWords(array $rewrites, bool $recheckFails = false): Post
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $copy = '';
        for ($i = 1; $i <= 4; $i++) {
            $copy .= "Police confirmed point {$i} about the shooting near Farragut Square on Monday, officials told reporters at a briefing near the White House. ";
        }
        $this->pages([$url => $copy . $this->text('shooting', 10), $other => $this->text('shooting')]);
        $write = ['headline' => 'Police say National Guard member was shot in Washington, DC', 'body' => $this->plainArticle(), 'excerpt' => 'Police confirmed the shooting.',
            'story_type' => 'crime', 'meta_title' => 'Guard member shot', 'meta_description' => 'Police confirmed a National Guard member was shot in Washington, D.C.',
            'corrections' => [], 'update_note' => '', 'change_summary' => '', 'status' => 'ready', 'reporting_gaps' => []];
        $this->ai($this->researchPackage(), ['article_write' => $write, 'article_fix' => $write, 'own_words' => ['rewrites' => $rewrites]]);
        if ($recheckFails) {
            $this->recheckFailsAfterOwnWords = true;
        }
        $post = $this->story([$url, $other], ['body' => $this->plainArticle()]);
        app(EditorialPipeline::class)->processDraft($post, 2);

        return $post->refresh();
    }

    private bool $recheckFailsAfterOwnWords = false;

    public function test_sentences_copied_from_a_source_are_rewritten_by_the_local_model_and_checked_again(): void
    {
        $post = $this->throughOwnWords(array_map(fn ($i) => ['n' => $i, 'text' => "At a White House briefing, officials said police had verified item {$i} of the Farragut Square case from Monday."], range(1, 4)));

        $this->assertArrayHasKey('own_words', $this->sent);
        $this->assertStringContainsString('1. Police confirmed point 1 about the shooting', $this->sent['own_words']['messages'][1]['content']);
        $this->assertStringContainsString('police had verified item 2 of the Farragut Square case', $post->body);
        $this->assertStringNotContainsString('Police confirmed point 2 about', $post->body);
        $this->assertStringContainsString('Police confirmed point 9 about', $post->body);   // never copied: untouched
        $this->assertSame('ready', $post->review_status);
    }

    public function test_an_own_words_rewrite_that_fails_the_fact_check_is_not_used(): void
    {
        $post = $this->throughOwnWords(array_map(fn ($i) => ['n' => $i, 'text' => "At a White House briefing, officials said police had verified item {$i} of the Farragut Square case from Monday."], range(1, 4)), true);

        $this->assertArrayHasKey('own_words', $this->sent);
        $this->assertStringContainsString('Police confirmed point 2 about the shooting', $post->body);   // the draft as it was
        $this->assertStringNotContainsString('police had verified item', $post->body);
    }

    public function test_a_rewrite_that_adds_a_number_is_rejected_in_code(): void
    {
        $post = $this->throughOwnWords(array_map(fn ($i) => ['n' => $i, 'text' => "Police confirmed {$i} of 75 points about the Farragut Square shooting on Monday, officials told reporters at a briefing near the White House."], range(1, 4)));

        $this->assertStringContainsString('Police confirmed point 1 about the shooting', $post->body);
        $this->assertStringNotContainsString('75', $post->body);
    }
    // 16 Dec 2026, #805 and #806: the fact-check answer ran past the local model's output limit and both stories were held.
    public function test_a_cut_off_fact_check_is_retried_once_with_a_shorter_answer(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage(), ['fact_check_cut' => 1]);
        $post = $this->story([$url, $other]);
        app(EditorialPipeline::class)->processDraft($post, 2);
        $post->refresh();

        $this->assertSame(1, $this->cuts);
        $this->assertSame('ready', $post->review_status, json_encode($post->fact_check));
        $this->assertStringContainsString('WAS CUT OFF', $this->sent['fact_check']['messages'][1]['content']);
        $this->assertSame('low', $this->sent['fact_check']['reasoning_effort'] ?? null);
        $this->assertSame(FactChecker::RETRY_ISSUES, $this->sent['fact_check']['response_format']['json_schema']['schema']['properties']['issues']['maxItems']);
    }

    public function test_a_critical_finding_whose_fix_changes_nothing_does_not_hold_the_story(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $noOp = ['claims_checked' => 9, 'issues' => [['severity' => 'critical', 'claim' => "The headline 'Police say National Guard member was shot in Washington, DC' states it as fact",
            'problem' => 'The headline should reflect that police said it.', 'fix' => "Change headline to: 'Police say National Guard member was shot in Washington, D.C.'"]],
            'source_conflicts' => [], 'unverified' => [], 'sensitive' => true, 'summary' => 'Headline wording.'];
        $this->ai($this->researchPackage(), ['fact_check' => $noOp]);
        $post = $this->story([$url, $other]);
        app(EditorialPipeline::class)->processDraft($post, 2);
        $post->refresh();

        $this->assertSame('ready', $post->review_status, json_encode($post->fact_check));
        $this->assertSame('minor', $post->fact_check['issues'][0]['severity']);
        $this->assertStringContainsString('leaves the text as it is', $post->fact_check['issues'][0]['problem']);
    }

    public function test_a_fact_check_cut_off_twice_still_holds_the_story(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage(), ['fact_check_cut' => 99]);
        $post = $this->story([$url, $other]);
        app(EditorialPipeline::class)->processDraft($post, 2);
        $post->refresh();

        $this->assertNotSame('ready', $post->review_status);
        $this->assertNotSame('published', $post->status);
        $this->assertStringContainsString('cut off', (string) ($post->fact_check['error'] ?? ''));
    }

    public function test_own_words_edits_skip_unchanged_empty_and_unknown_rewrites(): void
    {
        $edits = EditorialPipeline::ownWordsEdits(['A b c.', 'D e f.'], [['n' => 1, 'text' => 'A b c.'], ['n' => 2, 'text' => 'New d.'], ['n' => 3, 'text' => 'x'], ['n' => 2, 'text' => 'again']]);
        $this->assertSame([['type' => 'style', 'field' => 'body', 'original' => 'D e f.', 'replacement' => 'New d.', 'reason' => 'own words']], $edits);
    }

    public function test_when_openai_is_down_the_local_draft_carries_on_unchanged(): void
    {
        $post = $this->throughEditor(500);
        $this->assertArrayHasKey('openai_source_editor', $this->sent);
        $this->assertSame('ready', $post->review_status);
        $this->assertSame('skipped', $post->research_package['openai_editor']['outcome']);
        $this->assertSame('openai_unavailable', $post->research_package['openai_editor']['reason_code']);
        $this->assertSame($this->article(), $post->body);
        $this->assertSame('skipped', \App\Models\EditorReview::sole()->outcome);   // recorded for the monitor
    }

    public function test_an_openai_correction_backed_by_a_source_is_applied_and_checked_again(): void
    {
        $post = $this->throughEditor(['decision' => 'corrected', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [],
            'edits' => [['type' => 'fact', 'field' => 'body', 'original' => 'Police confirmed point 1 about',
                'replacement' => 'Officials said detail 1 of', 'source_index' => 0, 'quote' => 'detail 1 of the shooting', 'reason' => 'per the source']]]);
        $this->assertSame('corrected', $post->research_package['openai_editor']['outcome'], json_encode($post->research_package['openai_editor']));
        $this->assertStringContainsString('<p>Officials said detail 1 of the shooting near Farragut Square', $post->body);
        $this->assertSame('ready', $post->review_status);
    }

    // 17 Dec 2026: with OpenAI on, nothing was published for 3.5 hours (16 Dec 11:24-15:00). By default the editor
    // now improves a story the local check passed and never stops it.
    public function test_by_default_an_unsettled_openai_concern_is_recorded_and_the_checked_draft_goes_out(): void
    {
        $post = $this->throughEditor(['decision' => 'approved', 'hold_reason' => '', 'search_requests' => [], 'edits' => [],
            'concerns' => [['claim' => 'near Farragut Square', 'problem' => 'no source places it there']]]);
        $this->assertSame('ready', $post->review_status, json_encode($post->fact_check));
        $this->assertSame('sent_back', $post->research_package['openai_editor']['outcome']);
        $this->assertStringContainsString('no source places it there', json_encode($post->research_package['openai_editor']));
        $this->assertSame($this->article(), $post->body);
        $this->assertNull(collect($post->fact_check['issues'] ?? [])->firstWhere('source', 'openai_editor'));
    }

    public function test_by_default_an_openai_hold_does_not_stop_the_checked_draft(): void
    {
        $post = $this->throughEditor(['decision' => 'hold', 'hold_reason' => 'The sources disagree on where it happened.', 'concerns' => [], 'search_requests' => [], 'edits' => []]);
        $this->assertSame('ready', $post->review_status);
        $this->assertSame('held', $post->research_package['openai_editor']['outcome']);
        $this->assertEmpty($post->research_package['hold_reason'] ?? null);
    }

    public function test_by_default_an_openai_correction_is_used_without_a_second_local_fact_check(): void
    {
        $this->recheckFailsAfterEditor = true;   // would fail, if it ran
        $post = $this->throughEditor(['decision' => 'corrected', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [],
            'edits' => [['type' => 'fact', 'field' => 'body', 'original' => 'Police confirmed point 1 about',
                'replacement' => 'Officials said detail 1 of', 'source_index' => 0, 'quote' => 'detail 1 of the shooting', 'reason' => 'per the source']]]);
        $this->assertSame(1, $this->factChecks, 'only the check before OpenAI');
        $this->assertSame('ready', $post->review_status, json_encode($post->fact_check));
        $this->assertStringContainsString('<p>Officials said detail 1 of the shooting near Farragut Square', $post->body);
        $this->assertTrue($post->fact_check['openai_corrected']);
    }

    public function test_a_correction_the_local_recheck_fails_is_not_used_and_the_checked_draft_goes_out(): void
    {
        Setting::put('openai_editor_local_recheck', '1');
        $this->recheckFailsAfterEditor = true;
        $post = $this->throughEditor(['decision' => 'corrected', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [],
            'edits' => [['type' => 'fact', 'field' => 'body', 'original' => 'Police confirmed point 1 about',
                'replacement' => 'Officials said detail 1 of', 'source_index' => 0, 'quote' => 'detail 1 of the shooting', 'reason' => 'per the source']]]);
        $this->assertSame('ready', $post->review_status, json_encode($post->fact_check));
        $this->assertSame($this->article(), $post->body);
        $this->assertStringContainsString('local re-check of the corrected draft failed', $post->research_package['openai_editor']['correction_not_used']);
    }

    public function test_a_story_is_reviewed_by_openai_only_once(): void
    {
        $post = $this->throughEditor(['decision' => 'approved', 'hold_reason' => '', 'concerns' => [], 'search_requests' => [], 'edits' => []]);
        $this->assertSame(1, $this->editorCalls);
        app(EditorialPipeline::class)->processDraft($post->refresh(), 2);
        $this->assertSame(1, $this->editorCalls);
        $this->assertSame(1, \App\Models\EditorReview::count());
    }

    public function test_an_openai_hold_sends_the_article_to_manual_review(): void
    {
        Setting::put('openai_editor_can_block', '1');
        $post = $this->throughEditor(['decision' => 'hold', 'hold_reason' => 'The sources disagree on where it happened.', 'concerns' => [], 'search_requests' => [], 'edits' => []]);
        $this->assertSame('manual_review', $post->review_status);
        $this->assertStringContainsString('OpenAI editor: The sources disagree', $post->research_package['hold_reason']);
        $this->assertSame('held', $post->research_package['openai_editor']['outcome']);
    }

    public function test_an_openai_concern_it_could_not_settle_goes_back_to_the_local_rewrite_never_to_publication(): void
    {
        Setting::put('openai_editor_can_block', '1');
        $post = $this->throughEditor(['decision' => 'approved', 'hold_reason' => '', 'search_requests' => [], 'edits' => [],
            'concerns' => [['claim' => 'near Farragut Square', 'problem' => 'no source places it there']]]);
        $this->assertSame('needs_rewrite', $post->review_status);
        $this->assertSame('sent_back', $post->research_package['openai_editor']['outcome']);
        $issue = collect($post->fact_check['issues'])->firstWhere('source', 'openai_editor');
        $this->assertSame('critical', $issue['severity']);
        $this->assertStringContainsString('OpenAI editor: no source places it there', $issue['problem']);
        // The existing one-rewrite loop takes it, with the concern in the local model's findings.
        $this->assertTrue(\App\Services\StorySynthesizer::fixableFactCheck($post));
        $this->assertStringContainsString('near Farragut Square', \App\Services\StorySynthesizer::previousFindings($post));
        $this->assertNotEmpty(\App\Support\PublishGate::failures($post));
    }

    public function test_the_admin_switch_turns_the_editor_on_without_a_restart(): void
    {
        $url = 'https://www.foxnews.com/us/a';
        $other = 'https://www.apnews.com/a';
        $this->pages([$url => $this->text('shooting'), $other => $this->text('shooting')]);
        $this->ai($this->researchPackage());
        config(['services.openai.editor_enabled' => false]);
        Setting::put('openai_editor_enabled', '1');
        \App\Support\EditorSettings::storeKey('sk-admin-saved-key-1234');
        app(EditorialPipeline::class)->processDraft($post = $this->story([$url, $other]), 2);
        $this->assertArrayHasKey('openai_source_editor', $this->sent);
        $this->assertSame('approved', $post->refresh()->research_package['openai_editor']['outcome']);
    }
}

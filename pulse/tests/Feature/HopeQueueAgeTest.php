<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\IngestedItem;
use App\Models\IngestSource;
use App\Models\Setting;
use App\Services\IngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 7 Dec: the ranked queue dropped every waiting feed story older than 6 hours, Story of Hope included. Good-news
 * feeds post a few stories a day and the section posts every 5 hours, so its stories were gone before their turn,
 * although the publish rules allow human-interest stories ResearchAnalyst::HUMAN_INTEREST_DAYS.
 */
class HopeQueueAgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_waiting_story_of_hope_keeps_for_days_while_news_keeps_its_hour_limit(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::now('America/New_York')->startOfDay()->setTime(10, 0)->utc());
        Setting::put('ingest_max_age_hours', '6');
        Setting::put('publish_window_start', '22:00');   // outside the window: nothing is taken, only the age rules run
        Setting::put('publish_window_end', '23:00');

        $item = function (string $slug, float $hoursOld) {
            $cat = Category::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $source = IngestSource::create(['name' => "Feed {$slug}", 'feed_url' => "https://feed.test/{$slug}", 'category_id' => $cat->id,
                'is_active' => true, 'auto_publish' => true, 'fetch_images' => false, 'ai_image' => false, 'max_items' => 5]);
            $at = now()->subMinutes((int) ($hoursOld * 60));

            return IngestedItem::create(['ingest_source_id' => $source->id, 'guid' => uniqid(), 'source_url' => 'https://x.test/' . uniqid(),
                'title' => "{$slug} story", 'status' => 'scored', 'editorial_score' => 70,
                'payload' => ['title' => "{$slug} story", 'link' => 'https://x.test/a', 'published_at' => $at->toIso8601String(), 'urgent' => false]]);
        };
        $hope = $item('story-of-hope', 48);
        $news = $item('us-news', 7);

        $this->assertNull(app(IngestService::class)->processBest());

        $this->assertSame('scored', $hope->fresh()?->status, 'a 2-day-old good-news story still waits for its turn');
        $this->assertNull($news->fresh(), 'a 7-hour-old news story is dropped as before');
    }
}

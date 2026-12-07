<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Poll news feeds every minute so stories are found fast (the poll is cheap; only
// NEW items cost anything). ingest:run only queues one IngestSourceJob per feed;
// the `ingest-worker` service processes feeds in parallel, so one slow rewrite no
// longer holds up the others. A breaking story goes straight into the fast lane
// (BreakingPublisher) inside its feed's job. withoutOverlapping(5): the lock
// auto-expires, so an interrupted run can never permanently block future runs.
Schedule::command('ingest:run')->everyMinute()->withoutOverlapping(5);

// Breaking fast lane retry: a breaking draft that couldn't clear the bar at ingest
// (other outlets hadn't covered it yet) is retried every minute for up to 3 hours.
Schedule::command('posts:breaking')->everyMinute()->withoutOverlapping(240)->runInBackground();

// Slot filling for REGULAR stories (only breaking news publishes straight from
// ingest): every 10 minutes, if the pacing gap has passed, the section with the
// largest share of its daily slots still open gets the slot, and its best-ranked
// queued story wins it (StoryRank: final score + coverage + verified − age). Best
// story per slot, not first-come. DailyCap keeps 2 slots for breaking news and
// spreads the rest across 07:00–22:00 New York (~75 min apart at 15/day).
Schedule::command('posts:promote-queued --per-run=1')->everyTenMinutes()->withoutOverlapping(240)->runInBackground();

// Research-first synthesis (the new content model's writer): for queued drafts,
// Brave-search other outlets and write the article under the editorial policy
// BEFORE promotion, so it can clear the multi-source publish bar. Runs ahead of
// promote-queued. No-op until a web-search (Brave) key is configured.
// Every 2 minutes (odd minutes) so a new story starts within ~2 min instead of up to 10;
// it publishes and finishes the post itself, and waits up to 4 min for the one-story lock.
Schedule::command('posts:synthesize --limit=1')->cron('1-59/2 * * * *')->withoutOverlapping(240)->runInBackground();

// Free re-checks of stories held for another source (App\Support\SourcePolicy): one web search
// each, no AI, at the reverify_minutes waits (default 10, 30, 60). A new source sends the story
// back to the AI; after the last check a held story is skipped. Even minutes, between synthesize runs.
Schedule::command('posts:reverify')->cron('*/2 * * * *')->withoutOverlapping(10)->runInBackground();

// Freshness updates: for recently PUBLISHED posts, fold in any later coverage.
// No-op until a web-search key is configured, so it is safe to schedule now.
// If it starts in the same minute as posts:synthesize, the writer waits for the lock (up to 4 min).
Schedule::command('posts:research --limit=4')->cron('5,20,35,50 * * * *')->withoutOverlapping(240)->runInBackground();

// Self-healing: fix any published post with a missing/broken image — INCLUDING
// opinion columns / manual posts (--all), which have no source_url and were
// previously skipped, so an image-gen hiccup on those now heals automatically.
Schedule::command('posts:backfill-images --all --limit=3')->everyTenMinutes()->withoutOverlapping(240)->runInBackground();

// Fast draft recovery (every 5 min): the inline ingest fix already publishes new
// stories at full length in real time, but if one slips to draft (transient AI/
// fetch hiccup) this retries it — re-fetch + rewrite and publish within ~5 min of
// the failure. Capped at 4 attempts/post so un-fixable pages (video/no-text) stop
// retrying. No deletion here. Only ever touches AI-ingested drafts.
// At :02, :07, ... If it starts in the same minute as posts:synthesize, the writer waits for the lock.
Schedule::command('posts:fix-drafts --reprocess-hours=3')->cron('2-59/5 * * * *')->withoutOverlapping(240)->runInBackground();

// All clock-anchored jobs below run on New York time (config('app.display_timezone')),
// the site's official US editorial timezone — so "daily" means a US calendar day and
// lines up with the daily publish cap, which also counts the New York day. Timestamps
// stay stored in UTC; only the schedule's wall-clock is New York (and DST-stable).

// Daily cleanup (00:00 NY): delete drafts stuck longer than 24h — the un-fixable
// video / no-text pages that have exhausted their retries.
Schedule::command('posts:fix-drafts --reprocess-hours=0 --delete-hours=24')->dailyAt('00:00')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Why stories were held from publishing in the last 24 h, by rule, into the editorial log (23:55 NY):
// the list of what to fix next so stories flow.
Schedule::command('posts:hold-report --log')->dailyAt('23:55')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Web push: at most one notification per interval (default 2h), choosing the most
// important recent story. Runs often but self-gates on push_interval_hours.
Schedule::command('push:notify')->everyFifteenMinutes()->withoutOverlapping(10);

// Pull real Google ranking data once a day (no-op until Search Console is configured).
Schedule::command('seo:pull-rankings')->dailyAt('01:30')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Daily "top stories" digest to subscribers (08:00 US Eastern morning).
// Self-gates on digest_enabled + configured SMTP, so it's a no-op until set up.
Schedule::command('newsletter:digest')->dailyAt('08:00')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Fresh daily engagement content so there's a reason to return every day.
Schedule::command('polls:daily')->dailyAt('08:15')->timezone(config('app.display_timezone'))->withoutOverlapping();
Schedule::command('quiz:daily')->dailyAt('08:20')->timezone(config('app.display_timezone'))->withoutOverlapping();

// One opinion column a day at 09:00 New York (15:00 Macedonia) (it uses the Opinion section's reserved slot), on a top
// story that hasn't had a column in 21 days. The near-duplicate problem that once
// made this weekly is handled by topic de-duplication, rotating column angles,
// recent-column phrasing to avoid, and PublishGate::originality() before publish.
Schedule::command('opinions:generate --count=1')->dailyAt('09:00')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Weekly: learn hook/style patterns from top performers and update the AI guide.
Schedule::command('style:learn')->weeklyOn(1, '07:00')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Daily "morning headlines" push (08:00 US Eastern morning) — a daily nudge
// to return. Breaking news still goes out immediately via push:notify.
Schedule::command('push:briefing')->dailyAt('08:00')->timezone(config('app.display_timezone'))->withoutOverlapping();

// Event lifecycle: flag published previews of votes, elections and rulings once their results are due, for editorial review.
// No AI, no edits to the article; one flag per article.
Schedule::command('posts:flag-outdated-previews')->hourly()->withoutOverlapping();

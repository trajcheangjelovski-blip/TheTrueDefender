<?php

namespace App\Support;

use App\Models\Post;
use App\Models\Setting;
use App\Services\WebResearcher;
use Illuminate\Support\Str;

/**
 * Evidence-based source rules (7 Dec 2026). Before, every story needed two independent
 * outlets, so credible exclusives (a Fox News or New York Post exclusive, a DOJ release
 * reported by one outlet) were held until someone else copied them, and the AI re-ran
 * research on them every 30 minutes for nothing.
 *
 * Source tiers (of the story's ORIGINATING report):
 *   1 Official   — .gov / .mil, courts, police: government, DOJ, White House, Congress.
 *   2 Established — AP, Reuters and the established outlets (WebResearcher::TIER2).
 *   3 Other      — everything else: needs a second independent source.
 *   4 Copy/blocked — platforms, aggregators, scraper and syndication sites: never a source.
 *
 * Decisions (research_package.verification.decision):
 *   verified            two or more independent sources (copies count once)
 *   approved_official   one official source
 *   approved_exclusive  one established outlet's exclusive, attributed in the text
 *   approved_single     one established outlet's report, attributed in the text
 *   approved_manual     an editor approved it in the admin
 *   manual_review       one source and a sensitive claim (an unconfirmed accusation, anonymous
 *                       sources, a private person): an editor decides; the AI never retries it
 *   awaiting            needs another source: a few FREE checks (a web search, no AI), then skipped
 *
 * No score is a guarantee of accuracy: every story still passes the research desk and the
 * independent fact-check, which verifies each claim against the source text.
 */
class SourcePolicy
{
    /** Aggregators, scraper and syndication sites: copies of other outlets' reporting. */
    public const COPY_SITES = [
        'msn.com', 'yahoo.com', 'aol.com', 'news.google.com', 'flipboard.com', 'newsbreak.com', 'ground.news',
        'smartnews.com', 'inkl.com', 'headtopics.com', 'newsnow.co.uk', 'newsnow.com', 'pressreader.com', 'biztoc.com',
        'paprclips.com', 'totalnews.com', 'mezha.net', 'dnyuz.com', 'newsbreakapp.com', 'archive.ph', 'archive.org',
        'ghostarchive.org', 'muckrack.com', 'newsamericasnow.com', 'ycombinator.com',
    ];

    public const SENSITIVITY = ['none', 'unconfirmed_allegation', 'anonymous_sources', 'private_person'];

    public const LABELS = [
        'verified' => 'Verified', 'approved_official' => 'Approved — Official Source', 'approved_exclusive' => 'Approved — Exclusive Report',
        'approved_single' => 'Approved — Single Source', 'approved_manual' => 'Approved — by editor', 'manual_review' => 'Manual Review Required',
        'awaiting' => 'Awaiting Verification', 'skipped' => 'Rejected — still one source',
    ];

    public static function enabled(): bool
    {
        return (bool) (int) Setting::get('single_source_enabled', '1');
    }

    public static function host(?string $url): string
    {
        return Str::lower(preg_replace('/^www\./', '', (string) parse_url((string) $url, PHP_URL_HOST)));
    }

    public static function isCopySite(string $host): bool
    {
        foreach (self::COPY_SITES as $h) {
            if ($host === $h || Str::endsWith($host, '.' . $h)) {
                return true;
            }
        }

        return false;
    }

    /** 1 official, 2 established outlet, 3 other, 4 copy/blocked (see the class comment). */
    public static function tier(?string $url): int
    {
        $host = self::host($url);
        $researcher = app(WebResearcher::class);
        if ($host === '' || self::isCopySite($host) || $researcher->blockedHost($host)) {
            return 4;
        }
        $old = $researcher->tier($host);   // 0 wire/official, 1 established, 2 other
        if ($old === 0) {
            return in_array($host, ['apnews.com', 'reuters.com'], true) || Str::endsWith($host, ['.apnews.com', '.reuters.com']) ? 2 : 1;
        }

        return $old === 1 ? 2 : 3;
    }

    public static function tierLabel(int $tier): string
    {
        return [1 => 'Official', 2 => 'Established outlet', 3 => 'Other', 4 => 'Copy / blocked'][$tier] ?? 'Unknown';
    }

    /** Is the story's own report official or from an established outlet (Fox News, NYT, CBS, AP…)? */
    public static function trusted(Post $post): bool
    {
        return self::enabled() && self::tier($post->source_url) <= 2;
    }

    /** Is this an editor-approved story (any single-source approval may publish)? */
    public static function approved(Post $post): bool
    {
        return str_starts_with((string) ($post->research_package['verification']['decision'] ?? ''), 'approved_');
    }

    /** Sources a story needs before research: one when its own report is official or from an established outlet. */
    public static function requiredSources(Post $post, int $default): int
    {
        if (($post->research_package['verification']['decision'] ?? null) === 'approved_manual') {
            return 1;
        }

        return self::enabled() && self::tier($post->source_url) <= 2 ? min($default, 1) : $default;
    }

    /**
     * The decision for a researched story with $independent independent sources.
     *
     * @return array{decision:string, label:string, tier:int, outlet:string, independent:int, reason:string, at:string}
     */
    public static function decide(Post $post, array $package, int $independent, int $minSources, bool $manual = false): array
    {
        $tier = self::tier($post->source_url);
        $outlet = app(WebResearcher::class)->publisherName(self::host($post->source_url));
        $sensitivity = in_array($package['sensitivity'] ?? 'none', self::SENSITIVITY, true) ? ($package['sensitivity'] ?? 'none') : 'none';
        $exclusive = ! empty($package['exclusive']) || preg_match('/\bexclusive\b/i', (string) $post->title);

        [$decision, $reason] = match (true) {
            $independent >= $minSources => ['verified', "{$independent} independent sources report the story."],
            $manual => ['approved_manual', 'An editor approved this story from one source.'],
            ! self::enabled() || $tier >= 3 => ['awaiting', "Only {$independent} independent source; a " . Str::lower(self::tierLabel($tier)) . ' source needs another one.'],
            // An official source or established outlet stands on its own report, also for an accusation or
            // anonymous sources: it is published as THAT outlet's report ("alleged", "according to").
            // Only claims about a private person (not a public figure) wait for an editor.
            $sensitivity === 'private_person' => ['manual_review', "One source and a sensitive claim (" . str_replace('_', ' ', $sensitivity) . '): an editor must approve it.'],
            $tier === 1 => ['approved_official', "Official source ({$outlet}): the article reports what the record establishes."],
            $exclusive => ['approved_exclusive', "Exclusive report by {$outlet}: every claim is attributed to it."],
            default => ['approved_single', "One established outlet ({$outlet}): every claim is attributed to it."],
        };

        return ['decision' => $decision, 'label' => self::LABELS[$decision], 'tier' => $tier, 'outlet' => $outlet, 'sensitivity' => $sensitivity,
            'independent' => $independent, 'reason' => $reason, 'at' => now()->toIso8601String()];
    }

    /** Writer rules for a single-source story ('' when the story has two or more sources). */
    public static function writerNote(?array $verification): string
    {
        $v = (array) $verification;
        if (! str_starts_with((string) ($v['decision'] ?? ''), 'approved_')) {
            return '';
        }
        $outlet = (string) ($v['outlet'] ?? 'the outlet');

        return "\n\nSINGLE-SOURCE REPORT: this story rests on ONE source, {$outlet}"
            . (($v['decision'] ?? '') === 'approved_exclusive' ? " (an exclusive report)" : '') . '. Attribute every claim that comes from it '
            . (($v['decision'] ?? '') === 'approved_official'
                ? "to that official record (\"according to the Justice Department\", \"the court filing says\"). "
                : "to {$outlet} (\"according to an exclusive report by {$outlet}\", \"{$outlet} reported\", \"according to documents reviewed by {$outlet}\"). ")
            . 'Never say or imply that other outlets confirmed it. Present allegations as allegations, never as established fact'
            . (($v['sensitivity'] ?? 'none') === 'unconfirmed_allegation' ? ' ("alleged", "accused of", "' . $outlet . ' reported"), and say whether the accused responded' : '')
            . (($v['sensitivity'] ?? 'none') === 'anonymous_sources' ? ' and say the claims come from unnamed sources ("sources told ' . $outlet . '")' : '')
            . '. Make ONE fuller article than that report alone: the other packets (smaller and local outlets, official pages) may add '
            . 'details, quotes, reactions and dated background, each attributed to the outlet or record that reported it. '
            . 'If the material is thin, write a shorter accurate article rather than padding it, with a headline that claims no more than the reports do. '
            . 'Name the outlet every time ("' . $outlet . ' reported"): never write "the report says" or "according to the report". '
            . 'Write in your own words, never closely following any source\'s wording or structure.';
    }

    /** Fact-check rule for a single-source story ('' otherwise). */
    public static function checkerNote(?array $research): string
    {
        $v = (array) ($research['verification'] ?? []);
        if (! str_starts_with((string) ($v['decision'] ?? ''), 'approved_')) {
            return '';
        }

        return "SINGLE-SOURCE REPORT: the story rests on one source ({$v['outlet']}); that is allowed, and details attributed to other "
            . "packets are allowed when those packets state them. Flag as CRITICAL a claim from it "
            . "stated as independently established fact without attribution, an allegation presented as fact, and any text saying or "
            . "implying that other outlets confirmed the story.\n";
    }

    /**
     * A story names the outlet it rests on: "according to the report" -> "according to Fox News".
     * The publish gate rejects those vague phrases, and the reader should see who reported it
     * (7 Dec: #89 was written well but blocked for one "According to the report").
     */
    public static function nameOutlet(string $body, ?array $verification): string
    {
        $v = (array) $verification;
        $outlet = trim((string) ($v['outlet'] ?? ''));
        if ($outlet === '') {   // the outlet whose report started the story, also when others confirm it
            return $body;
        }
        $map = [
            'according to the new report' => "according to {$outlet}", 'according to the report' => "according to {$outlet}",
            'the new report says' => "{$outlet} reported", 'the new report adds' => "{$outlet} added",
            'the report also says' => "{$outlet} also reported", 'the report says' => "{$outlet} reported",
            'the report adds' => "{$outlet} added", 'the article says' => "{$outlet} reported",
        ];
        foreach ($map as $from => $to) {
            $body = preg_replace_callback('/\b' . preg_quote($from, '/') . '\b/i',
                fn ($m) => ctype_upper($m[0][0]) ? Str::ucfirst($to) : $to, $body);
        }

        return $body;
    }

    // ── Free re-checks of held stories (no AI) ─────────────────────────────────

    /** Minutes after the last attempt for each free re-check (setting reverify_minutes, default 10,30,60). */
    public static function recheckMinutes(): array
    {
        $raw = (string) Setting::get('reverify_minutes', '10,30,60');
        $mins = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', $raw) ?: []), fn ($m) => $m > 0));

        return array_slice($mins ?: [10, 30, 60], 0, 8);
    }

    /** Hosts the story already has (its own report, recorded sources, researched pages). */
    public static function knownHosts(Post $post): array
    {
        $urls = array_merge([$post->source_url], array_map(fn ($s) => is_array($s) ? ($s['url'] ?? null) : null, (array) $post->sources),
            (array) ($post->research_package['packet_urls'] ?? []));

        return array_values(array_unique(array_filter(array_map(fn ($u) => self::host($u), array_filter($urls)))));
    }

    /**
     * Free re-check state of a held story (kept in the cache, because research replaces the
     * research package): checks done, last check, and when a new source was found.
     *
     * @return array{checks?:int, last_at?:string, found_at?:string, found?:array<int,string>}
     */
    public static function recheckState(Post $post): array
    {
        return (array) \Illuminate\Support\Facades\Cache::get("reverify:{$post->id}", []);
    }

    public static function saveRecheckState(Post $post, array $state): void
    {
        \Illuminate\Support\Facades\Cache::put("reverify:{$post->id}", $state, now()->addDays(2));
    }

    /** Did a free re-check find a new source since the story was last researched? */
    public static function newSourceFound(Post $post): bool
    {
        $found = self::recheckState($post)['found_at'] ?? null;

        return $found && (! $post->web_researched_at || \Illuminate\Support\Carbon::parse($found)->gt($post->web_researched_at));
    }

    /** When the next free re-check is due (null when all checks are done). */
    public static function nextCheckAt(Post $post): ?\Illuminate\Support\Carbon
    {
        $state = self::recheckState($post);
        $delays = self::recheckMinutes();
        $n = (int) ($state['checks'] ?? 0);
        if ($n >= count($delays)) {
            return null;
        }
        $last = filled($state['last_at'] ?? null) ? \Illuminate\Support\Carbon::parse($state['last_at']) : ($post->web_researched_at ?? now());

        return $last->copy()->addMinutes($delays[$n]);
    }

    /** Do two headlines describe the same story? (shared distinctive words) */
    public static function sameStory(string $a, string $b): bool
    {
        $words = function (string $s): array {
            $stop = ['after', 'about', 'their', 'there', 'would', 'could', 'should', 'which', 'while', 'with', 'from', 'that', 'this', 'into',
                'over', 'says', 'said', 'news', 'report', 'reports', 'amid', 'than', 'what', 'when', 'have', 'will', 'were', 'been', 'more'];

            return array_values(array_unique(array_diff(array_filter(preg_split('/[^\p{L}\p{N}]+/u', Str::lower($s)) ?: [], fn ($w) => mb_strlen($w) >= 4), $stop)));
        };
        $x = $words($a);
        $y = $words($b);
        if (count($x) < 2 || count($y) < 2) {
            return false;
        }

        return count(array_intersect($x, $y)) / min(count($x), count($y)) >= 0.4;
    }

    /**
     * A new independent outlet covering the story: one LIVE web search on the headline (never
     * cached, no AI). Copies, platforms and the outlets the story already has don't count.
     *
     * @return array<int,array{url:string,title:string,host:string}>
     */
    public static function newCoverage(Post $post): array
    {
        $known = self::knownHosts($post);
        $titles = array_filter([(string) $post->title, (string) ($post->research_package['event']['title'] ?? '')]);
        $found = [];
        foreach (app(WebResearcher::class)->liveSearch((string) $post->title, 15) as $r) {
            $host = self::host($r['url'] ?? '');
            if ($host === '' || in_array($host, $known, true) || self::tier($r['url']) === 4 || isset($found[$host])) {
                continue;
            }
            foreach ($titles as $t) {
                if (self::sameStory($t, (string) ($r['title'] ?? ''))) {
                    $found[$host] = ['url' => $r['url'], 'title' => (string) $r['title'], 'host' => $host];
                    break;
                }
            }
        }

        return array_values($found);
    }
}

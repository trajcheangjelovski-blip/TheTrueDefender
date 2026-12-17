<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Rewriter
{
    /**
     * Rules against added specifics, sent with every writing, fixing and expanding call.
     * The fact-check blocks a draft for any name, title, date or year that no source
     * states (e.g. a first name or "House Speaker" added to a surname, "Thursday" for a
     * source's "Wednesday", "June 2026" for "in June"), so the writer must not add them.
     */
    public const STRICT_SPECIFICS = <<<'TXT'
    STRICT FACT RULES (these override the length target and every style rule):
    - Names and roles: write each person's name and role exactly as a source gives them. Never add a first
      name, middle initial, job title, rank, party or affiliation that no source states for that person, even
      if you believe you know it. If a source gives only a surname, use only that surname (with the role the
      source gives, if any).
    - Dates and times: write a weekday, date, month or year only when a source (or the research package)
      states it for that event. Never work out a weekday from a date or a date from a weekday, and never add
      a year to "in June" or "Nov. 25". If a source says "Wednesday", write "Wednesday", not a date.
    - A weekday belongs to ONE event: the one the source attaches it to. "The cadet told The Post on Sunday"
      dates the interview, not the report. Give a report's publication only as its date line shows it
      ("published Dec. 7"), never as a weekday you work out.
    - Old events newly reported: when the underlying incident happened months or years before the report, say
      in the first two paragraphs when it happened and what is new now (the latest development, who reported it
      and when). Never present an old incident as new.
    - Laws: when you say what a law requires or punishes, keep every condition the source gives (knowingly,
      intentionally, willfully, if convicted, above a threshold), in the headline, excerpt and meta text too.
      Never write in our own voice that a person or institution broke, violated, contradicted, defied or acted
      "despite" a law; say it only when a court, regulator, prosecutor or official finding said so, attributed.
      An allegation, a charge, an internal finding and a conviction are different things: name which one it is.
    - Non-responses: write that someone did not respond, declined to comment or did not explain something only
      as the source says it, about the same questions. Never add a question they "did not clarify".
    - Context that adds value: when the story turns on a law, rule or policy, explain in a short passage what it
      requires, with its conditions, and what was actually found, using only what the sources and the research
      package state. That context is what a reader cannot get from the headline alone.
    - People: introduce every person on first reference with full name and current title or role exactly as the
      sources give them ("Steve Fulop, CEO of the Partnership for New York City"), then the surname alone. Never
      introduce anyone by surname only. If you remove the sentence that introduced someone, introduce them again
      where they next appear.
    - Money and other figures: before using several amounts, work out how they relate: existing spending, new
      revenue, one-time or initial money, a projected total; per year or in all; from which year. Say that in plain
      words ("$4.5 billion already spent each year, plus more than $3 billion a year from the new taxes and an
      initial $1 billion from Wall Street revenue: at least $8.5 billion starting in 2028"). Lead with the figure
      the official source gives (the governor's office, the agency, the court). When an outlet's total differs
      because it leaves out a component, say what it leaves out. Never write that sources give "different" totals
      without explaining why; never add up figures with different purposes or periods.
    - Political language: a loaded characterization ("liberal wish list", "radical left", "job-killing", "witch
      hunt", "soaking the rich") appears only inside quotation marks as a named speaker's exact words. Never adopt
      an outlet's loaded paraphrase; describe the position neutrally ("warned that she would raise taxes").
    - Headline: name the place (state, city or country) and the key person or institution, and say what happened.
      A proposal, plan or demand reads as one ("proposes", "plans", "seeks", "would"), never as approved or in effect.
    - Excerpt and opening: the excerpt states the main development in one or two sentences. The first paragraph
      must add verified detail the excerpt does not have (who exactly, how much, how, when) rather than restate it.
      Every paragraph must add something new: no paragraph may repeat another.
    - Editorial value: where the sources support it, give what happens next (approval steps, votes, dates),
      background with its date, how the change compares with today, and documented views from different sides,
      each attributed. Never add anything the sources do not state to reach a length.
    - Numbers and places: no figure, count, age, amount, distance or place that is not in a source. Do not
      round, total or convert figures.
    - Quotes: use quotation marks only for words that appear word for word in a source, from the speaker
      that source names, with the same punctuation. Never join separate remarks into one quote; otherwise
      paraphrase with attribution.
    - Your own background knowledge is not a source. If you are not sure a detail is in the sources, leave
      it out. A shorter accurate article is better than a longer one with a single unsupported detail.
    TXT;

    /**
     * Rewrite a source news item into an original summary in the site's voice.
     * Returns ['title' => ..., 'excerpt' => ..., 'body' => '<p>...</p>'].
     *
     * Uses OpenAI when a key is configured; otherwise falls back to a safe
     * non-AI stub so the pipeline is fully testable before the live rewrite.
     *
     * @param array{title:string,summary:string,link:string} $item
     */
    public function rewrite(array $item, string $categoryName, string $sourceName, array $categories = []): array
    {
        $key = \App\Support\AiEndpoint::key();

        if (blank($key)) {
            return $this->stub($item);
        }

        try {
            return $this->viaOpenAI($item, $categoryName, $sourceName, $key, $categories);
        } catch (\Throwable $e) {
            Log::warning('AI rewrite failed, using stub: ' . $e->getMessage());
            return $this->stub($item);
        }
    }

    /**
     * Classify an existing article into the best-fit category slug (no rewrite).
     *
     * @param array<int,array{slug:string,name:string}> $categories
     */
    public function classifyCategory(string $title, string $body, array $categories): ?string
    {
        $key = \App\Support\AiEndpoint::key();
        $slugs = array_column($categories, 'slug');
        if (blank($key) || empty($slugs)) {
            return null;
        }

        $hints = [
            'politics' => 'US politics/government, elections, Congress, White House, policy, political figures',
            'us-news' => 'US domestic non-political — crime, weather/disasters, business, health, society',
            'world' => 'International news mainly outside the US',
            'story-of-hope' => 'ONLY genuinely uplifting human-interest stories with a positive outcome (rescues, kindness, recoveries, achievements, community wins). NEVER deaths, obituaries, tragedies, accidents, crime, disasters, celebrity gossip or controversy — those go to us-news or world',
        ];
        $lines = collect($categories)->map(fn ($c) => "- {$c['slug']}: " . ($hints[$c['slug']] ?? $c['name']))->implode("\n");

        try {
            \App\Support\AiEndpoint::timeLimit(60);
            $response = Http::withToken(trim($key))->timeout(30)
                ->retry(2, 1000, \App\Support\OpenAiRetry::when(), throw: false)
                ->acceptJson()
                ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                    'model' => Setting::get('openai_model', config('services.openai.model')),
                    'messages' => [
                        ['role' => 'system', 'content' => "Classify the article into EXACTLY ONE category slug:\n{$lines}\nWhen both political and US-domestic, prefer politics."],
                        ['role' => 'user', 'content' => 'TITLE: ' . $title . "\n\n" . Str::limit(strip_tags($body), 1500, '')],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => 'category',
                            'strict' => true,
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['category' => ['type' => 'string', 'enum' => array_values($slugs)]],
                                'required' => ['category'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ])->throw();

            return json_decode(data_get($response->json(), 'choices.0.message.content', ''), true)['category'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('Category classify failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Cheap editorial PRE-SCREEN: score a story 0-100 for how strongly it deserves
     * to run on this outlet's feed, from just the headline + summary — BEFORE the
     * expensive full-article fetch, rewrite, and AI image. Weak/off-brand items are
     * then skipped for almost no cost. FAILS OPEN (returns 100) on any error, so an
     * API blip can never silently starve the whole feed.
     *
     * @return array{score:int, reason:string}
     */
    public function score(string $title, string $summary, ?string $section = null): array
    {
        $key = \App\Support\AiEndpoint::key();
        if (blank($key)) {
            return ['score' => 100, 'urgent' => false, 'reason' => 'scoring disabled (no key)', 'failed' => true];
        }

        $site = config('app.name', 'TheTrueDefender');
        $guide = Setting::get('editorial_score_guide'); // optional admin override/extra rubric

        // A known section is scored on its own scale; otherwise the politics-first rubric.
        $system = isset(self::SECTION_RUBRICS[(string) $section])
            ? $this->sectionScorePrompt($site, (string) $section)
            : <<<SYS
        You are the managing editor of "{$site}", a US news outlet whose readers follow
        American politics, Donald Trump, elections, Congress, immigration, US national news,
        and uplifting American human-interest stories.

        Rate how strongly THIS story deserves to run, 0-100, using this TOPIC PRIORITY
        (this outlet is political first):
        - 85-100: MAJOR US POLITICS — Trump, elections, Congress, the White House, DOJ/
          courts, immigration, major federal policy or legal rulings. This is the TOP
          priority; strong political stories belong here.
        - 78-95: MAJOR DISASTERS & breaking public-safety news — natural disasters,
          mass-casualty events, major attacks or accidents (especially with a US angle).
          Second priority, and usually time-critical.
        - 65-80: genuinely UPLIFTING, verifiable American human-interest stories (our
          "Story of Hope" section) — real, specific people or communities with a positive
          outcome: rescues, generosity, recoveries, comebacks, community wins. Uplifting
          stories with no US angle: 50-64. Never score a death, tragedy or crime as uplifting.
        - 70-85: MAJOR WORLD news Americans need to know (our "World" section) — wars and
          military escalation, international crises, major foreign elections or leadership
          changes, big global disasters, especially with a US angle. Routine foreign news
          with no US angle stays in 0-39.
        - 60-77: other solid, relevant US national news your readers would click.
        - 40-59: marginal — routine/procedural updates, minor or soft news.
        - 0-39: OFF-BRAND or low value — foreign local news with no US angle, celebrity
          gossip, sports minutiae, thin/no-substance blurbs, or trivia.
        Also set "urgent": true ONLY for a genuinely breaking, time-sensitive MAJOR story
        (top-priority US politics or a major disaster) that must publish IMMEDIATELY.
        Everything that can reasonably wait to be compared against later stories is urgent=false.
        Be discerning and honest; most routine wire items land 45-65, and urgent is rare. Do not inflate.
        Give a one-sentence reason (max 20 words).
        SYS;
        if (filled($guide)) {
            $system .= "\n\nExtra editorial guidance:\n" . $guide;
        }

        try {
            \App\Support\AiEndpoint::timeLimit(30);
            $response = Http::withToken(trim($key))->timeout(25)
                ->retry(1, 800, \App\Support\OpenAiRetry::when(), throw: false)
                ->acceptJson()
                ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                    'model' => Setting::get('openai_model', config('services.openai.model')),
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        // Up to ~700 words: enough for the final score to judge the written article.
                        ['role' => 'user', 'content' => "HEADLINE: {$title}\n\nTEXT: " . Str::limit(strip_tags($summary), 4000, '')],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => 'editorial_score',
                            'strict' => true,
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'score' => ['type' => 'integer'],
                                    'urgent' => ['type' => 'boolean'],
                                    'reason' => ['type' => 'string'],
                                ],
                                'required' => ['score', 'urgent', 'reason'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ])->throw();

            $data = json_decode(data_get($response->json(), 'choices.0.message.content', ''), true);
            $score = (int) max(0, min(100, (int) ($data['score'] ?? 100)));

            return ['score' => $score, 'urgent' => (bool) ($data['urgent'] ?? false), 'reason' => Str::limit((string) ($data['reason'] ?? ''), 200, '')];
        } catch (\Throwable $e) {
            Log::warning('Editorial score failed (failing open): ' . $e->getMessage());

            // Fails OPEN for the early screen (a blip must not drop news); callers
            // that need a real verdict check 'failed' (the final score keeps the screen).
            return ['score' => 100, 'urgent' => false, 'reason' => 'scoring error — passed through', 'failed' => true];
        }
    }

    /**
     * Each section is scored on ITS OWN scale, so a strong World or Story of Hope
     * story scores high instead of losing to US politics; each section has its own
     * score bar (DailyCap::scoreBar), waiting time and rank bonus (SectionPace).
     */
    // 90-100 means VIRAL in every section: the story skips its section's waiting time and goes
    // before all others (SectionPace / SectionTurn), so each rubric defines it strictly. Before
    // 7 Dec the AI gave 90+ to 26% of politics and 35% of World stories (e.g. a feature on
    // drone warfare in Africa scored 92). The bands keep each section's score bar
    // (DailyCap::DEFAULT_BARS: politics/US 65, World 50, Story of Hope 45) at the same meaning.
    private const SECTION_RUBRICS = [
        'politics' => [
            'Politics',
            "- 90-100 VIRAL (rare): a story every national outlet leads with today — a presidential decision of national consequence, a Supreme Court ruling in a major case, an election result, a top leader resigning, retiring, indicted or impeached, a government shutdown starting or ending, a major law passing.\n"
            . "- 80-89: major political news — significant White House, Congress, court, DOJ or immigration actions with national impact; key nominations.\n"
            . "- 65-79: solid political news a politically engaged reader would want today.\n"
            . "- 40-64: routine or procedural updates, minor races, small statements, warnings and reactions.\n"
            . '- 0-39: partisan gossip, trivia, recycled commentary, or no real news.',
        ],
        'us-news' => [
            'US News',
            "- 90-100 VIRAL (rare): a national event every outlet leads with — a mass-casualty attack or shooting, a major disaster hitting a US city or region, a US military incident with deaths, a nationwide emergency or outage.\n"
            . "- 80-89: major national news — big storms and disasters, military news, crimes and trials of national interest, major economy or health developments.\n"
            . "- 65-79: notable national news readers would click.\n"
            . "- 40-64: local or routine items with limited reach.\n"
            . '- 0-39: celebrity gossip, trivia, thin blurbs, sports minutiae.',
        ],
        'world' => [
            'World',
            "- 90-100 VIRAL (rare): world-changing news every outlet leads with — a war starting or a major escalation, US forces in direct combat or strikes, the leader of a major country falling, killed or replaced, a catastrophe with hundreds dead.\n"
            . "- 75-89: major international news — military escalation, coups, leadership crises, major elections, big disasters, global crises — WHETHER OR NOT there is a US angle.\n"
            . "- 50-74: significant international news — unrest, diplomacy, important trials, regional crises, features on ongoing wars. A clear US angle adds points.\n"
            . "- 30-49: routine foreign news with limited wider significance.\n"
            . '- 0-29: foreign local news, celebrity, trivia, or opinion pieces with no news.',
        ],
        'story-of-hope' => [
            'Story of Hope',
            "- 90-100 VIRAL (rare): an extraordinary uplifting story spreading nationwide — a heroic rescue, survival against the odds, a huge act of generosity — about real, named people.\n"
            . "- 70-89: a genuine, verifiable uplifting story about real, named people or communities with a concrete positive outcome — rescues, generosity, recoveries, comebacks, community wins. American stories first.\n"
            . "- 45-69: a good uplifting story with less detail, or from outside the US.\n"
            . "- 25-44: soft feel-good filler, viral clips with little substance.\n"
            . '- 0-24: lists, promotions, trivia — and ANY story about death, tragedy, crime or disaster, which is never a Story of Hope.',
        ],
    ];

    private function sectionScorePrompt(string $site, string $section): string
    {
        [$name, $rubric] = self::SECTION_RUBRICS[$section];

        return "You are the managing editor of \"{$site}\", an independent American news outlet, choosing stories for "
            . "its {$name} section.\n\n"
            . "Rate 0-100 how strongly THIS story deserves to run in the {$name} section now, judged against the "
            . "stories that section normally runs — do NOT mark a story down for not being US politics or not belonging "
            . "to another section.\n{$rubric}\n\n"
            . "90 and above means VIRAL: the story jumps the queue ahead of everything else, so give it only to the rare story "
            . "that would lead every major news site today — roughly 1 story in 15. If you are unsure between 89 and 90, choose 89.\n"
            . "Also set \"urgent\": true ONLY when the story is viral (90+) AND breaking right now, so it must publish IMMEDIATELY. "
            . "Urgent is rare.\n"
            . 'Be discerning and honest; do not inflate. Give a one-sentence reason (max 20 words).';
    }

    /**
     * Multi-source synthesis: fold a NEW outlet's report on the SAME story into
     * the existing article, adding only genuinely new facts/quotes (grounded,
     * never invented) and keeping all existing content and structure. Returns the
     * enriched HTML body, or null on failure / when the new source adds nothing.
     */
    public function mergeSource(string $existingTitle, string $existingBody, string $newSourceText, string $newSourceName): ?string
    {
        $key = \App\Support\AiEndpoint::key();
        if (blank($key) || blank(trim(strip_tags($newSourceText)))) {
            return null;
        }

        try {
            \App\Support\AiEndpoint::timeLimit(120);
            $system = <<<SYS
            You are a news editor. You have an EXISTING article and a NEW report from
            another outlet about the SAME story. Produce an updated version of the
            existing article that FOLDS IN any genuinely new facts, figures, named
            quotes, or details from the new report that are not already present.
            Rules:
            - Keep accurate existing facts, paragraphs, useful headings and inline attribution.
              Remove a standalone source list if present, as required by the editorial policy.
            - Add ONLY details grounded in the new report. NEVER invent anything.
            - Do NOT duplicate information already in the article; integrate new details
              smoothly into the relevant section, or add a short new paragraph.
            - Preserve the article's focus, structure and 8th-grade readability. Never repeat a sentence
              or phrase already in the article.
            - If the new report genuinely adds nothing, return the article UNCHANGED.
            - NEVER output placeholder/template tokens (e.g. [[LINK]], [LINK], {{source}}, [citation needed]),
              and never claim WE contacted anyone or that a source "did not respond to a request for comment".
            - Integrate new facts DIRECTLY into the prose. NEVER refer to "the new report", "the report says",
              "according to the report", or "the article says" in the OUTPUT — name the outlet, official
              or document that established a claim wherever attribution is needed.
            - A development that happened AFTER the article was first written must go in a paragraph at the
              end beginning "Update (Month Day, Year):" — never silently rewrite what the article reported.
            - Return the FULL updated body as valid HTML using <p>, optional <h2> and existing inline <a> tags.
            SYS;
            $system = \App\Support\EditorialPolicy::forPrompt() . "\n\n" . self::STRICT_SPECIFICS . "\n\n=== THIS TASK ===\n" . $system;
            $user = "EXISTING ARTICLE TITLE: {$existingTitle}\n\nEXISTING ARTICLE BODY:\n{$existingBody}\n\n"
                . "NEW REPORT (from {$newSourceName}):\n" . Str::limit(strip_tags($newSourceText), 6000, '');

            $response = Http::withToken(trim($key))->timeout(90)
                ->retry(2, 1000, \App\Support\OpenAiRetry::when(), throw: false)
                ->acceptJson()
                ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                    'model' => Setting::get('openai_model', config('services.openai.model')),
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => 'merged_article',
                            'strict' => true,
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['body' => ['type' => 'string']],
                                'required' => ['body'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                ])->throw();

            $data = json_decode(data_get($response->json(), 'choices.0.message.content', ''), true);
            $body = trim($data['body'] ?? '');

            return $body !== '' ? \App\Support\ArticleSanitizer::clean($body) : null;
        } catch (\Throwable $e) {
            Log::warning('Source merge failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * THE NEWS WRITER (pipeline stages 4 and 7), under the editorial policy.
     *
     * One method, three jobs:
     *  - mode "new":      write a news article from verified research;
     *  - mode "revision": rewrite a PUBLISHED article as of its original date,
     *                     correcting only errors the sources confirm;
     *  - mode "fix":      revise a draft to resolve specific fact-check findings.
     *
     * $brief: title, category, sources[{name,url,text,title?,published_at?}],
     *         as_of (Y-m-d|null), existing (plain text, revisions), known_issues
     *         (string, revisions), draft (html, fix), feedback (string, fix).
     *
     * @return array{story_type:string,headline:string,excerpt:string,body:string,takeaways:array<int,string>,meta_title:string,meta_description:string,corrections:array<int,string>,change_summary:string}|null
     */
    /** Why the last writeArticle() call returned null (for the editorial log). */
    public static ?string $lastReject = null;

    public function writeArticle(\App\Services\AiClient $ai, string $mode, array $brief): ?array
    {
        self::$lastReject = null;
        // 8 Dec 2026: 15 of 83 runs ended "the writer produced nothing usable" — on trusted-outlet stories the
        // writer answered "needs_reporting" (told to when it could not reach the word floor), which the caller
        // may not accept, so the answer was thrown away. Where the caller cannot accept a refusal, the writer
        // is not offered one: it writes what the verified material supports, and the gate/expand pass judge length.
        $canRefuse = ! empty($brief['allow_needs_reporting']) || $mode === 'revision';
        $sources = array_values(array_filter((array) ($brief['sources'] ?? []), fn ($s) => filled(trim(strip_tags((string) ($s['text'] ?? ''))))));
        if (! $sources && $mode !== 'fix') {
            return null;
        }

        // Evidence packets: relevant passages + publisher/URL/dates/kind, shrunk once so the
        // fact-checker sees exactly what the writer saw (App\Services\SourcePacket).
        $research = $sources ? \App\Services\SourcePacket::render(
            \App\Services\SourcePacket::prepare(array_slice($sources, 0, 8), (string) ($brief['title'] ?? ''))
        ) : '';

        $task = match ($mode) {
            'revision' => 'TASK: Rewrite the PUBLISHED article below so it meets the editorial policy, written as of the '
                . 'moment it was originally published (' . ($brief['as_of'] ?? 'unknown') . '). Use the sources to verify every '
                . 'fact. The events may predate that moment — keep their dates. The BODY must contain only what was known '
                . 'at that moment: anything that happened or was announced AFTER it (including facts found only in sources '
                . 'marked as published or updated after our article) must NOT appear in the body at all. If readers genuinely '
                . 'need such a later development, put it ONLY in "update_note" (one or two plain sentences, no date — the '
                . 'dated "Update" label is added for you); otherwise leave update_note empty. '
                . (! empty($brief['opinion'])
                    ? 'This is a labeled OPINION column: keep it opinion, state each factual premise with its packet link, and if a premise is false, unsupported or overtaken by events (policy section 11) return status "needs_reporting". '
                    : 'Remove any "Our Take", "Analysis" or other opinion section — this is a news article. ')
                . 'Keep the '
                . 'subject, category and every accurate, useful fact. Where sources conflict, attribute each version.'
                . "\n\nCORRECTIONS: a correction is a fact the published version got WRONG where the sources agree on the "
                . 'right one. Report each in "corrections" with the number of the finding below that it fixes and one plain '
                . 'sentence for readers ("An earlier version of this article said X; Y."). Removing an unsupported detail, '
                . 'tightening wording, adding attribution or removing opinion are EDITS, not corrections — describe those in '
                . "change_summary only.\n\nFINDINGS ON THE PUBLISHED VERSION (verify each against the sources before "
                . "changing anything):\n" . (($brief['known_issues'] ?? '') ?: '(none found)')
                . "\n\nPUBLISHED ARTICLE:\n" . Str::limit((string) ($brief['existing'] ?? ''), 7000, ''),
            'fix' => 'TASK: Revise the DRAFT below to resolve every fact-check finding listed. Change nothing else unless '
                . 'a fix requires it. Where the sources cannot settle a point, remove the claim or attribute it clearly. '
                . 'When a finding says a name, title, date, year or quote is not in the sources, delete or correct that '
                . 'detail; never replace it with another detail the sources do not state. '
                . "Keep the same structure and story type.\n\nFACT-CHECK FINDINGS:\n" . ($brief['feedback'] ?? '')
                . (filled($brief['excerpt'] ?? null) ? "\n\nCURRENT EXCERPT (return a new one if a finding is about it; it must not repeat "
                    . "the opening paragraph's sentences or the headline):\n" . $brief['excerpt'] : '')
                . "\n\nDRAFT:\n" . (string) ($brief['draft'] ?? ''),
            default => 'TASK: Write a news article about the story below from the research provided. Choose the story '
                . 'type and structure that fit THIS story (policy section 6). Corroborate key facts across sources where '
                . 'possible, attribute what only one source reports, and report genuine conflicts.',
        };

        $withTakeaways = \App\Support\ArticleSections::takeawaysEnabled();
        $v2 = \App\Support\WriterV2::enabled();

        $system = \App\Support\EditorialPolicy::forPrompt()
            . "\n\n" . self::STRICT_SPECIFICS
            . ($mode === 'fix' ? '' : "\n\n=== WORKED EXAMPLES (v" . \App\Support\EditorialPolicy::examplesVersion() . ") ===\n" . \App\Support\EditorialPolicy::examples())
            . "\n\n=== OUTPUT ===\n"
            . ($canRefuse
                ? "- status: \"ready\", or \"needs_reporting\" when the evidence cannot support a credible article (policy section 11). With needs_reporting, body is \"\" and reporting_gaps lists the specific gaps.\n"
                : "- status: \"ready\". This story is confirmed by the outlets in the research: write the article from what they report, at whatever length the verified material supports. Never return an empty body.\n")
            . "- reporting_gaps: facts or conflicts an editor must resolve (also for a ready draft); otherwise [].\n"
            . ($v2 ? \App\Support\WriterV2::OUTPUT_RULES . "\nBODY:\n" : '')
            . "- body: valid HTML using <p>, one or two specific <h2> headings at natural topic changes in longer stories (none for brief updates), and discreet inline <a> links using exact research URLs only. Preserve useful existing attribution and links. Never add a source-list section.\n"
            . ($v2 ? '- headline (see above): ' . \App\Services\HeadlineGuard::TERM_RULE . "\n" : "- headline: accurate and specific, roughly 50–75 characters, no clickbait. " . \App\Services\HeadlineGuard::TERM_RULE . "\n"
            . "- excerpt: one or two sentences (under 300 characters) stating the most important fact.\n")
            . ($withTakeaways
                ? "- takeaways: for an article of roughly 550+ words with several distinct developments, two to four short, specific bullets; for a short or single-event story, none. Never pad to a number.\n"
                : '')
            . "- update_note: revision mode only — later developments (see task); otherwise \"\".\n"
            . "- Use plain words and active verbs. Aim for 12–16 words per sentence and Flesch Reading Ease above 55. Break up lists and long clauses. Prefer common verbs to abstract nouns. Keep each paragraph to one idea and preserve precise legal terms. The excerpt and lead should give different verified details. Use the central subject naturally in both the lead and search title.\n"
            . "- meta_title: 30–60 characters. meta_description: one complete sentence, 120–160 characters, ending with punctuation.\n"
            . "- story_type: the structure you used.\n"
            . "- corrections: confirmed factual corrections, each with the finding number it fixes (revision mode only; otherwise empty).\n"
            . "- change_summary: one or two sentences on what you changed and why (revision/fix modes; otherwise \"\").\n"
            . $this->recentPhrasingToAvoid();

        $user = \App\Support\DateContext::block() . "\n\n" . $task . "\n\nWORKING HEADLINE: " . ($brief['title'] ?? '') . "\nSECTION: " . ($brief['category'] ?? 'news')
            . "\n\n" . \App\Support\NewsCalendar::block();
        // The research desk's VERIFIED package (gpt-5.4): the writer works from it rather than
        // researching on its own — facts, dates, quotes and the angle come from here, and the
        // packets below are the evidence behind them (for exact wording and links).
        if (! empty($brief['research']['event'])) {
            $user .= "\n\n=== VERIFIED RESEARCH PACKAGE (from the research desk) ===\n"
                . \App\Services\ResearchAnalyst::writerBlock($brief['research'])
                . "\n\nRULES FOR THIS PACKAGE: state as fact only what CONFIRMED FACTS, QUOTES and CHRONOLOGY contain; "
                . 'lead with the latest development and keep its date; give every BACKGROUND item its date and never '
                . 'present it as new; never use details from any other incident; leave UNVERIFIED items out or attribute '
                . 'them exactly. Do not add facts the package and packets do not contain. The package writes dates as '
                . 'YYYY-MM-DD for precision; in the article write them in AP style ("Oct. 13"), never "2026-10-13". Write a weekday only where the '
                . 'package or a source names that weekday for the event; never work one out from a date.';
        }
        // One source (SourcePolicy): attribute everything to it, never imply other outlets confirmed it.
        $user .= \App\Support\SourcePolicy::writerNote($brief['single_source'] ?? null);
        // A rewrite after the fact-check held an earlier version: avoid each of its findings.
        if (filled($brief['previous_findings'] ?? null)) {
            $user .= "\n\nAN EARLIER VERSION OF THIS ARTICLE FAILED THE INDEPENDENT FACT-CHECK. Do not repeat any of these "
                . "mistakes; apply each fix:\n" . $brief['previous_findings'];
        }
        // Research-backed length: the publication floor, met with VERIFIED material
        // (confirmed facts, quotes, chronology, dated background from the research),
        // never padding. If the evidence can't support it, say so instead.
        if (($min = (int) ($brief['min_words'] ?? 0)) > 0) {
            $user .= "\n\nLENGTH: the article must be at least {$min} words. Reach it by developing the verified material "
                . 'in the research — the confirmed facts, quotes, the timeline and dated background, and what each source adds — '
                . 'never by repeating points, padding, speculating or adding anything the research does not state.'
                . ($mode !== 'new' ? '' : ($canRefuse
                    ? ' If the verified material genuinely cannot support that length, return status "needs_reporting" and list what is missing.'
                    : ' If the verified material genuinely cannot support that length, write the accurate article it does support (shorter is fine) and list what is missing in reporting_gaps — never pad, never return an empty body.'));
        }
        $user .= ($research !== '' ? "\n\n=== RESEARCH ===" . $research : '');
        if ($mode === 'new' && filled($brief['feedback'] ?? null)) {
            $user .= "\n\nEDITOR'S FOCUS (subordinate to the editorial policy):\n" . Str::limit((string) $brief['feedback'], 1500, '');
        }

        $stage = match ($mode) { 'fix' => 'article_fix', 'revision' => 'article_revision', default => 'article_write' };
        // Structured output is generated in schema order. v2: the newest development first, then the body, and the
        // headline, summary, social post and FAQs last, written from the finished body (WriterV2).
        $head = [
            'status' => ['type' => 'string', 'enum' => $canRefuse ? ['ready', 'needs_reporting'] : ['ready']],
            'reporting_gaps' => ['type' => 'array', 'items' => ['type' => 'string']],
        ];
        $articleFields = $v2 ? [
            'newest_development' => ['type' => 'object', 'properties' => [
                'what' => ['type' => 'string'], 'when' => ['type' => 'string'],
                'confirmed_by' => ['type' => 'string'], 'evidence' => ['type' => 'string'],
            ], 'required' => ['what', 'when', 'confirmed_by', 'evidence'], 'additionalProperties' => false],
            'story_type' => ['type' => 'string', 'enum' => ['breaking', 'political', 'crime', 'world', 'explainer', 'human_interest', 'opinion']],
            'body' => ['type' => 'string'],
            'headline' => ['type' => 'string'],
            'excerpt' => ['type' => 'string'],
            'social_text' => ['type' => 'string'],
            'faqs' => ['type' => 'array', 'maxItems' => 3, 'items' => [
                'type' => 'object',
                'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string']],
                'required' => ['question', 'answer'],
                'additionalProperties' => false,
            ]],
        ] : [
            'story_type' => ['type' => 'string', 'enum' => ['breaking', 'political', 'crime', 'world', 'explainer', 'human_interest', 'opinion']],
            'headline' => ['type' => 'string'],
            'excerpt' => ['type' => 'string'],
            'body' => ['type' => 'string'],
        ];
        $data = $ai->json($stage, $system, $user, $head + $articleFields
            + ($withTakeaways ? ['takeaways' => ['type' => 'array', 'items' => ['type' => 'string']]] : []) + [
            'meta_title' => ['type' => 'string'],
            'meta_description' => ['type' => 'string'],
            'corrections' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['issue' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                'required' => ['issue', 'text'],
                'additionalProperties' => false,
            ]],
            'change_summary' => ['type' => 'string'],
            'update_note' => ['type' => 'string'],
        ], \App\Support\AiModels::writer(), 180);   // the WRITING model (gpt-5.4-mini) — never the research/fact-check model

        if (! $data) {
            try {
                $why = $ai->lastError();
            } catch (\Throwable) {
                $why = null;
            }
            self::$lastReject = 'the AI call returned nothing (' . ($why ?? 'no error recorded') . ')';
        }
        if ($data && ($data['status'] ?? 'ready') === 'needs_reporting') {
            self::$lastReject = 'the writer answered "needs reporting": ' . Str::limit(implode('; ', array_map('strval', (array) ($data['reporting_gaps'] ?? []))), 200);
            // Honest "not enough evidence" result. Callers that do not opt in keep getting null (nothing usable).
            return ! empty($brief['allow_needs_reporting'])
                ? ['needs_reporting' => true, 'reporting_gaps' => array_values(array_map('strval', (array) ($data['reporting_gaps'] ?? [])))]
                : null;
        }

        $body = $data ? \App\Support\ArticleSanitizer::clean(trim((string) ($data['body'] ?? ''))) : '';
        // Switched-off sections are removed in code before the fact-check and gate see the draft.
        $body = \App\Support\ArticleSections::strip($body, ! empty($brief['opinion']));
        if ($body === '' || str_word_count(strip_tags($body)) < 200) {
            self::$lastReject ??= 'the draft was ' . str_word_count(strip_tags($body)) . ' words (minimum 200)';

            return null;
        }

        // Wikipedia is not evidence for a news claim: unwrap those links (setting link_wikipedia can allow them).
        $body = \App\Support\LinkQuality::unwrapWikipedia($body);

        // Attributions the model left unlinked get the exact packet URL (policy section 11).
        if ($sources) {
            $body = \App\Services\SourcePacket::linkAttributions($body, \App\Services\SourcePacket::prepare(array_slice($sources, 0, 5), (string) ($brief['title'] ?? '')));
        }

        // Later developments in a revision are kept OUT of the body by structure:
        // the writer returns them separately and code adds the dated Update label,
        // so history can't be silently blended into the original reporting.
        $update = trim(strip_tags((string) ($data['update_note'] ?? '')));
        if ($mode === 'revision' && $update !== '') {
            $body .= '<p class="update-note"><strong>Update (' . e($brief['update_date'] ?? now(config('app.display_timezone', 'America/New_York'))->format('F j, Y'))
                . '):</strong> ' . e($update) . '</p>';
        }

        return [
            'story_type' => (string) $data['story_type'],
            'headline' => Str::limit(trim(strip_tags((string) $data['headline'])), 200, ''),
            'excerpt' => \App\Support\ArticleSanitizer::cleanText(Str::limit(trim((string) $data['excerpt']), 480, '')),
            'body' => $body,
            'takeaways' => $withTakeaways ? self::cleanTakeaways($data['takeaways'] ?? []) : [],
            'meta_title' => \App\Support\MetaTitle::fit((string) $data['meta_title']),
            'meta_description' => Str::limit(trim((string) $data['meta_description']), 170, ''),
            // [{issue, text}] — EditorialPipeline keeps only those that match a verified, correctable finding.
            'corrections' => array_values(array_filter(array_map(
                fn ($c) => is_array($c) && filled(trim(strip_tags((string) ($c['text'] ?? ''))))
                    ? ['issue' => (int) ($c['issue'] ?? 0), 'text' => trim(strip_tags((string) $c['text']))] : null,
                (array) ($data['corrections'] ?? []),
            ))),
            'change_summary' => trim((string) ($data['change_summary'] ?? '')),
            'reporting_gaps' => array_values(array_map('strval', (array) ($data['reporting_gaps'] ?? []))),
        ] + ($v2 ? [
            // Written from the finished body in the same call (WriterV2): an empty or broken social post is left
            // empty so Publisher generates a fresh one, and FAQs are filtered against the body by the pipeline.
            'social_text' => \App\Support\EditorialStandards::cleanSocial((string) ($data['social_text'] ?? '')),
            'faqs' => self::cleanFaqs($data['faqs'] ?? []),
            'newest_development' => is_array($data['newest_development'] ?? null) ? $data['newest_development'] : [],
        ] : []);
    }

    private function viaOpenAI(array $item, string $categoryName, string $sourceName, string $key, array $categories = []): array
    {
        // AI calls can outlive the web server's 30s limit — extend per call.
        \App\Support\AiEndpoint::timeLimit(180);

        $site = config('app.name', 'TheTrueDefender');
        $custom = Setting::get('ai_instructions'); // your custom editorial guidance, taught in the admin
        $fullText = $item['full_text'] ?? null;    // full source article, when the fetch succeeded

        // Category classification guidance (falls back to a fixed list if none passed).
        $catHints = [
            'politics' => 'US politics/government — elections, Congress, the White House, policy, political figures, campaigns',
            'us-news' => 'US domestic news that is NOT primarily political — crime, weather/disasters, business, health, society, local US events',
            'world' => 'International news happening mainly outside the United States',
            'story-of-hope' => 'ONLY genuinely uplifting human-interest stories with a positive outcome (rescues, generosity, recoveries, comebacks, community wins). NEVER deaths, obituaries, tragedies, accidents, crime, disasters, celebrity gossip or controversy — classify those as us-news or world',
        ];
        $slugs = $categories ? array_column($categories, 'slug') : array_keys($catHints);
        $catLines = collect($categories ?: array_map(fn ($s) => ['slug' => $s, 'name' => ucwords(str_replace('-', ' ', $s))], $slugs))
            ->map(fn ($c) => '  - ' . $c['slug'] . ' (' . $c['name'] . '): ' . ($catHints[$c['slug']] ?? $c['name']))
            ->implode("\n");

        // 7 Dec: only a SHORT first draft. Every queued story is researched and written in full by the editorial
        // writer (EditorialPipeline), which replaces this body, headline, excerpt and meta; the full-length
        // ingest article (and its follow-up "expand" call) cost ~2 minutes of GPU per story and was thrown away.
        // This draft still names the story (headline, section, tags, flags, SEO, FAQs) and is the fallback
        // text if the source page disappears before research.
        $lengthRule = 'Body: a SHORT factual first draft — 2-4 short <p> paragraphs, about 120-200 words in total, '
            . 'covering only the key verified facts (who, what, when, where). No <h2> headings. The full article '
            . 'is written later from wider research, so never pad it.';

        // Optional sections follow the site switches (App\Support\ArticleSections),
        // so a switched-off section is never even requested from the model.
        $withTakeaways = false;   // the editorial writer writes the takeaways for the final article
        $takeawaysRule = $withTakeaways
            ? 'Also return "takeaways": ZERO to four short bullet points, only when the story has distinct points worth '
              . 'summarizing — never pad to a fixed number. One sentence each, ≤22 words, no leading dashes, factual and '
              . 'self-contained. Grounded ONLY in the article — never invent. These render as a summary box, so they must '
              . 'stand alone without the article.'
            : 'Do NOT write key takeaways, a summary box or bullet-point recap anywhere.';

        $termRule = \App\Services\HeadlineGuard::TERM_RULE;
        $system = <<<SYS
        You are a news editor for "{$site}", an independent US news outlet.
        Rewrite the source material below into an ORIGINAL news article in your own words.
        Rules:
        - Do NOT copy sentences or distinctive phrasing from the source; write fresh, neutral, factual prose.
        - Only use facts present in the provided source material. Do not invent quotes, numbers, or details.
        - Write ONLY the article itself. NEVER include meta-commentary, SEO notes, or process text —
          no "the focus keyword is…", "the phrase people will search for…", "in this article we will…",
          "meta description", "according to the provided information", "as an AI", or similar. Write like a
          human journalist filing a finished story, not instructions to a tool.
        - Write a finished story with accurate attribution; never imply first-hand reporting we did not do.
          Do not describe the AI process or call the reporting "the snippet" or "the provided text".
          Omit unsupported details and identify material uncertainty honestly.
        - If the source material is brief, write a shorter but COMPLETE, self-contained story. Never pad it
          with sentences about what the source did or didn't say.
        - NEVER output placeholder or template tokens of any kind — e.g. [[LINK]], [LINK], [URL],
          {{source}}, [citation needed], [insert quote], [image]. Write the finished words only; if you
          link a phrase, use an exact supplied source URL or leave it as plain text. Never invent a URL.
        - You did NOT conduct any interviews or outreach. NEVER write that this outlet contacted, reached
          out to, emailed, called, or interviewed anyone, and never write that a person or agency "did not
          respond to a request for comment" as if WE sought comment. Only mention that comment was sought
          if you attribute it explicitly to the original outlet (e.g. "Reuters reported it had contacted…").
        - Attribute facts naturally to the named official, document or publication that established them.
          Avoid vague references such as "the report says". Preserve qualifications on allegations.
        - {$lengthRule}
        - Write a fresh headline (not identical to the source) that ACCURATELY and specifically describes
          what happened — who did what. It must be fully supported by the story. NO clickbait or sensational
          wording: avoid "slams", "rips", "destroys", "blasts", "shocking", "you won't believe", all-caps, or
          questions that tease instead of inform. Then a one-sentence factual excerpt.
        - Also write social_text: a single punchy social-media caption (max 180 characters) that
          hooks readers to click through. No hashtags, no URL, no quotation marks; at most one emoji.
        - Headline, excerpt and social_text: {$termRule}
        - Source: {$sourceName}. Include necessary attribution naturally in the article itself.

        Classify the story into EXACTLY ONE category by its actual content (ignore which
        feed it came from). Return its slug in "category":
        {$catLines}
        Choose the single best fit; when a story is both political and US-domestic, prefer politics.

        Also return "tags": 3 to 5 evergreen TOPIC labels for this story — the durable
        subjects a reader would follow over time, NOT one-off specifics. Use broad, reusable
        entities: people, places, organizations, and ongoing issues (e.g. "Immigration",
        "Donald Trump", "Federal Reserve", "Ukraine War", "Supreme Court"). Title Case,
        1-3 words each, no hashtags. Prefer labels that many future stories could also share.
        Never use a label that implies something the article does not establish (an arrest before a flight is not "Drunk Driving"; an allegation is not "Fraud").

        {$takeawaysRule}

        Also return "faqs": 2 to 3 genuine questions a reader would ask about THIS story,
        each with a concise 1-2 sentence answer grounded ONLY in the source's facts.
        Write real, useful questions (who/what/when/why/how/what next) — never filler like
        "What is this article about?". If a question can't be answered from the facts, omit it.

        Also classify the story's prominence — be CONSERVATIVE, most stories are neither:
        - is_breaking: TRUE only for urgent, just-happened major events (mass-casualty
          events, death/attack on a major figure, war escalation, major disaster, a
          market/political shock). Routine updates, analysis, and features are FALSE.
        - is_top_story: TRUE only for nationally significant stories worth featuring on
          the front page. Ordinary daily news is FALSE.
        - is_trending: TRUE only for stories likely to draw wide public interest, sharing,
          or debate (viral/high-engagement human interest, controversy, celebrity, buzz).
          This is about POPULARITY, distinct from importance. Niche/routine items are FALSE.

        SEO (required — the story must be search-optimized from the start):
        - focus_keyword: a SIMPLE 2-3 word search phrase that appears VERBATIM in your
          headline (the main person/place/topic a reader would type). No punctuation,
          never 4+ words, never a sentence.
        - Do NOT stuff the focus_keyword into the body or repeat it; mention the subject
          naturally where it fits. The first sentence must never restate the headline.
        - meta_title: <=60 characters, compelling, MUST contain the focus_keyword.
        - meta_description: about 140-160 characters, stating the most important fact
          (naturally containing the focus_keyword).
        - READABILITY: clear, natural American English; mix short and longer sentences;
          plain words; active voice.
        SYS;

        // The permanent editorial policy (+ admin house-voice notes) governs this
        // draft too; it overrides anything above that conflicts with it.
        $system = \App\Support\EditorialPolicy::forPrompt() . "\n\n" . self::STRICT_SPECIFICS . "\n\n=== THIS TASK ===\n" . $system;

        // Data-driven: qualities learned from our own best-performing hooks —
        // subordinate to the policy (accuracy and the no-clickbait rules always win).
        $learned = Setting::get('learned_style_guide');
        if (filled($learned)) {
            $system .= "\n\nLearned headline/opening qualities (apply only where consistent with the editorial "
                . "policy; never copy an example verbatim; never clickbait or sensational wording):\n" . $learned;
        }

        $user = "SOURCE TITLE: {$item['title']}\nSOURCE URL: {$item['link']}\n\nSOURCE SUMMARY: {$item['summary']}";
        // Freshness: the writer must know when the source published and what "now" is,
        // so older developments are written as dated background, never as new.
        if (($published = $item['source_published_at'] ?? $item['published_at'] ?? null) instanceof \DateTimeInterface) {
            $tz = config('app.display_timezone', 'America/New_York');
            $user = 'SOURCE PUBLISHED: ' . \Illuminate\Support\Carbon::instance($published)->setTimezone($tz)->format('l, F j, Y g:i A T')
                . "\nTODAY: " . now($tz)->format('l, F j, Y g:i A T')
                . "\nLead with the newest verified development in the source. Give earlier events their dates as background; "
                . "never present them as new, and never call something \"breaking\" or \"today\" unless the source shows it happened today.\n"
                . \App\Support\NewsCalendar::block() . "\n\n"
                . $user;
        }
        if (filled($fullText)) {
            $user .= "\n\nFULL SOURCE ARTICLE TEXT:\n{$fullText}";
        }

        $response = Http::withToken(trim($key))
            ->timeout(90)
            ->retry(2, 1000, \App\Support\OpenAiRetry::when(), throw: false) // transient blips only
            ->acceptJson()
            ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                'model' => Setting::get('openai_model', config('services.openai.model')),
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'rewritten_article',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'title' => ['type' => 'string'],
                                'excerpt' => ['type' => 'string'],
                                'social_text' => ['type' => 'string'],
                                'body' => ['type' => 'string'],
                                'category' => ['type' => 'string', 'enum' => array_values($slugs)],
                                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ] + ($withTakeaways ? ['takeaways' => ['type' => 'array', 'items' => ['type' => 'string']]] : []) + [
                                'faqs' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'question' => ['type' => 'string'],
                                            'answer' => ['type' => 'string'],
                                        ],
                                        'required' => ['question', 'answer'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                                'is_breaking' => ['type' => 'boolean'],
                                'is_top_story' => ['type' => 'boolean'],
                                'is_trending' => ['type' => 'boolean'],
                                'focus_keyword' => ['type' => 'string'],
                                'meta_title' => ['type' => 'string'],
                                'meta_description' => ['type' => 'string'],
                            ],
                            'required' => array_values(array_filter(['title', 'excerpt', 'social_text', 'body', 'category', 'tags', $withTakeaways ? 'takeaways' : null, 'faqs', 'is_breaking', 'is_top_story', 'is_trending', 'focus_keyword', 'meta_title', 'meta_description'])),
                            'additionalProperties' => false,
                        ],
                    ],
                ],
            ])
            ->throw();

        $content = data_get($response->json(), 'choices.0.message.content', '');
        $data = json_decode($content, true);

        if (! is_array($data) || blank($data['title'] ?? null)) {
            throw new \RuntimeException('AI returned unparseable output');
        }

        $body = trim($data['body'] ?? '');

        return [
            'title' => Str::limit(trim($data['title']), 200, ''),
            'excerpt' => \App\Support\ArticleSanitizer::cleanText(Str::limit(trim($data['excerpt'] ?? ''), 480, '')),
            'social_text' => \App\Support\ArticleSanitizer::cleanText(Str::limit(trim($data['social_text'] ?? ''), 300, '')),
            'body' => \App\Support\ArticleSections::strip(\App\Support\ArticleSanitizer::clean($body)),
            'category' => $data['category'] ?? null,
            'tags' => array_values(array_filter(array_map('strval', (array) ($data['tags'] ?? [])))),
            'takeaways' => $withTakeaways ? self::cleanTakeaways($data['takeaways'] ?? []) : [],
            'faqs' => self::cleanFaqs($data['faqs'] ?? []),
            'is_breaking' => (bool) ($data['is_breaking'] ?? false),
            'is_top_story' => (bool) ($data['is_top_story'] ?? false),
            'is_trending' => (bool) ($data['is_trending'] ?? false),
            'focus_keyword' => Str::limit(trim((string) ($data['focus_keyword'] ?? '')), 60, ''),
            'meta_title' => \App\Support\MetaTitle::fit((string) ($data['meta_title'] ?? '')),
            'meta_description' => Str::limit(trim((string) ($data['meta_description'] ?? '')), 170, ''),
        ];
    }

    /**
     * Normalize AI takeaways: strip tags/leading dashes, drop empties, cap at 4.
     *
     * @return array<int,string>
     */
    public static function cleanTakeaways($raw): array
    {
        $out = [];
        foreach ((array) $raw as $t) {
            $t = \App\Support\ArticleSanitizer::cleanText(ltrim(trim(strip_tags((string) $t)), "-•* \t"));
            if ($t !== '') {
                $out[] = Str::limit($t, 200, '');
            }
        }

        return array_slice(array_values($out), 0, 4);
    }

    /**
     * Normalize AI FAQs into [{question, answer}], dropping any incomplete pair.
     *
     * @return array<int,array{question:string,answer:string}>
     */
    public static function cleanFaqs($raw): array
    {
        $out = [];
        foreach ((array) $raw as $f) {
            $q = \App\Support\ArticleSanitizer::cleanText(trim(strip_tags((string) ($f['question'] ?? ''))));
            $a = \App\Support\ArticleSanitizer::cleanText(trim(strip_tags((string) ($f['answer'] ?? ''))));
            if ($q !== '' && $a !== '') {
                $out[] = ['question' => Str::limit($q, 180, ''), 'answer' => Str::limit($a, 600, '')];
            }
        }

        return array_slice($out, 0, 4);
    }

    /** Deterministic non-AI fallback: light reformat + clear notice. */
    private function stub(array $item): array
    {
        $summary = $item['summary'] ?: $item['title'];

        return [
            'title' => $item['title'],
            'excerpt' => Str::limit($summary, 180),
            'social_text' => null,
            'body' => '<p>' . e($summary) . '</p>'
                . '<p><em>This is an automated draft awaiting AI rewriting. '
                . 'The AI request failed or is not configured — check the API key '
                . 'and your OpenAI account credits in AI &amp; Ads Settings.</em></p>',
            'category' => null,
            'tags' => [],
            'takeaways' => [],
            'faqs' => [],
            'is_breaking' => false,
            'is_top_story' => false,
            'is_trending' => false,
        ];
    }

    /** Plain text of an article's "Our Take" section (without the Related link line). */
    public static function takeText(string $html): string
    {
        $html = preg_replace('/<p[^>]*class="[^"]*related-inline[^"]*"[^>]*>.*?<\/p>/is', ' ', $html);
        if (! preg_match('/<h2[^>]*>\s*Our Take\s*<\/h2>(.*)$/is', $html, $m)) {
            return '';
        }

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</p>', ' </p>', $m[1])))));
    }

    /**
     * Opening and closing sentences of our most recent articles, so a new article
     * never reuses their wording. Returns a prompt block ('' if none). (It no
     * longer quotes "Our Take" lines: naming that section in the prompt nudged the
     * model to write one, and the section is switched off for news.)
     */
    private function recentPhrasingToAvoid(): string
    {
        $firstSentence = fn (string $text) => trim(Str::before(trim($text) . ' ', '. '));

        $lines = \App\Models\Post::where('status', 'published')->latest('published_at')->take(12)->pluck('body')
            ->flatMap(function ($body) use ($firstSentence) {
                $html = preg_replace('/<p[^>]*class="[^"]*(?:related-inline|update-note)[^"]*"[^>]*>.*?<\/p>/is', ' ', (string) $body);
                $plain = trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</p>', ' </p>', $html))));
                $sentences = preg_split('/(?<=[.!?])\s+/', $plain) ?: [];

                return array_filter([
                    $firstSentence($plain),                                   // how it opens
                    count($sentences) > 1 ? end($sentences) : null,           // how it ends
                ]);
            })
            ->filter(fn ($s) => mb_strlen($s) >= 25)
            ->map(fn ($s) => '  • ' . Str::limit($s, 160))
            ->unique()->values();

        if ($lines->isEmpty()) {
            return '';
        }

        return "- Do not reuse the wording or sentence pattern of these opening and closing lines from\n"
            . "  our recent articles:\n" . $lines->implode("\n") . "\n";
    }
}

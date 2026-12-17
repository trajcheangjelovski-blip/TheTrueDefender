<?php

namespace App\Services;

use App\Models\Post;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Raises a single post's on-page SEO to target: a headline phrase the article
 * itself uses as focus keyword, proper meta, 2-3 H2 subheadings inserted between
 * existing paragraphs, validated links — then re-scores. No sentence of the body,
 * no fact and neither the title nor the slug is changed.
 *
 * Shared by the posts:seo-boost bulk command (past posts) and IngestService
 * (new posts that land under target after the normal rewrite/optimize).
 */
class SeoBooster
{
    public function __construct(
        private SeoAnalyzer $analyzer,
        private LinkEnricher $links,
    ) {}

    /**
     * Boost one post in place. Returns the new SEO score, or the current score
     * unchanged when there is no API key or the AI returns nothing.
     */
    public function boost(Post $post): int
    {
        $key = \App\Support\AiEndpoint::key();
        if (blank($key)) {
            return (int) ($post->seo_score ?? 0);
        }

        // The focus keyword is a phrase of the headline that the article itself uses (in the
        // opening paragraph where possible). A headline phrase the text never uses ("space-based
        // weapon" when the article says "space weapon") failed three checks on every post.
        $keyword = self::pickKeyword((string) $post->title, (string) $post->body);
        // Background SEO runs must not overwrite the final editor's metadata.
        $finalReview = OpenAiEditor::isFinal($post);
        $seoData = $finalReview ? null : $this->generate($post, (string) $key, $keyword);
        if ($finalReview && $keyword && blank($post->focus_keyword)) {
            $post->forceFill(['focus_keyword' => $keyword])->saveQuietly();
        }
        if ($seoData) {
            if ($keyword) {
                $seoData['focus_keyword'] = $keyword;   // the AI may not swap in a phrase the article never uses
            }
            $post->forceFill(self::checkedMeta($post, $seoData))->saveQuietly();
        }

        // 2-3 short subheadings for a long article without any (no sentence is changed).
        try {
            if (! $finalReview && ($body = $this->withSubheadings($post))) {
                $post->forceFill(['body' => $body])->saveQuietly();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("SEO subheadings #{$post->id}: " . $e->getMessage());
        }

        // Validated internal/external links on the new body.
        try {
            $this->links->enrichPost($post);
        } catch (\Throwable) {
            // non-fatal — the fallback below still guarantees one link
        }

        // Guarantee at least one internal link (otherwise the link check hard-fails).
        if (substr_count(strtolower((string) $post->body), '<a ') === 0) {
            // The most similar article only (RelatedPosts) — never just the newest one in the section.
            if ($line = \App\Support\RelatedPosts::fallbackLine($post)) {
                $post->body = (string) $post->body . $line;
                $post->saveQuietly();
            }
        }

        $analysis = $this->analyzer->analyze(
            $post->title, $post->body, $post->meta_title,
            $post->meta_description, $post->focus_keyword, route('post.show', $post),
            filled($post->featured_image),
        );
        $post->forceFill([
            'seo_score' => $analysis['score'],
            'seo_analysis' => $analysis,
            'seo_analyzed_at' => now(),
        ])->saveQuietly();

        return (int) ($analysis['score'] ?? 0);
    }

    /**
     * One AI call: concise title-derived keyword and optimized meta title/description.
     * The article body is left exactly as written.
     *
     * @return array{focus_keyword:string,meta_title:string,meta_description:string}|null
     */
    private function generate(Post $post, string $key, ?string $keyword = null): ?array
    {
        // Meta fields only. The body is NEVER rewritten here: the old body pass
        // planted the headline keyword in the first paragraph and 3-4 more times,
        // which made every article open by echoing its headline and repeat itself
        // (keyword stuffing) — a low-quality signal. The article is written once,
        // by Rewriter::synthesize, and left as written.
        $body = Str::limit(trim(strip_tags((string) $post->body)), 6000, '');

        $system = <<<SYS
        You are an on-page SEO editor for a US news site. Write search metadata for the
        article below WITHOUT changing any facts, quotes, numbers, names, or its meaning.
        Return JSON:
        - focus_keyword: a SIMPLE 2-3 word search phrase taken VERBATIM from the TITLE
          (the main person/place/topic a reader would type). No punctuation, never 4+
          words, never a sentence.
        - meta_title: <=60 characters, accurate and specific, containing the focus_keyword. Shorten the
          headline; never swap its terms for broader or different ones ("performance improvement periods"
          is not "reviews"; a detainer is not an arrest; a proposal is not a law).
        - meta_description: about 140-160 characters, stating the article's most important
          fact and naturally containing the focus_keyword. Accurate — no clickbait, no
          exaggeration, nothing the article doesn't support.
        SYS;
        if ($keyword) {
            $system .= "\nUse exactly this focus_keyword (it is in the title and the article): \"{$keyword}\".";
        }

        $response = Http::withToken(trim($key))->timeout(90)
            ->retry(2, 1000, \App\Support\OpenAiRetry::when(), throw: false)
            ->acceptJson()
            ->post(\App\Support\AiEndpoint::url('chat/completions'), [
                'model' => Setting::get('openai_model', config('services.openai.model')),
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => 'TITLE: ' . $post->title . "\n\nARTICLE:\n" . $body],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'seo_boost',
                        'strict' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'focus_keyword' => ['type' => 'string'],
                                'meta_title' => ['type' => 'string'],
                                'meta_description' => ['type' => 'string'],
                            ],
                            'required' => ['focus_keyword', 'meta_title', 'meta_description'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
            ])->throw();

        $data = json_decode(data_get($response->json(), 'choices.0.message.content', ''), true);
        if (! is_array($data) || blank($data['focus_keyword'] ?? null)) {
            return null;
        }

        return [
            'focus_keyword' => Str::limit(trim($data['focus_keyword']), 60, ''),
            'meta_title' => \App\Support\MetaTitle::fit($data['meta_title']),
            'meta_description' => Str::limit(trim($data['meta_description']), 170, ''),
        ];
    }

    /**
     * The best 2-3 word headline phrase for the focus keyword: one the article uses in its
     * opening paragraph and at a natural density (0.3-2.5%), else one it uses at all.
     * Null when the article uses no headline phrase (the AI then picks one).
     */
    public static function pickKeyword(string $title, string $bodyHtml): ?string
    {
        $norm = fn (string $s) => str_replace(["\u{2018}", "\u{2019}"], "'",
            mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')))));
        $text = $norm($bodyHtml);
        $plain = html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $words = max(1, str_word_count($text));
        preg_match('/<p[^>]*>(.*?)<\/p>/is', $bodyHtml, $m);
        $lead = $norm($m[1] ?? '');

        $stop = ['a', 'an', 'the', 'and', 'or', 'of', 'in', 'on', 'at', 'to', 'for', 'by', 'with', 'from', 'as', 'is', 'are', 'was',
            'be', 'after', 'before', 'over', 'into', 'its', 'his', 'her', 'their', 'says', 'said', 'say', 'not', 'but', 'than', 'that', 'this', 'new'];
        $split = fn (string $s) => array_values(array_filter(preg_split('/[\s-]+/u', trim(preg_replace("/[^\p{L}\p{N}\s'-]+/u", ' ', $s)))));
        $titleTokens = $split($norm($title));
        $titleWords = array_flip(array_filter(array_map(fn ($w) => preg_replace("/'s?$/u", '', $w), $titleTokens),
            fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, $stop, true)));
        // A phrase never spans a letter of an abbreviation ("U.S." -> "u s") or a possessive
        // ("trump's"): "s military" is not a search phrase.
        $broken = fn (string $w) => mb_strlen($w) < 2 || str_contains($w, "'");

        // Candidates: 2-3 word phrases of the headline, and phrases of the opening paragraph made
        // only of headline words (the headline says "space-based weapon", the article "space weapon").
        $candidates = [];
        foreach ([[$titleTokens, true], [$split($lead), false]] as [$tokens, $fromTitle]) {
            foreach ([3, 2] as $n) {
                for ($i = 0; $i + $n <= count($tokens); $i++) {
                    $gram = array_slice($tokens, $i, $n);
                    if (in_array($gram[0], $stop, true) || in_array($gram[$n - 1], $stop, true) || mb_strlen(implode('', $gram)) < 6
                        || array_filter($gram, $broken)) {
                        continue;
                    }
                    if (! $fromTitle && count(array_filter($gram, fn ($w) => isset($titleWords[$w]))) < $n) {
                        continue;
                    }
                    $candidates[implode(' ', $gram)] ??= $fromTitle;
                }
            }
        }
        // Last resort, one headline word the article opens with ("syria"): scored lower, so any
        // phrase that works as well wins.
        foreach (array_keys($titleWords) as $w) {
            if (mb_strlen($w) >= 5) {
                $candidates[$w] ??= true;
            }
        }

        $best = null;
        $bestScore = 0;
        foreach ($candidates as $phrase => $inTitle) {
            $n = count(explode(' ', $phrase));
            $count = preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $text);
            if ($count === 0) {
                continue;
            }
            $density = substr_count($text, $phrase) / $words * 100;   // as SeoAnalyzer counts it
            if ($n === 1 && ! preg_match('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $lead)) {
                continue;
            }
            // A single word should be a name the article writes capitalised ("Syria", not "military").
            $name = $n === 1 && preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote(mb_convert_case($phrase, MB_CASE_TITLE), '/') . '/u', $plain)
                > preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $plain);
            $score = ($n === 1 ? ($name ? -1 : -2) : 1)
                + (str_contains($lead, $phrase) ? 4 : 0)
                + ($density >= 0.3 && $density <= 2.5 ? 2 : 0)
                + ($inTitle ? 1 : 0)
                + ($n === 3 ? 0.5 : 0)                       // more specific, when it is just as well used
                + min($count, 20) / 20;                      // the phrase the article uses most
            if ($score > $bestScore) {
                [$best, $bestScore] = [$phrase, $score];
            }
        }

        return $best;
    }

    /**
     * Meta fields as saved: the title must contain the focus keyword (else the headline is
     * used when it fits and contains it), and the description is kept to 160 characters.
     *
     * @param  array{focus_keyword:string,meta_title:string,meta_description:string}  $seo
     * @return array<string,string>
     */
    public static function checkedMeta(Post $post, array $seo): array
    {
        $kw = mb_strtolower(trim($seo['focus_keyword']));
        $metaTitle = trim($seo['meta_title']);
        if ($kw !== '' && ! str_contains(mb_strtolower($metaTitle), $kw)) {
            $title = trim((string) $post->title);
            if (str_contains(mb_strtolower($title), $kw) && mb_strlen($title) <= 60) {
                $metaTitle = $title;
            }
        }
        $desc = trim($seo['meta_description']);
        if (mb_strlen($desc) > 160) {
            $cut = mb_substr($desc, 0, 160);
            $stop = (int) mb_strrpos($cut, '.');
            $desc = $stop >= 110
                ? mb_substr($cut, 0, $stop + 1)
                : rtrim(mb_substr($cut, 0, (int) mb_strrpos(mb_substr($cut, 0, 158), ' ')), " ,;:-") . '…';
        }

        return ['focus_keyword' => $seo['focus_keyword'], 'meta_title' => $metaTitle, 'meta_description' => $desc];
    }

    /**
     * 2-3 short <h2> subheadings for an article of 350+ words with none. The AI only names the
     * sections; code inserts them between existing paragraphs, so no sentence changes. A heading
     * is kept only if it is a short label whose names and numbers all appear in the article.
     */
    public function withSubheadings(Post $post): ?string
    {
        $body = (string) $post->body;
        if (stripos($body, '<h2') !== false || stripos($body, '<h3') !== false || str_word_count(strip_tags($body)) < 350) {
            return null;
        }
        preg_match_all('#<p\b[^>]*>.*?</p>#is', $body, $m, PREG_OFFSET_CAPTURE);
        $paras = $m[0];
        if (count($paras) < 6) {
            return null;
        }
        $list = '';
        foreach ($paras as $i => [$html]) {
            $list .= '[' . ($i + 1) . '] ' . Str::limit(trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 400) . "\n";
        }

        $system = <<<'SYS'
        You add subheadings to a finished news article so readers can scan it. Do not change the
        article. Choose 2 or 3 places where a new part of the story begins and give each a short,
        plain, factual subheading (2 to 6 words, no quotation marks, no question, no clickbait),
        in sentence case: capitalise only the first word and names.
        Use only names, places and numbers that appear in the paragraphs that follow it. Never
        put a subheading before paragraph 3, and leave at least 2 paragraphs between subheadings.
        SYS;
        $data = (new AiClient)->json('seo_subheadings', $system, "HEADLINE: {$post->title}\n\nPARAGRAPHS:\n{$list}", [
            'subheadings' => ['type' => 'array', 'maxItems' => 3, 'items' => [
                'type' => 'object',
                'properties' => ['before_paragraph' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                'required' => ['before_paragraph', 'text'],
                'additionalProperties' => false,
            ]],
        ], \App\Support\AiModels::writer(), 120);

        $headings = self::validSubheadings((array) ($data['subheadings'] ?? []), $body, count($paras));
        if (count($headings) < 2) {
            return null;
        }
        krsort($headings);   // insert from the end so earlier offsets stay valid
        foreach ($headings as $before => $text) {
            $offset = $paras[$before - 1][1];
            $body = substr($body, 0, $offset) . '<h2>' . e($text) . "</h2>\n" . substr($body, $offset);
        }
        if (\App\Support\ArticleSections::found($body, \App\Support\PublishGate::isOpinion($post))) {
            return null;   // never add a switched-off section ("Key Takeaways", "Our Take", ...)
        }

        return $body;
    }

    /**
     * @param  array<int,array{before_paragraph:int,text:string}>  $raw
     * @return array<int,string> paragraph number (1-based) => heading text
     */
    public static function validSubheadings(array $raw, string $bodyHtml, int $paragraphs): array
    {
        $plain = html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_strtolower($plain);
        $out = [];
        $last = -10;
        $raw = collect($raw)->filter(fn ($h) => is_array($h))->sortBy(fn ($h) => (int) ($h['before_paragraph'] ?? 0))->values()->all();
        foreach ($raw as $h) {
            $at = (int) ($h['before_paragraph'] ?? 0);
            $label = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($h['text'] ?? ''))), " \t.:");
            $n = str_word_count($label);
            if ($at < 3 || $at > $paragraphs - 1 || $at - $last < 3 || $n < 2 || $n > 7 || mb_strlen($label) > 60
                || preg_match('/["\x{201C}\x{201D}?!]/u', $label)) {
                continue;
            }
            // Every capitalised word after the first must be in the article: kept as a name where the
            // article writes it capitalised, lowercased where the article uses it as an ordinary word
            // ("Pentagon Response" -> "Pentagon response"); a word the article never uses (an
            // invented name or place) rejects the heading. Every number must be in the article too.
            $parts = preg_split('/(\s+)/u', $label, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $k => $word) {
                if ($k === 0 || trim($word) === '') {
                    continue;
                }
                $bare = trim($word, " ,;:'()");
                if (preg_match('/\d/', $bare)) {
                    if (! str_contains($text, mb_strtolower($bare))) {
                        continue 2;
                    }
                } elseif (preg_match('/^\p{Lu}/u', $bare)) {
                    $asName = preg_match('/(?<![\p{L}])' . preg_quote($bare, '/') . '(?![\p{L}])/u', $plain);
                    if (! $asName && preg_match('/(?<![\p{L}])' . preg_quote(mb_strtolower($bare), '/') . '(?![\p{L}])/u', $text)) {
                        $parts[$k] = str_replace($bare, mb_strtolower($bare), $word);
                    } elseif (! $asName && mb_strlen($bare) > 3) {
                        continue 2;
                    }
                }
            }
            $out[$at] = implode('', $parts);
            $last = $at;
        }

        return $out;
    }
}

<?php

namespace App\Services;

use App\Models\Post;
use App\Support\ArticleSections;
use App\Support\EditorialStandards;

final class ReviewQuality
{
    /** Give the reviewer concrete priorities without spending another call. */
    public static function hints(array $draft): array
    {
        $body = (string) ($draft['body'] ?? '');
        $title = (string) ($draft['meta_title'] ?? '');
        $description = trim((string) ($draft['meta_description'] ?? ''));
        preg_match('~<p\b[^>]*>(.*?)</p>~is', $body, $m);
        $lead = html_entity_decode(strip_tags($m[1] ?? ''), ENT_QUOTES | ENT_HTML5);
        $phrase = SeoBooster::pickKeyword($title ?: ($draft['headline'] ?? ''), $body);
        $hints = [];
        preg_match_all('~\b[A-Z][a-z]{3,}\b~u', $lead, $names);
        foreach (array_unique($names[0]) as $name) {
            if (in_array($name, ['This', 'That', 'After', 'Officials', 'Police', 'While', 'When', 'According', 'Before', 'With', 'Under', 'From', 'More', 'Some', 'Forecasters'], true)) {
                continue;
            }
            $count = preg_match_all('~\b' . preg_quote($name, '~') . '\b~u', strip_tags($body));
            if ($count >= 2 && str_contains($description . ' ' . ($draft['excerpt'] ?? ''), $name)) {
                $hints[] = "Include {$name} in search_title if this names the story subject or location.";
                break;
            }
        }
        if (! $phrase || mb_stripos($title, $phrase) === false || mb_stripos($lead, $phrase) === false) {
            $hints[] = 'Use the same precise subject in the search title and lead where natural.';
        }
        if (mb_strlen($description) < 120 || mb_strlen($description) > 160 || ! preg_match('/[.!?][”"’)]?$/u', $description)) {
            $hints[] = 'Replace the incomplete or poorly sized meta description with a full sentence.';
        }
        $summary = trim(strip_tags((string) ($draft['excerpt'] ?? '')));
        if ($summary !== '' && $lead !== '' && mb_stripos($lead, mb_substr($summary, 0, 45)) !== false) {
            $hints[] = 'The excerpt repeats the lead. Give readers a different verified detail.';
        }
        if (str_word_count(EditorialStandards::sentences($lead)[0] ?? '') > 30) {
            $hints[] = 'Split the long first sentence without losing attribution.';
        }

        $ease = SeoAnalyzer::readingEase($body);
        if ($ease < 50) {
            preg_match_all('~<p\b[^>]*>(.*?)</p>~is', $body, $paragraphs);
            $scores = [];
            foreach ($paragraphs[1] as $i => $paragraph) {
                $plain = html_entity_decode($paragraph, ENT_QUOTES | ENT_HTML5);
                if (str_word_count($plain) < 12 || preg_match('~[<"“”]~u', $plain)) {
                    continue;
                }
                $score = SeoAnalyzer::readingEase($paragraph);
                if ($score < 50) {
                    $scores[$i + 1] = $score;
                }
            }
            if ($scores) {
                asort($scores);
                $targets = implode(', ', array_slice(array_keys($scores), 0, 4));
                $hints[] = "Flesch reading ease {$ease}/100. Aim for 55–65. Simplify dense prose in paragraphs {$targets} (count <p> from 1).";
            }
        }

        return $hints;
    }

    /** Select unique sentences that can be replaced without crossing a quote or link. */
    public static function targets(string $body): array
    {
        if (SeoAnalyzer::readingEase($body) >= 50) {
            return [];
        }
        preg_match_all('~<p\b[^>]*>(.*?)</p>~is', $body, $paragraphs);
        $ranked = [];
        foreach ($paragraphs[1] as $paragraph) {
            if (preg_match('~["“”]~u', html_entity_decode($paragraph, ENT_QUOTES | ENT_HTML5))) {
                continue;
            }
            foreach (EditorialStandards::sentences(strip_tags($paragraph)) as $sentence) {
                $words = str_word_count($sentence);
                if ($words < 12 || $words > 65 || substr_count($body, $sentence) !== 1
                    || ! preg_match('~[.!?]$~', $sentence) || str_contains($sentence, '&')) {
                    continue;
                }
                $difficulty = 55 - SeoAnalyzer::readingEase($sentence);
                if ($difficulty > 0) {
                    $ranked[$sentence] = $words * $difficulty;
                }
            }
        }
        arsort($ranked);
        $targets = [];
        foreach (array_slice(array_keys($ranked), 0, 12) as $i => $text) {
            $targets['s' . ($i + 1)] = $text;
        }

        return $targets;
    }

    /** Prefer a complete headline clause over an arbitrary last word. */
    public static function title(string $title): string
    {
        if (mb_strlen($title) > 60) {
            $parts = preg_split('~\s+(?=amid |after |as |while |during |despite |following |— |– )~iu', $title);
            while (count($parts) > 1) {
                array_pop($parts);
                $short = rtrim(implode(' ', $parts), ', ');
                if (mb_strlen($short) >= 30 && mb_strlen($short) <= 60) {
                    return $short;
                }
            }
        }

        return \App\Support\MetaTitle::fit($title);
    }

    /** Validate short topic labels against the section itself. Never insert model HTML. */
    public static function headings(string $body, array $suggestions): array
    {
        if (! $suggestions || preg_match('~<h[23]\b~i', $body) || str_word_count(strip_tags($body)) < 350) {
            return [$body, []];
        }
        preg_match_all('~<p\b[^>]*>.*?</p>~is', $body, $m, PREG_OFFSET_CAPTURE);
        $paragraphs = $m[0];
        if (count($paragraphs) < 6) {
            return [$body, []];
        }
        $labels = SeoBooster::validSubheadings(array_slice($suggestions, 0, 2), $body, count($paragraphs));
        $result = $body;
        $used = [];
        krsort($labels);
        foreach ($labels as $at => $label) {
            $section = html_entity_decode(strip_tags($paragraphs[$at - 1][0] . ' ' . $paragraphs[$at][0]), ENT_QUOTES | ENT_HTML5);
            // Extractive labels only. Reject invented names, loaded claims and misplaced headings.
            if (! preg_match("~^[\p{L}][\p{L} '’\-]+$~u", $label)
                || ! preg_match('~(?<![\pL\pN])' . preg_quote($label, '~') . '(?![\pL\pN])~iu', $section)
                || in_array(mb_strtolower($label), array_map('mb_strtolower', $used), true)) {
                continue;
            }
            $used[$at] = $label;
            $result = substr_replace($result, '<h2>' . e($label) . "</h2>\n", $paragraphs[$at - 1][1], 0);
        }

        return ArticleSections::found($result, false) ? [$body, []] : [$result, $used];
    }

    /** A whole checked sentence is preferable to a character cut, even below the target length. */
    public static function description(array $draft): string
    {
        $headline = trim(strip_tags((string) ($draft['headline'] ?? '')));
        preg_match('~<p\b[^>]*>(.*?)</p>~is', $draft['body'] ?? '', $lead);
        $candidates = [$draft['meta_description'] ?? '', $draft['excerpt'] ?? '', $lead[1] ?? ''];
        // A long lead can still contain a complete second sentence that explains the event.
        foreach (EditorialStandards::sentences(strip_tags($lead[1] ?? '')) as $sentence) {
            if (mb_strlen($sentence) >= 100 && ! preg_match('/^(?:This|That|These|Those|It|Its)\b/i', $sentence)) {
                $candidates[] = $sentence;
            }
        }
        $fallback = null;
        foreach ($candidates as $raw) {
            $candidate = EditorialStandards::sentencesWithin((string) $raw, 160);
            if (mb_strlen($candidate) >= 45 && preg_match('/[.!?][”"’)]?$/u', $candidate)
                && ! preg_match('/\b(?:Gov|Sen|Rep|Dr|Mr|Mrs|Ms|Gen|Lt|Rev|Prof|St)\.$/i', $candidate)
                && ! EditorialStandards::excerptNeedsContext($candidate)
                && EditorialPipeline::safeMeta($candidate, $draft, null) !== null) {
                if (mb_strlen($candidate) >= 120) {
                    return $candidate;
                }
                $fallback ??= $candidate;
            }
        }

        return $fallback ?? (mb_strlen($headline) <= 160 ? $headline : '');
    }

    public static function keyword(Post $post): ?string
    {
        $title = (string) ($post->meta_title ?: $post->title);
        $body = (string) $post->body;
        $old = trim((string) $post->focus_keyword);
        preg_match('~<p\b[^>]*>(.*?)</p>~is', $body, $lead);
        if ($old !== '' && mb_stripos($title, $old) !== false && mb_stripos(strip_tags($lead[1] ?? ''), $old) !== false) {
            return $old;
        }

        $intro = strip_tags($lead[1] ?? '');
        $candidate = SeoBooster::pickKeyword($title, $body);
        if ($candidate && mb_stripos($title, $candidate) !== false && mb_stripos($intro, $candidate) !== false) {
            return $candidate;
        }
        // Prefer a named subject shared with the lead over an unrelated phrase in the headline.
        preg_match_all('~\b[A-Z][a-zA-Z]{2,}\b~u', $title, $names);
        $plain = strip_tags($body);
        $words = max(1, str_word_count($plain));
        foreach (array_diff($names[0], ['The', 'Why', 'How', 'Who', 'When', 'What', 'Where', 'New', 'After', 'Before']) as $name) {
            $term = '~\b' . preg_quote($name, '~') . '\b~u';
            $density = 100 * preg_match_all($term, $plain) / $words;
            if (preg_match($term, $intro) && $density >= 0.3 && $density <= 2.5) {
                return $name;
            }
        }

        return $candidate ?: SeoBooster::pickKeyword((string) $post->title, $body);
    }
}

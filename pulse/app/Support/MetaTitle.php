<?php

namespace App\Support;

/**
 * A search title within the 60-character limit, cut at a whole word (8 Dec 2026: "…Senate seat in 202",
 * "…Amid Foreclos", "…way to schoo" from a plain character cut). A dangling joining word or punctuation
 * is dropped too, so the title never ends on "in", "to", "and" or a comma.
 */
class MetaTitle
{
    private const DANGLING = ['a', 'an', 'the', 'and', 'or', 'but', 'of', 'in', 'on', 'at', 'to', 'for', 'from', 'with', 'by', 'as', 'amid', 'after', 'over', 'into', 'than', 'its', 'his', 'her', 'their', 'is', 'are', 'was', 'were', 'be'];

    public static function fit(string $title, int $limit = 60): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title));
        if (mb_strlen($title) <= $limit) {
            return $title;
        }
        $cut = mb_substr($title, 0, $limit + 1);
        $space = mb_strrpos($cut, ' ');
        $cut = $space !== false && $space > 0 ? mb_substr($cut, 0, $space) : mb_substr($title, 0, $limit);
        $words = explode(' ', rtrim($cut, " ,;:-–—|"));
        while (count($words) > 3 && in_array(mb_strtolower(rtrim(end($words), " ,;:-–—|")), self::DANGLING, true)) {
            array_pop($words);
        }

        return rtrim(implode(' ', $words), " ,;:-–—|");
    }
}

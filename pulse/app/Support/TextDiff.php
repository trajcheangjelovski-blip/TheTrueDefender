<?php

namespace App\Support;

/** Word-level diff of two texts as escaped HTML: removed words in <del>, added words in <ins>. */
final class TextDiff
{
    public static function html(string $before, string $after): string
    {
        $a = self::words($before);
        $b = self::words($after);
        // Trim the common head and tail first: corrections are local, so the LCS table stays small.
        $head = 0;
        while ($head < count($a) && $head < count($b) && $a[$head] === $b[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < count($a) - $head && $tail < count($b) - $head && $a[count($a) - 1 - $tail] === $b[count($b) - 1 - $tail]) {
            $tail++;
        }
        $midA = array_slice($a, $head, count($a) - $head - $tail);
        $midB = array_slice($b, $head, count($b) - $head - $tail);
        if (count($midA) * count($midB) > 400000) {   // too different to align: show both
            $ops = array_merge(array_map(fn ($w) => ['-', $w], $midA), array_map(fn ($w) => ['+', $w], $midB));
        } else {
            $ops = self::lcs($midA, $midB);
        }
        $out = e(implode('', array_slice($a, 0, $head)));
        foreach ($ops as [$op, $w]) {
            $out .= match ($op) {
                '-' => '<del style="background:#fee2e2;color:#991b1b">' . e($w) . '</del>',
                '+' => '<ins style="background:#dcfce7;color:#166534;text-decoration:none">' . e($w) . '</ins>',
                default => e($w),
            };
        }

        return $out . e(implode('', array_slice($a, count($a) - $tail)));
    }

    /** @return array<int,string> words with their following whitespace, tags removed */
    private static function words(string $s): array
    {
        $s = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '</h2>', '</li>'], "\n", $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        preg_match_all('/\S+\s*/u', $s, $m);

        return $m[0];
    }

    private static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $t = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $t[$i][$j] = $a[$i] === $b[$j] ? $t[$i + 1][$j + 1] + 1 : max($t[$i + 1][$j], $t[$i][$j + 1]);
            }
        }
        $ops = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = ['=', $a[$i]];
                $i++;
                $j++;
            } elseif ($t[$i + 1][$j] >= $t[$i][$j + 1]) {
                $ops[] = ['-', $a[$i++]];
            } else {
                $ops[] = ['+', $b[$j++]];
            }
        }
        while ($i < $n) {
            $ops[] = ['-', $a[$i++]];
        }
        while ($j < $m) {
            $ops[] = ['+', $b[$j++]];
        }

        return $ops;
    }
}

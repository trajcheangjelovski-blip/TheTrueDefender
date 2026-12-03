<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Setting;

/**
 * The section that goes first everywhere: its feeds are ingested first, its
 * drafts are researched and written first, and a ready story from it takes the
 * next open slot before other sections. Setting `priority_section` (category
 * slug, default "politics"; empty = no priority section).
 */
class SectionPriority
{
    public const BONUS = 10000;

    public static function slug(): ?string
    {
        $slug = trim((string) Setting::get('priority_section', 'politics'));

        return $slug !== '' ? $slug : null;
    }

    public static function categoryId(): ?int
    {
        static $cache = [];
        $slug = self::slug();
        if ($slug === null) {
            return null;
        }

        return $cache[$slug] ??= Category::where('slug', $slug)->value('id');
    }

    public static function bonus(?int $categoryId): int
    {
        $id = self::categoryId();

        return $id !== null && $categoryId === $id ? self::BONUS : 0;
    }
}

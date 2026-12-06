<?php

namespace Tests\Feature;

use App\Services\ImageService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The local AI cannot make images and an opinion column has no source articles, so a
 * column was published with no photo (6 Dec). It now gets its own copy of the photo of
 * the news story it responds to.
 */
class OpinionImageTest extends TestCase
{
    public function test_an_image_is_copied_to_its_own_file_with_variants(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(1600, 900);
        ob_start();
        imagejpeg($img);
        Storage::disk('public')->put('posts/original.jpg', ob_get_clean());

        $copy = app(ImageService::class)->copyOf('posts/original.jpg');

        $this->assertNotNull($copy);
        $this->assertNotSame('posts/original.jpg', $copy);
        Storage::disk('public')->assertExists($copy);
        Storage::disk('public')->assertExists(preg_replace('/\.jpg$/', '-hero.jpg', $copy));
        $this->assertNull(app(ImageService::class)->copyOf('posts/missing.jpg'));
        $this->assertNull(app(ImageService::class)->copyOf(null));
    }

    public function test_the_opinion_generator_falls_back_to_the_news_story_photo(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Console/Commands/OpinionsGenerate.php');

        $this->assertStringContainsString('$image ??= $images->copyOf($topic->featured_image);', $src);
        $this->assertStringContainsString("'featured_image']);", $src);
    }
}

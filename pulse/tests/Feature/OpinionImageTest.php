<?php

namespace Tests\Feature;

use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The local AI cannot make images and an opinion column has no source articles, so a
 * column was published with no photo (6 Dec). It now gets its own copy of the photo of
 * the news story it responds to.
 */
class OpinionImageTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_skip_takes_the_next_photo_from_the_source_articles(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(1600, 900);
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

        $fetcher = \Mockery::mock(\App\Services\ArticleFetcher::class);
        $fetcher->shouldReceive('extract')->andReturnUsing(fn ($url) => [
            'https://news.example/a' => ['image' => 'https://img.example/first.jpg'],
            'https://news.example/b' => ['image' => 'https://img.example/first.jpg'],   // same photo again: not "another" one
            'https://news.example/c' => ['image' => 'https://img.example/second.jpg'],
        ][$url]);
        $this->app->instance(\App\Services\ArticleFetcher::class, $fetcher);

        $post = new \App\Models\Post(['source_url' => 'https://news.example/a',
            'sources' => [['url' => 'https://news.example/b'], ['url' => 'https://news.example/c']]]);

        $this->assertNotNull(app(ImageService::class)->sourcePhoto($post, skip: 1));
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->url() === 'https://img.example/second.jpg');
        \Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => $r->url() === 'https://img.example/first.jpg');
    }

    public function test_the_opinion_generator_falls_back_to_the_news_story_photo(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Console/Commands/OpinionsGenerate.php');

        $this->assertStringContainsString('$images->sourcePhoto($topic, skip: 1)', $src);
        $this->assertStringContainsString('$image ??= $images->copyOf($topic->featured_image);', $src);
        $this->assertStringContainsString("'featured_image', 'source_url', 'sources']);", $src);
    }
}

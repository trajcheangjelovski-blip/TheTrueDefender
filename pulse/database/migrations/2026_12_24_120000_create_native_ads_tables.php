<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First-party native advertising (direct, not AdSense).
 *
 * A campaign owns many rotating creatives; each creative is a headline +
 * image + CTA that links to an external landing page with UTM tagging.
 * Per-placement impression/click counters live in native_ad_stats so the
 * admin can read CTR per creative AND per placement. Fully additive — this
 * touches nothing AdSense uses (ad_placements, settings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('native_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_enabled')->default(true);
            $table->string('destination_url');                 // landing page (creatives may override)
            $table->string('utm_source')->default('thetruedefender');
            $table->string('utm_medium')->default('native');
            $table->string('utm_campaign')->nullable();         // defaults to slug when blank
            $table->string('sponsor_label')->nullable();        // e.g. "Sponsored by TerraGuards"
            $table->timestamps();
        });

        Schema::create('native_creatives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('native_campaigns')->cascadeOnDelete();
            $table->string('label');                            // internal name / A-B id
            $table->string('headline');
            $table->string('description', 400)->nullable();
            $table->string('cta_label')->default('Find Out More');
            $table->string('image_path');                       // served from public/ (e.g. ads/terraguards/x.webp)
            $table->unsignedSmallInteger('image_width')->nullable();
            $table->unsignedSmallInteger('image_height')->nullable();
            $table->string('destination_url')->nullable();      // overrides campaign destination
            $table->string('utm_content')->nullable();          // defaults to a slug of label
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('weight')->default(1); // rotation weight (A/B)
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->timestamps();

            $table->index(['campaign_id', 'is_enabled']);
        });

        Schema::create('native_ad_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('creative_id')->constrained('native_creatives')->cascadeOnDelete();
            $table->string('placement');                        // e.g. home_below_slider, article_inline
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->timestamps();

            $table->unique(['creative_id', 'placement']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('native_ad_stats');
        Schema::dropIfExists('native_creatives');
        Schema::dropIfExists('native_campaigns');
    }
};

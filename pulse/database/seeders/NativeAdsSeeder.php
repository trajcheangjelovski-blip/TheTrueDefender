<?php

namespace Database\Seeders;

use App\Models\NativeCampaign;
use App\Models\NativeCreative;
use Illuminate\Database\Seeder;

/**
 * Seeds the first-party TerraGuards native-ad campaign and its 7 rotating
 * creatives. Idempotent (updateOrCreate) so it is safe to re-run on deploy.
 *
 * Every description below is sourced from the live officialterraguards.com
 * landing page — no medical claims, no cures, no guaranteed results, no
 * fabricated testimonials. Headlines are curiosity questions.
 */
class NativeAdsSeeder extends Seeder
{
    public function run(): void
    {
        $campaign = NativeCampaign::updateOrCreate(
            ['slug' => 'terraguards'],
            [
                'name' => 'TerraGuards',
                'is_enabled' => true,
                'destination_url' => 'https://officialterraguards.com',
                'utm_source' => 'thetruedefender',
                'utm_medium' => 'native',
                'utm_campaign' => 'terraguards',
                'sponsor_label' => 'Sponsored by TerraGuards',
            ],
        );

        // TerraGuards tracked short links (/go/<slug>) — the redirect handles
        // attribution and the landing section, so the ads point at them bare.
        $video = 'https://officialterraguards.com/go/thetruedefender';      // → the video
        $home = 'https://officialterraguards.com/go/thetruedefender-ad2';   // → the homepage

        // Emotional image → matched headline. Video CTAs use the video link.
        $creatives = [
            [
                'label' => 'awake-314',
                'headline' => 'Awake at 3:14 AM Again?',
                'description' => 'Discover an unusual approach to your nighttime routine.',
                'cta_label' => 'Watch the Video',
                'image_path' => 'ads/terraguards/awake-314.jpg',
                'destination_url' => $video,
            ],
            [
                'label' => '8-hours-exhausted',
                'headline' => '8 Hours in Bed and Still Exhausted?',
                'description' => 'Eight hours down and still running on empty? See the 3½-minute briefing.',
                'cta_label' => 'Watch the Video',
                'image_path' => 'ads/terraguards/face-in-hands.jpg',
                'destination_url' => $video,
            ],
            [
                'label' => 'tired-day-awake-night',
                'headline' => 'Tired All Day, Wide Awake at Night?',
                'description' => 'A tired body with a switched-on mind at night? Watch the short briefing.',
                'cta_label' => 'Watch the Video',
                'image_path' => 'ads/terraguards/hands-to-face.jpg',
                'destination_url' => $video,
            ],
            [
                'label' => 'over-40-sleep',
                'headline' => 'Over 40 and Struggling to Sleep?',
                'description' => 'Sleep changes after 40. See the quiet bedside device people are trying.',
                'cta_label' => 'Find Out More',
                'image_path' => 'ads/terraguards/awake-closeup.jpg',
                'destination_url' => $home,
            ],
            [
                'label' => 'unusual-device-nightstands',
                'headline' => 'What Is This Unusual Device Doing on Nightstands?',
                'description' => 'A small, silent 7.83 Hz instrument. No app, no sound — just plug it in.',
                'cta_label' => 'See How It Works',
                'image_path' => 'ads/terraguards/nightstand-top.webp',
                'destination_url' => $home,
            ],
            [
                'label' => 'why-783hz',
                'headline' => 'Why Is This Bedside Device Tuned to 7.83 Hz?',
                'description' => "7.83 Hz is the Earth's natural Schumann resonance. See how it works.",
                'cta_label' => 'See How It Works',
                'image_path' => 'ads/terraguards/coil-closeup.webp',
                'destination_url' => $home,
            ],
        ];

        foreach ($creatives as $i => $c) {
            NativeCreative::updateOrCreate(
                ['campaign_id' => $campaign->id, 'label' => $c['label']],
                array_merge([
                    'is_enabled' => true,
                    'weight' => 1,
                    'sort' => $i,
                    'utm_content' => $c['label'],
                    'destination_url' => null,
                ], $c),
            );
        }

        // Retire any creative not in the current set (e.g. an older variant) —
        // disabled, not deleted, so its stats survive and it can be re-enabled.
        $labels = array_column($creatives, 'label');
        NativeCreative::where('campaign_id', $campaign->id)
            ->whereNotIn('label', $labels)
            ->update(['is_enabled' => false]);
    }
}

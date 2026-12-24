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

        $creatives = [
            [
                'label' => 'awake-314',
                'headline' => 'Awake at 3:14 AM Again?',
                'description' => "A tired body with a switched-on mind at 3 AM. People are putting a small, silent 7.83 Hz device on their nightstands — here's why.",
                'cta_label' => 'See How It Works',
                'image_path' => 'ads/terraguards/briefing-poster.jpg',
            ],
            [
                'label' => '8-hours-exhausted',
                'headline' => '8 Hours in Bed and Still Exhausted?',
                'description' => "Eight hours in bed, yet you wake up feeling like you slept four. Meet TerraGuards — a silent bedside device tuned to Earth's natural 7.83 Hz rhythm.",
                'cta_label' => 'Discover More',
                'image_path' => 'ads/terraguards/nightstand.webp',
            ],
            [
                'label' => 'tired-day-awake-night',
                'headline' => 'Tired All Day, Wide Awake at Night?',
                'description' => "No app. No sound. Just a small instrument on your nightstand that recreates the Earth's natural 7.83 Hz rhythm modern homes block out.",
                'cta_label' => 'Find Out More',
                'image_path' => 'ads/terraguards/nightstand-top.webp',
            ],
            [
                'label' => 'over-40-sleep',
                'headline' => 'Over 40 and Struggling to Sleep?',
                'description' => "Sleep changes as we get older. TerraGuards is a silent 7.83 Hz bedside device — and every order includes a free \"Sleep After 40\" guide.",
                'cta_label' => 'Discover More',
                'image_path' => 'ads/terraguards/nightstand.webp',
            ],
            [
                'label' => 'why-783hz',
                'headline' => 'Why Is This Bedside Device Tuned to 7.83 Hz?',
                'description' => "7.83 Hz is the Earth's natural Schumann resonance. A planar copper coil recreates it as a real magnetic field — silent, with a live frequency display.",
                'cta_label' => 'See How It Works',
                'image_path' => 'ads/terraguards/coil-closeup.webp',
            ],
            [
                'label' => 'unusual-device-nightstands',
                'headline' => 'What Is This Unusual Device Doing on Nightstands?',
                'description' => "A small, silent instrument tuned to 7.83 Hz. No app, no Wi-Fi, no sound — it just plugs in with USB-C and runs all night.",
                'cta_label' => 'Find Out More',
                'image_path' => 'ads/terraguards/display-closeup.webp',
            ],
            [
                'label' => 'no-apps-no-sound',
                'headline' => 'No Apps. No Sound. What Does This Device Actually Do?',
                'description' => "No app, no Wi-Fi, 0 dB silent — with a physical field detector included so you can verify what it's doing yourself.",
                'cta_label' => 'Watch the Video',
                'image_path' => 'ads/terraguards/box-open.webp',
                'destination_url' => 'https://officialterraguards.com/#watch',
            ],
        ];

        foreach ($creatives as $i => $c) {
            NativeCreative::updateOrCreate(
                ['campaign_id' => $campaign->id, 'label' => $c['label']],
                array_merge($c, [
                    'is_enabled' => true,
                    'weight' => 1,
                    'sort' => $i,
                    'utm_content' => $c['label'],
                ]),
            );
        }
    }
}

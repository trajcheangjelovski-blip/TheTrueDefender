<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Support\FinalCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 7 Dec: #91 and #99 (trusted outlets) were researched, written and fact-checked "ready" - the pipeline assesses a
 * trusted outlet's story without holding it for missing extras - but FinalCheck re-assessed with the strict defaults
 * and held them at every promotion, after 5-7 AI calls each.
 */
class FinalCheckTrustedTest extends TestCase
{
    use RefreshDatabase;

    private function draftWith(array $extra): Post
    {
        $today = now()->toDateString();
        $package = $extra + [
            'event' => ['what' => 'Arrest', 'event_date' => $today],
            'latest_development' => ['date' => $today],
            'newsworthiness' => 'new_event',
            'packets' => [['packet' => 1, 'same_event' => true]],
            'needs_more_research' => true,
            'missing_evidence' => ['Identity of the deceased man.'],
        ];
        $post = new Post(['title' => 'T', 'source_url' => 'https://www.foxnews.com/a', 'status' => 'draft']);
        $post->forceFill(['research_package' => $package]);

        return $post;
    }

    public function test_the_final_check_uses_the_rules_the_pipeline_wrote_the_story_under(): void
    {
        $this->assertArrayNotHasKey('research', FinalCheck::failures($this->draftWith(['assessment_params' => ['min_keep' => 1, 'trusted' => true]])));
        $this->assertArrayHasKey('research', FinalCheck::failures($this->draftWith(['assessment_params' => ['min_keep' => 2, 'trusted' => false]])));
    }

    public function test_older_packages_follow_the_pipelines_stored_verdict(): void
    {
        $this->assertArrayNotHasKey('research', FinalCheck::failures($this->draftWith(['assessment' => ['hold' => null, 'reject' => null]])));
        $this->assertArrayHasKey('research', FinalCheck::failures($this->draftWith(['assessment' => ['hold' => 'Held.', 'reject' => null]])));
        $this->assertArrayHasKey('research', FinalCheck::failures($this->draftWith([])), 'no stored verdict: strict defaults as before');
    }
}

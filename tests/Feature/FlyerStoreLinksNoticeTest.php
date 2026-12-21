<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Family app flyer's scan codes need PARENT_APP_STORE_URL and
 * PARENT_APP_PLAY_URL. /parent-app now says which are missing, and
 * .env.example lists both (QA, Dec 2026).
 */
class FlyerStoreLinksNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_store_links_are_said_on_the_family_app_page(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'job_role' => 'Director']);

        config(['daycare.parent_app.app_store_url' => null, 'daycare.parent_app.play_store_url' => null]);
        $this->actingAs($owner)->get(route('parent-app.index'))->assertOk()
            ->assertSee('data-store-links-missing', false)
            ->assertSee('no store codes for App Store (PARENT_APP_STORE_URL) or Google Play (PARENT_APP_PLAY_URL)', false);

        config(['daycare.parent_app.app_store_url' => 'https://apps.apple.com/app/angelnest/id1']);
        $this->actingAs($owner)->get(route('parent-app.index'))
            ->assertSee('no code for Google Play (PARENT_APP_PLAY_URL)', false);

        config(['daycare.parent_app.play_store_url' => 'https://play.google.com/store/apps/details?id=x']);
        $this->actingAs($owner)->get(route('parent-app.index'))->assertDontSee('data-store-links-missing', false);

        $example = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString("PARENT_APP_STORE_URL=\n", $example);
        $this->assertStringContainsString("PARENT_APP_PLAY_URL=\n", $example);
    }
}

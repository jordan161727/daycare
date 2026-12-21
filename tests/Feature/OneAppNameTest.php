<?php

namespace Tests\Feature;

use App\Models\StaffDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 10: the app called itself Daycare Attendance on
 * sign-in, Daycare Management on the password pages and the dashboard,
 * AngelNest in the menu and the centre's name on the time clock; the sign-in
 * link said "Front door" and the clock "Front desk kiosk". Now one config
 * value (daycare.parent_app.name) names the app in every layout and <title>,
 * and the clock is the front door everywhere.
 */
class OneAppNameTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = ['Daycare Attendance', 'Daycare Management', 'DAYCARE MANAGEMENT', 'Daycare management'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['daycare.parent_app.name' => 'Nestly', 'app.name' => 'Laravel']);
    }

    public function test_signed_out_pages_take_the_name_from_one_config_value(): void
    {
        foreach ([route('login') => 'Sign in', route('password.request') => 'Forgot password'] as $url => $page) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame("{$page} · Nestly", $this->title($html), $url);
            $this->assertStringContainsString('>Nestly</p>', $html, $url);
            $this->assertNoOldName($html, $url);
        }
    }

    public function test_every_signed_in_page_title_ends_with_the_app_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);

        foreach (['dashboard', 'attendance.index', 'children.index', 'children.create', 'staff.index', 'messages.index', 'reports.index', 'holidays.index'] as $name) {
            $html = $this->actingAs($admin)->get(route($name))->assertOk()->getContent();
            $this->assertStringEndsWith(' · Nestly', $this->title($html), $name);
            $this->assertNoOldName($html, $name);
        }

        // The menu's wordmark is the same value.
        $this->actingAs($admin)->get(route('dashboard'))->assertSee('data-wordmark>Nestly', false);
    }

    public function test_the_kiosks_carry_the_same_name_and_the_clock_is_the_front_door(): void
    {
        $device = new StaffDevice(['name' => 'Front desk kiosk', 'location' => 'Lobby', 'kind' => StaffDevice::KIND_CLOCK, 'is_active' => true]);
        $device->token_hash = '';
        $device->save();
        $this->get(route('clock.kiosk', ['token' => $device->issueToken()]))->assertRedirect();

        $html = $this->get(route('clock.kiosk'))->assertOk()->getContent();
        $this->assertSame('Staff time clock · Nestly', $this->title($html));
        // The screen says Front door, as the sign-in link does; the name it
        // was paired under is only a hover.
        $this->assertMatchesRegularExpression('~title="Front desk kiosk"[^>]*data-kiosk-name>Front door</span>~', $html);
        $this->get(route('login'))->assertSee('Front door · clock in &amp; out', false);

        $this->assertSame('Check in · Nestly', $this->title($this->get(route('kiosk.index'))->getContent()));
    }

    public function test_the_parent_app_calls_it_the_front_door_kiosk_too(): void
    {
        $this->assertStringNotContainsString('front-desk kiosk', file_get_contents(app_path('Services/ParentDay.php')));
        $this->assertStringContainsString('at the front door kiosk', file_get_contents(app_path('Services/ParentDay.php')));
    }

    private function title(string $html): string
    {
        preg_match('~<title>\s*(.*?)\s*</title>~s', $html, $m);

        return html_entity_decode($m[1] ?? '');
    }

    private function assertNoOldName(string $html, string $where): void
    {
        foreach (self::OLD as $old) {
            $this->assertStringNotContainsString($old, $html, "{$where} still says {$old}");
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA B-21, Dec 2026: the floor is Safari / iPadOS 15.4, the first with
 * cascade layers; the build's fallbacks make 15.4–16.3 work. The screens that
 * run on iPads say so only on a browser below that, not on 15.4–16.3.
 */
class OldBrowserBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_ipad_screens_carry_the_banner_hidden_until_the_check_fails(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);

        $this->get(route('login'))->assertOk()->assertSee('data-old-browser-banner role="alert" hidden', false);

        foreach (['clock.kiosk', 'room.kiosk', 'kiosk.index', 'staff.kiosk', 'check-in.index'] as $name) {
            $response = $this->actingAs($admin)->get(route($name));
            if ($response->isRedirect()) {
                $response = $this->actingAs($admin)->followingRedirects()->get(route($name));
            }
            $html = $response->getContent();
            $this->assertStringContainsString('data-old-browser-banner role="alert" hidden', $html, $name);
            $this->assertStringContainsString('window.CSSLayerBlockRule', $html, $name);
            $this->assertStringContainsString('iPadOS / iOS 15.4 or later, Chrome 99+, Firefox 97+ or Safari 15.4+', $html, $name);
        }
    }

    public function test_the_banner_shows_only_where_cascade_layers_are_missing(): void
    {
        $node = (new Process(PHP_OS_FAMILY === 'Windows' ? ['where', 'node'] : ['which', 'node']));
        $node->run();
        if ($node->getExitCode() !== 0 || ! is_file(base_path('node_modules/jsdom/package.json'))) {
            $this->markTestSkipped('node and jsdom are needed.');
        }

        $banner = view('components.old-browser-banner')->render();
        $script = <<<'JS'
const { JSDOM } = require('jsdom');
const html = require('fs').readFileSync(0, 'utf8');
// iPadOS 15.4–16.3 has cascade layers but no oklch(): it must NOT see the banner.
const run = (layers, oklch) => {
    const dom = new JSDOM('<body>' + html + '</body>', { runScripts: 'outside-only' });
    const w = dom.window;
    if (layers) w.CSSLayerBlockRule = function CSSLayerBlockRule() {}; else delete w.CSSLayerBlockRule;
    w.CSS = { supports: () => oklch };
    w.eval(w.document.querySelector('script').textContent);
    return ! w.document.getElementById('old-browser-banner').hidden;
};
process.stdout.write(JSON.stringify({ iPadOS17: run(true, true), iPadOS15_4: run(true, false), iPadOS15_2: run(false, false) }));
JS;
        $process = new Process(['node', '-e', $script], base_path(), ['NODE_PATH' => base_path('node_modules')]);
        $process->setInput($banner)->setTimeout(60)->run();

        $this->assertSame(['iPadOS17' => false, 'iPadOS15_4' => false, 'iPadOS15_2' => true], json_decode($process->getOutput(), true), $process->getErrorOutput());
    }
}

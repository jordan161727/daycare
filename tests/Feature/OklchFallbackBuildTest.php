<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA B-21: Tailwind v4 writes its palette as oklch() theme variables, which
 * Safari / iPadOS before 16.4 cannot read — backgrounds, text and borders
 * lost their colour on older iPads. The build (vite-plugins/oklch-fallback.js)
 * now appends an @supports-not-oklch block giving every one an sRGB hex.
 * This checks the build that ships (public/build), so a build made without
 * the step is caught.
 */
class OklchFallbackBuildTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_shipped_css_gives_every_oklch_colour_a_fallback(): void
    {
        $manifest = json_decode((string) @file_get_contents(public_path('build/manifest.json')), true);
        if (! is_array($manifest)) {
            $this->markTestSkipped('No production build in public/build.');
        }

        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));

        $start = strrpos($css, '@supports not (color:oklch(0 0 0)){:root,:host{');
        $this->assertNotFalse($start, 'the fallback block is in the build — run npm run build');
        $block = substr($css, $start);

        preg_match_all('/(--[\w-]+):oklch\(/', substr($css, 0, $start), $vars);
        $this->assertNotEmpty($vars[1]);
        foreach (array_unique($vars[1]) as $name) {
            $this->assertMatchesRegularExpression('/'.preg_quote($name, '/').':#[0-9a-f]{6}([0-9a-f]{2})?[;}]/', $block, "$name has no fallback");
        }

        // The same sRGB colours Tailwind itself uses for its opacity fallbacks.
        $this->assertStringContainsString('--color-amber-50:#fffbeb', $block);
        $this->assertStringContainsString('--color-amber-200:#fee685', $block);
    }

    /** npm run check:legacy-css on the shipped build: nothing Safari 15.4 cannot draw. */
    public function test_the_shipped_css_passes_the_safari_15_check(): void
    {
        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('No production build in public/build.');
        }
        $node = new \Symfony\Component\Process\Process(PHP_OS_FAMILY === 'Windows' ? ['where', 'node'] : ['which', 'node']);
        $node->run();
        if ($node->getExitCode() !== 0 || ! is_file(base_path('node_modules/postcss/package.json'))) {
            $this->markTestSkipped('node and postcss are needed.');
        }

        $check = new \Symfony\Component\Process\Process(['node', 'scripts/check-legacy-css.mjs'], base_path());
        $check->setTimeout(120)->run();

        $this->assertSame(0, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());
        $this->assertStringContainsString('0 problem(s) for Safari 15.4', $check->getOutput());
    }

    public function test_the_four_kiosk_and_sign_in_screens_load_that_css_and_keep_the_banner(): void
    {
        foreach (['/login', '/clock'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/build\/assets\/app-[\w-]+\.css|resources\/css\/app\.css/', $html, "$uri loads the app CSS");
            $this->assertStringContainsString('old-browser-banner', $html, "$uri keeps the old-browser banner");
        }
    }
}

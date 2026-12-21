<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 8: on a 390px phone the balloons, stars and clouds of
 * the background drifted across names and buttons. They stay behind content
 * and can't be touched; on phones they are not drawn at all.
 */
class StickersOffPhonesTest extends TestCase
{
    private string $css;

    protected function setUp(): void
    {
        parent::setUp();
        $this->css = file_get_contents(resource_path('css/app.css'));
    }

    public function test_the_background_is_behind_content_and_cannot_be_touched(): void
    {
        $this->assertMatchesRegularExpression('~\.kids-bg \{[^}]*z-index: -1;[^}]*pointer-events: none;~', $this->css);
    }

    public function test_below_the_small_screen_breakpoint_the_floats_and_clouds_are_not_drawn(): void
    {
        $this->assertSame(1, preg_match('~@media \(max-width: (\d+(?:\.\d+)?)px\) \{\s*\.kids-bg-float,\s*\.kids-bg-cloud \{ display: none; \}\s*\}~', $this->css, $m),
            'a phone-width rule hides .kids-bg-float and .kids-bg-cloud');

        // A 390px phone is under it; the kiosk's tablet (768px and up) is not.
        $this->assertGreaterThanOrEqual(390, (float) $m[1]);
        $this->assertLessThan(768, (float) $m[1]);
    }

    public function test_the_rule_comes_after_the_reduced_motion_one_so_nothing_brings_them_back(): void
    {
        $phones = strpos($this->css, '.kids-bg-cloud { display: none; }');
        $motion = strpos($this->css, '.kids-bg-float { opacity: .35; bottom: auto;');

        $this->assertNotFalse($phones);
        $this->assertNotFalse($motion);
        $this->assertGreaterThan($motion, $phones);
    }
}

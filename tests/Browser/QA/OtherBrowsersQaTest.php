<?php

namespace Tests\Browser\QA;

use Tests\DuskTestCase;

/**
 * BR-04 / BR-05: the core flows (sign in, attendance sign in/out, add child,
 * kiosk PIN, DSS edit) in Firefox, and on Safari.
 *
 * Not written for Firefox yet: this machine has neither Firefox nor
 * geckodriver, so the flows could not be run even once, and a browser test
 * nobody has seen pass is not worth trusting. The test says what is missing.
 * Safari runs only on a Mac — see README, "Browser tests on Safari".
 */
class OtherBrowsersQaTest extends DuskTestCase
{
    public function test_BR04_BR05_core_flows_in_firefox(): void
    {
        $gecko = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where geckodriver 2>NUL' : 'command -v geckodriver 2>/dev/null'));

        if ($gecko === '') {
            $this->markTestSkipped('BR-04/BR-05: geckodriver is not installed (and no Firefox), so the Firefox flows cannot run here. Install Firefox and geckodriver, then ask for the Firefox flows to be written against it.');
        }

        $this->markTestIncomplete("BR-04/BR-05: geckodriver found at {$gecko}, but the Firefox flows have not been written yet — they were never run on this machine.");
    }

    public function test_BR04_BR05_core_flows_in_safari(): void
    {
        $this->markTestSkipped('BR-04/BR-05: Safari needs a Mac with safaridriver. See README, "Browser tests on Safari".');
    }
}

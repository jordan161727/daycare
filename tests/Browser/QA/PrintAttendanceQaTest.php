<?php

namespace Tests\Browser\QA;

use App\Models\User;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * DA-07: Director Attendance → Print attendance opens a landscape Letter
 * sheet; in print media the toolbar and menu are gone and the grid is there.
 * The PDF Chrome makes of it is saved to tests/Browser/output to look at.
 */
class PrintAttendanceQaTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_DA07_print_attendance_is_landscape_letter_with_toolbar_and_menu_hidden(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Dana Print']);
        ChildFactory::new()->inRoom('Toddler')->named('Ava', 'Printwell')->create();
        ChildFactory::new()->inRoom('Infant')->named('Ben', 'Printwell')->create();

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)->visit('/attendance')->waitFor('button[aria-haspopup="true"]');

            // The Print button opens its menu; "This week" opens the sheet in a new tab.
            $browser->script("[...document.querySelectorAll('button[aria-haspopup=\"true\"]')].find(b => b.textContent.trim().startsWith('Print')).click()");
            $browser->waitForText('This week');
            $before = $browser->driver->getWindowHandles();
            $browser->script("[...document.querySelectorAll('a')].find(a => a.textContent.trim().startsWith('This week')).click()");
            $browser->waitUsing(10, 200, fn () => count($browser->driver->getWindowHandles()) > count($before));
            $tab = array_values(array_diff($browser->driver->getWindowHandles(), $before))[0];
            $browser->driver->switchTo()->window($tab);
            $browser->waitFor('table.grid')->assertPathIs('/attendance/print');
            $browser->assertSee('Landscape · Letter');

            // The page rule: 11 × 8.5 inches, i.e. US Letter turned sideways.
            $pageSize = $browser->script(<<<'JS'
                for (const sheet of document.styleSheets) {
                    let rules; try { rules = sheet.cssRules; } catch (e) { continue; }
                    for (const r of rules) if (r instanceof CSSPageRule) return r.style.getPropertyValue('size');
                }
                return null;
            JS)[0];
            $this->assertSame('11in 8.5in', $pageSize);

            // Print media: toolbar hidden, no app menu, grid visible.
            $this->cdp($browser, 'Emulation.setEmulatedMedia', ['media' => 'print']);
            $state = $browser->script(<<<'JS'
                const shown = el => !! el && getComputedStyle(el).display !== 'none' && el.getBoundingClientRect().height > 0;
                return {
                    bar: shown(document.querySelector('.bar')),
                    menu: [...document.querySelectorAll('#app-sidebar, nav, [aria-haspopup]')].some(shown),
                    grid: shown(document.querySelector('table.grid')),
                    rows: document.querySelectorAll('table.grid tbody tr').length,
                    text: document.body.innerText,
                };
            JS)[0];
            $this->assertFalse($state['bar'], 'the toolbar prints');
            $this->assertFalse($state['menu'], 'a menu prints');
            $this->assertTrue($state['grid'], 'the grid does not print');
            $this->assertStringContainsString('Printwell', $state['text']);

            // The PDF Chrome makes of it: one Letter page, landscape (792 × 612 pt).
            $pdf = $this->cdp($browser, 'Page.printToPDF', ['preferCSSPageSize' => true, 'printBackground' => true]);
            $bytes = base64_decode($pdf['data']);
            $out = base_path('tests/Browser/output/DA-07-attendance-week.pdf');
            file_put_contents($out, $bytes);

            $this->assertStringStartsWith('%PDF', $bytes);
            $this->assertMatchesRegularExpression('#/MediaBox\s*\[\s*0 0 792 612\s*\]#', $bytes, 'not landscape Letter');
            $this->assertSame(1, preg_match_all('#/Type\s*/Page\b#', $bytes), 'a week should be one page');
        });
    }
}

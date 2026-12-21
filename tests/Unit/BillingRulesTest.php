<?php

namespace Tests\Unit;

use App\Models\BillingEntry;
use App\Models\Child;
use App\Models\ChildDocument;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The small rules behind the Billing and Documents cards, asked of the models
 * directly with nothing saved: what a child costs the family each week, how a
 * ledger line reads, and when a paper is on file, due or expired.
 */
class BillingRulesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ---- what a child costs the family each week ---- */

    public function test_dss_plus_share_costs_the_family_only_the_share(): void
    {
        $child = new Child(['pay_type' => 'dss_share', 'parent_share' => 25, 'weekly_tuition' => 265]);

        $this->assertSame(25.0, $child->familyWeekly());
    }

    public function test_private_pay_costs_the_family_the_full_tuition(): void
    {
        $this->assertSame(185.0, (new Child(['pay_type' => 'private', 'weekly_tuition' => 185]))->familyWeekly());
        $this->assertSame(0.0, (new Child(['pay_type' => 'private']))->familyWeekly(), 'no tuition set is nothing, not an error');
    }

    public function test_plain_dss_costs_the_family_nothing(): void
    {
        $this->assertSame(0.0, (new Child(['pay_type' => 'dss', 'parent_share' => 25, 'weekly_tuition' => 265]))->familyWeekly());
    }

    public function test_money_reads_as_the_billing_card_shows_it(): void
    {
        $this->assertSame('$25', Child::money(25));
        $this->assertSame('$391.50', Child::money(391.5));
        $this->assertNull(Child::money(null));
        $this->assertNull(Child::money(''));
    }

    /* ---- how a ledger line reads ---- */

    public function test_a_charge_reads_as_the_week_it_is_for(): void
    {
        $charge = new BillingEntry(['kind' => BillingEntry::CHARGE, 'amount' => 210, 'week_of' => '2026-11-16', 'note' => 'Mateo $25, Lucia $185']);

        // Who it was for stays out of the line (it shows on hover).
        $this->assertSame('Weekly charges · week of Nov 16', $charge->description());
        $this->assertFalse($charge->isPayment());
    }

    public function test_payments_read_by_how_they_were_paid(): void
    {
        $line = fn (string $method, ?string $note = null) => (new BillingEntry(['kind' => BillingEntry::PAYMENT, 'amount' => 210, 'method' => $method, 'note' => $note]))->description();

        $this->assertSame('Payment · Clover · card ending 4417', $line('Clover card', 'card ending 4417'));
        $this->assertSame('Payment · Clover · card', $line('Clover card'));
        $this->assertSame('Payment · Clover · cash', $line('Clover cash'));
        $this->assertSame('Payment · Check · #1043', $line('Check', '#1043'));
        $this->assertSame('Payment · Cash', $line('Cash'));
    }

    public function test_every_payment_method_the_form_offers_reads_cleanly(): void
    {
        foreach (BillingEntry::METHODS as $method) {
            $text = (new BillingEntry(['kind' => BillingEntry::PAYMENT, 'method' => $method]))->description();
            $this->assertStringStartsWith('Payment · ', $text);
            $this->assertStringNotContainsString('·  ·', $text);
            $this->assertStringEndsNotWith(' · ', $text);
        }
    }

    /* ---- when a paper is on file, due or expired ---- */

    public function test_a_paper_with_no_expiry_is_simply_on_file(): void
    {
        $this->assertSame(['On file', 'ok'], (new ChildDocument(['signed_on' => '2026-08-31']))->status());
    }

    public function test_a_paper_turns_due_sixty_days_out_and_expired_the_day_after(): void
    {
        $doc = new ChildDocument(['signed_on' => '2026-01-01', 'expires_on' => '2026-12-28']);
        $on = function (string $day) use ($doc) {
            Carbon::setTestNow($day.' 09:00');

            return $doc->status();
        };

        $this->assertSame(['Renews Dec 28', 'ok'], $on('2026-10-28'));
        $this->assertSame(['Expires Dec 28', 'warn'], $on('2026-10-29')); // 60 days out
        $this->assertSame(['Expires Dec 28', 'warn'], $on('2026-12-28')); // still good on its last day
        $this->assertSame(['Expired Dec 28', 'bad'], $on('2026-12-29'));
    }

    public function test_the_checklist_asks_for_the_papers_in_the_drafts_order(): void
    {
        $this->assertSame([
            'enrollment_packet', 'policy_agreement', 'medical_statement', 'immunization_record', 'allergy_care_plan',
            'handbook', 'child_profile', 'photo_consent', 'sunscreen_consent',
        ], array_keys(Child::DOCUMENT_KINDS));
    }
}

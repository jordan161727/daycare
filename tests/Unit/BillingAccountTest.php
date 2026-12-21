<?php

namespace Tests\Unit;

use App\Models\BillingAccount;
use App\Models\BillingEntry;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A family's billing account, asked directly rather than through the sheet:
 * account numbers, the weekly total, the Monday charge, the balance, and the
 * line the picker shows under a suggested account.
 */
class BillingAccountTest extends TestCase
{
    use RefreshDatabase;

    private function child(BillingAccount $account, string $first, array $attrs = []): Child
    {
        static $lan = 20000;

        return Child::create($attrs + [
            'lan' => (string) ++$lan, 'first_name' => $first, 'last_name' => 'Rivera', 'status' => 'Active',
            'classroom' => 'PreK', 'billing_account_id' => $account->id, 'pay_type' => 'private', 'weekly_tuition' => 100,
        ]);
    }

    public function test_numbers_start_at_the_first_number_and_count_up(): void
    {
        $this->assertSame((string) BillingAccount::FIRST_NUMBER, BillingAccount::nextNumber());

        $a = BillingAccount::open('  Rivera family  ');
        $b = BillingAccount::open();

        $this->assertSame((string) BillingAccount::FIRST_NUMBER, $a->number);
        $this->assertSame((string) (BillingAccount::FIRST_NUMBER + 1), $b->number);
        $this->assertSame((string) (BillingAccount::FIRST_NUMBER + 2), BillingAccount::nextNumber());
        $this->assertSame('Rivera family', $a->name, 'the name is trimmed');
        $this->assertNull($b->name);
    }

    public function test_an_unnamed_account_takes_its_name_from_the_first_child(): void
    {
        $account = BillingAccount::open();
        $this->assertSame('Family account', $account->label());

        $this->child($account, 'Lucia');
        $this->assertSame('Rivera family', $account->label());
    }

    public function test_the_weekly_total_counts_only_active_children(): void
    {
        $account = BillingAccount::open();
        $this->child($account, 'Mateo', ['pay_type' => 'dss_share', 'parent_share' => 25]);
        $this->child($account, 'Lucia', ['weekly_tuition' => 185]);
        $this->child($account, 'Sofia', ['status' => 'Inactive', 'weekly_tuition' => 150]); // withdrawn
        $this->child($account, 'Diego', ['pay_type' => 'dss']); // DSS pays for him

        $this->assertSame(210.0, $account->weeklyTotal());
        $this->assertSame(['Diego', 'Lucia', 'Mateo'], $account->billedChildren()->pluck('first_name')->all());
    }

    public function test_the_monday_charge_posts_once_and_names_the_children_paying(): void
    {
        $account = BillingAccount::open();
        $this->child($account, 'Mateo', ['pay_type' => 'dss_share', 'parent_share' => 25]);
        $this->child($account, 'Lucia', ['weekly_tuition' => 185]);

        // Any day of the week posts against that week's Monday.
        $charge = $account->postWeeklyCharge(Carbon::parse('2026-11-19'));
        $this->assertSame('2026-11-16', $charge->week_of->toDateString());
        $this->assertSame(210.0, (float) $charge->amount);
        $this->assertSame('Lucia $185, Mateo $25', $charge->note);

        $this->assertNull($account->postWeeklyCharge(Carbon::parse('2026-11-16')), 'not twice in a week');
        $this->assertNotNull($account->postWeeklyCharge(Carbon::parse('2026-11-23')));
        $this->assertSame(2, $account->entries()->count());
    }

    public function test_one_child_paying_needs_no_note_and_nothing_owed_posts_nothing(): void
    {
        $account = BillingAccount::open();
        $this->child($account, 'Lucia', ['weekly_tuition' => 185]);
        $this->child($account, 'Diego', ['pay_type' => 'dss']);
        $this->assertNull($account->postWeeklyCharge(Carbon::parse('2026-11-16'))->note);

        $free = BillingAccount::open();
        $this->child($free, 'Ana', ['pay_type' => 'dss']);
        $this->assertNull($free->postWeeklyCharge(Carbon::parse('2026-11-16')));
        $this->assertSame(0, $free->entries()->count());
    }

    public function test_the_balance_is_charges_less_payments_and_can_go_to_credit(): void
    {
        $account = BillingAccount::open();
        $this->assertSame(0.0, $account->balance());
        $this->assertNull($account->lastPayment());

        $account->entries()->create(['kind' => BillingEntry::CHARGE, 'amount' => 210, 'posted_on' => '2026-11-09', 'week_of' => '2026-11-09']);
        $account->entries()->create(['kind' => BillingEntry::CHARGE, 'amount' => 210, 'posted_on' => '2026-11-16', 'week_of' => '2026-11-16']);
        $account->entries()->create(['kind' => BillingEntry::PAYMENT, 'amount' => 200, 'posted_on' => '2026-11-13', 'method' => 'Clover cash']);
        $this->assertSame(220.0, $account->balance());

        $last = $account->entries()->create(['kind' => BillingEntry::PAYMENT, 'amount' => 230.5, 'posted_on' => '2026-11-18', 'method' => 'Clover card']);
        $this->assertSame(-10.5, $account->balance(), 'paid ahead is credit');
        $this->assertTrue($account->lastPayment()->is($last));
    }

    public function test_the_suggestion_names_who_pays_and_never_a_restricted_person(): void
    {
        $account = BillingAccount::open();
        $lucia = $this->child($account, 'Lucia');
        $this->assertSame('Lucia Rivera is on it', $account->suggestionLine());

        $mateo = $this->child($account, 'Mateo');
        $this->assertSame('Lucia Rivera and Mateo Rivera are on it', $account->suggestionLine());

        $luis = Person::create(['name' => 'Luis Rivera']);
        ChildPerson::create(['child_id' => $lucia->id, 'person_id' => $luis->id, 'relationship' => 'Father', 'pays_fees' => true, 'restriction' => 'Court order']);
        $this->assertSame([], $account->payers()->all(), 'a barred person is never the payer');

        $ana = Person::create(['name' => 'Ana Rivera']);
        ChildPerson::create(['child_id' => $mateo->id, 'person_id' => $ana->id, 'relationship' => 'Mother', 'pays_fees' => true]);
        $this->assertSame(['Ana Rivera'], $account->payers()->all());
        $this->assertSame('Ana Rivera already pays for Lucia Rivera and Mateo Rivera', $account->suggestionLine());
    }
}

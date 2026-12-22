<?php

namespace Tests\Feature;

use App\Models\BillingAccount;
use App\Models\BillingEntry;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The family billing account's ledger: a charge each Monday for what the
 * family owes, the payments the office types in, and the sheet that shows it.
 */
class BillingLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private BillingAccount $account;

    private Child $mateo;

    private Child $lucia;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 10:00'); // a Wednesday
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->account = BillingAccount::open('Rivera family');
        $this->mateo = Child::create([
            'lan' => '10130', 'first_name' => 'Mateo', 'last_name' => 'Rivera', 'status' => 'Active', 'classroom' => 'Toddler',
            'billing_account_id' => $this->account->id, 'pay_type' => 'dss_share', 'parent_share' => 25, 'dss_case_no' => 'AB1234',
        ]);
        $this->lucia = Child::create([
            'lan' => '10131', 'first_name' => 'Lucia', 'last_name' => 'Rivera', 'status' => 'Active', 'classroom' => 'School Age',
            'billing_account_id' => $this->account->id, 'pay_type' => 'private', 'weekly_tuition' => 185,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_what_each_child_costs_the_family_each_week(): void
    {
        $dss = Child::create(['lan' => '10132', 'first_name' => 'Ivy', 'last_name' => 'Rivera', 'status' => 'Active', 'pay_type' => 'dss', 'parent_share' => 40, 'weekly_tuition' => 300, 'billing_account_id' => $this->account->id]);
        $gone = Child::create(['lan' => '10133', 'first_name' => 'Noah', 'last_name' => 'Rivera', 'status' => 'Inactive', 'pay_type' => 'private', 'weekly_tuition' => 300, 'billing_account_id' => $this->account->id]);

        $this->assertSame(25.0, $this->mateo->familyWeekly());
        $this->assertSame(185.0, $this->lucia->familyWeekly());
        $this->assertSame(0.0, $dss->familyWeekly()); // plain DSS: DSS pays, not the family
        $this->assertSame(300.0, $gone->familyWeekly());
        $this->assertSame(210.0, $this->account->weeklyTotal()); // the withdrawn child is not billed
    }

    public function test_the_monday_charge_posts_once_per_week(): void
    {
        $this->artisan('billing:post-weekly-charges')->expectsOutputToContain('1 charge posted for the week of Nov 16, 2026 ($210.00)')->assertSuccessful();
        $this->artisan('billing:post-weekly-charges')->expectsOutputToContain('0 charges posted')->assertSuccessful();

        $charge = $this->account->entries()->sole();
        $this->assertSame(BillingEntry::CHARGE, $charge->kind);
        $this->assertSame('210.00', $charge->amount);
        $this->assertSame('2026-11-16', $charge->week_of->toDateString());
        $this->assertSame('Weekly charges · week of Nov 16', $charge->description());
        $this->assertSame('Lucia $185, Mateo $25', $charge->note); // shown on hover

        // The next week is its own charge.
        $this->artisan('billing:post-weekly-charges', ['--week' => '2026-11-23'])->assertSuccessful();
        $this->assertSame(420.0, $this->account->balance());
    }

    public function test_an_account_that_owes_nothing_gets_no_charge(): void
    {
        $this->mateo->update(['pay_type' => 'dss']);
        $this->lucia->update(['status' => 'Inactive']);

        $this->assertNull($this->account->postWeeklyCharge(now()));
        $this->assertSame(0, BillingEntry::count());
    }

    public function test_the_charge_runs_on_monday_mornings(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'billing:post-weekly-charges'));

        $this->assertNotNull($event);
        $this->assertSame('20 0 * * 1', $event->expression);
    }

    public function test_the_office_records_a_payment_and_the_balance_follows(): void
    {
        $this->account->postWeeklyCharge(now());

        $this->actingAs($this->admin)->post(route('children.payments.store', $this->mateo), [
            'amount' => '200', 'paid_on' => '2026-11-17', 'method' => 'Clover card', 'note' => 'card ending 4417',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Payment of $200 recorded on account 200001.')->assertSessionHas('billing_sheet', true);

        $this->assertSame(10.0, $this->account->balance());
        $last = $this->account->lastPayment();
        $this->assertSame('200.00', $last->amount);
        $this->assertSame('Payment · Clover · card ending 4417', $last->description());
        $this->assertSame($this->admin->id, $last->created_by);
    }

    public function test_a_payment_must_be_real_money_on_a_real_day(): void
    {
        $post = fn (array $data) => $this->actingAs($this->admin)->post(route('children.payments.store', $this->mateo), $data + ['amount' => '10', 'paid_on' => '2026-11-18', 'method' => 'Cash']);

        $post(['amount' => '0'])->assertSessionHasErrors('amount')->assertSessionHasInput('_sheet', 1);
        $post(['amount' => 'lots'])->assertSessionHasErrors('amount');
        $post(['paid_on' => '2026-11-19'])->assertSessionHasErrors('paid_on');
        $post(['method' => 'Bitcoin'])->assertSessionHasErrors('method');
        $this->assertSame(0, BillingEntry::count());
    }

    public function test_payments_are_the_offices_and_need_an_account(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);
        $this->actingAs($teacher)->post(route('children.payments.store', $this->mateo), ['amount' => '10', 'paid_on' => '2026-11-18', 'method' => 'Cash'])->assertForbidden();

        $loner = Child::create(['lan' => '10140', 'first_name' => 'Solo', 'last_name' => 'Kid', 'status' => 'Active']);
        $this->actingAs($this->admin)->post(route('children.payments.store', $loner), ['amount' => '10', 'paid_on' => '2026-11-18', 'method' => 'Cash'])->assertNotFound();

        $this->assertSame(0, BillingEntry::count());
    }

    public function test_a_mistaken_payment_can_be_removed_but_charges_stay(): void
    {
        $charge = $this->account->postWeeklyCharge(now());
        $payment = $this->account->entries()->create(['kind' => BillingEntry::PAYMENT, 'amount' => 50, 'posted_on' => '2026-11-18', 'method' => 'Cash']);

        $this->actingAs($this->admin)->delete(route('children.payments.destroy', [$this->mateo, $charge]))->assertNotFound();

        $other = BillingAccount::open();
        $stranger = Child::create(['lan' => '10141', 'first_name' => 'Other', 'last_name' => 'Kid', 'status' => 'Active', 'billing_account_id' => $other->id]);
        $this->actingAs($this->admin)->delete(route('children.payments.destroy', [$stranger, $payment]))->assertNotFound();

        $this->actingAs($this->admin)->delete(route('children.payments.destroy', [$this->mateo, $payment]))->assertSessionHas('success', 'Payment of $50 removed.');
        $this->assertModelMissing($payment);
        $this->assertModelExists($charge);
    }

    public function test_the_account_sheet_shows_the_family_and_the_ledger(): void
    {
        $ana = Person::create(['name' => 'Ana Rivera', 'cell' => '+17165550134', 'email' => 'ana@example.com']);
        ChildPerson::create(['child_id' => $this->mateo->id, 'person_id' => $ana->id, 'relationship' => 'Mother', 'is_guardian' => true, 'pays_fees' => true]);
        $this->account->postWeeklyCharge(now());
        $this->account->entries()->create(['kind' => BillingEntry::PAYMENT, 'amount' => 200, 'posted_on' => '2026-11-17', 'method' => 'Clover card', 'note' => 'card ending 4417']);

        $this->actingAs($this->admin)->get(route('children.show', $this->mateo))->assertOk()
            ->assertSee('data-account-balance', false)->assertSee('$10 owed')
            ->assertSee('data-open-account', false)
            ->assertSee('data-account-sheet', false)
            ->assertSee('On the Clover terminal, type <b>200001</b> with the payment.', false)
            ->assertSeeInOrder(['Balance', '$10', 'owed', 'Each week', '$210', 'all children', 'Last payment', '$200', 'Nov 17, 2026'])
            ->assertSeeInOrder(['Lucia Rivera', '10131', 'School Age', 'Private pay', '$185'])
            ->assertSeeInOrder(['Mateo Rivera', '· this child', '10130', 'Toddler', 'DSS + parent share', '$25'])
            ->assertSeeInOrder(['Total each week', '$210'])
            ->assertSee('DSS pays its part per child, by case number.')
            ->assertSeeText('Ana Rivera · statements to ana@example.com')
            ->assertSeeInOrder(['Nov 17, 2026', 'Payment · Clover · card ending 4417', '−$200', 'Nov 16, 2026', 'Weekly charges · week of Nov 16', '$210'])
            ->assertSee('sheet: false', false);
    }

    public function test_the_sheet_reopens_after_a_payment_and_teachers_never_see_it(): void
    {
        $this->actingAs($this->admin)->post(route('children.payments.store', $this->mateo), ['amount' => '25', 'paid_on' => '2026-11-18', 'method' => 'Cash']);
        $this->actingAs($this->admin)->get(route('children.show', $this->mateo))->assertSee('sheet: true', false)->assertSee('$25 credit');

        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);
        $this->actingAs($teacher)->get(route('children.show', $this->mateo))->assertOk()
            ->assertDontSee('data-account-sheet', false)->assertDontSee('Record payment');
    }

    public function test_payments_read_as_the_sheet_has_them(): void
    {
        $line = fn (string $method, ?string $note) => (new BillingEntry(['kind' => BillingEntry::PAYMENT, 'method' => $method, 'note' => $note]))->description();

        $this->assertSame('Payment · Clover · card ending 4417', $line('Clover card', 'card ending 4417'));
        $this->assertSame('Payment · Clover · card', $line('Clover card', null));
        $this->assertSame('Payment · Clover · cash', $line('Clover cash', null));
        $this->assertSame('Payment · Check · #1022', $line('Check', '#1022'));
        $this->assertSame('Payment · Cash', $line('Cash', null));
    }

    public function test_the_sample_family_comes_and_goes_without_touching_anything_else(): void
    {
        $this->artisan('demo:billing', ['--force' => true])->expectsOutputToContain('$10 owed')->assertSuccessful();

        $mateo = Child::where('first_name', 'Mateo')->where('description', \App\Console\Commands\BillingDemoData::MARKER)->sole();
        $account = $mateo->billingAccount;
        $this->assertSame('Rivera family', $account->label());
        $this->assertSame(['Lucia', 'Mateo'], $account->children()->orderBy('first_name')->pluck('first_name')->all());
        $this->assertSame(10.0, $account->balance());
        $this->assertSame(210.0, $account->weeklyTotal());
        $this->assertSame(['Ana Rivera'], $account->payers()->all());
        $this->assertSame((int) $this->lucia->lan + 1, (int) $mateo->lan); // after every LAN in use
        $this->assertSame('allergy', $mateo->alertList()[0]['type']);

        $this->actingAs($this->admin)->get(route('children.show', $mateo))->assertOk()
            ->assertSee('$10 owed')->assertSee('Luis Rivera: no pick-up')->assertSee('Allergy: Peanuts · Severe');

        // Running it twice adds nothing; --undo takes away only what it wrote.
        $this->artisan('demo:billing', ['--force' => true])->expectsOutputToContain('already there')->assertSuccessful();
        $this->artisan('demo:billing', ['--undo' => true])->assertSuccessful();

        $this->assertSame(0, Child::where('description', \App\Console\Commands\BillingDemoData::MARKER)->count());
        $this->assertModelMissing($account);
        $this->assertSame(0, Person::whereIn('name', ['Ana Rivera', 'Luis Rivera'])->count());
        $this->assertModelExists($this->mateo);
        $this->assertModelExists($this->account);
    }

    public function test_the_sample_family_fills_in_mateos_record_as_the_draft_has_it(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'PreK', 'must_change_password' => false]);
        $this->artisan('demo:family', ['--force' => true])->assertSuccessful();
        $mateo = Child::where('first_name', 'Mateo')->where('description', \App\Console\Commands\BillingDemoData::MARKER)->sole();

        // Five papers on file; the medical statement and immunizations are still to come.
        $this->assertEqualsCanonicalizing(['enrollment_packet', 'policy_agreement', 'allergy_care_plan', 'handbook', 'child_profile'], $mateo->documents()->pluck('kind')->all());
        // Nov 2–17: twelve weekdays, in on eleven, off sick on the 3rd.
        $this->assertSame(11, $mateo->attendances()->count());
        $this->assertFalse($mateo->attendances()->whereDate('attendance_date', '2026-11-03')->exists());
        $this->assertSame(3, $mateo->statusChanges()->count());

        $html = $this->actingAs($this->admin)->get(route('children.show', $mateo))->assertOk()
            ->assertSeeInOrder(['data-document="medical_statement"', 'Missing'], false)
            ->assertSee('Expires Sep 2, 2027')
            ->assertSee('Subsidy authorization ends Mar 31, 2027.')
            ->assertSee('Photo consent signed (amendment)')
            ->assertSee('Great day. Shared his cards at circle time.')
            // Escaped as the page writes it: a name such as O'Keefe arrives as O&#039;Keefe.
            ->assertSee($teacher->name.' · Teacher · Nov 17,')
            ->assertSee('data-note-filter="Health">Health 1</button>', false)
            ->assertSee('data-note-filter="Office">Office 1</button>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/class="cr-cd absent" title="Tue Nov 3/', $html);
        $this->assertMatchesRegularExpression('/data-attendance-stats.*?11.*?1/s', $html);
    }
}

<?php

use App\Actions\Enrollment\ManageClassEnrollments;
use App\Actions\Finance\AddFeeToBills;
use App\Actions\Finance\GenerateBills;
use App\Actions\Finance\ManageScholarshipAwards;
use App\Enums\Role;
use App\Enums\ScholarshipType;
use App\Models\Bill;
use App\Models\ClassGroup;
use App\Models\FeeRate;
use App\Models\FeeType;
use App\Models\Scholarship;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use App\Support\ActiveRole;
use App\Support\BillFees;
use Livewire\Livewire;

/*
 * after-deploy D65: a scholarship covers every fee or only chosen fee types.
 */

beforeEach(function () {
    $this->semester = Semester::factory()->active()->create();
    $this->class = ClassGroup::factory()->create();
    $yearId = $this->semester->academic_year_id;

    $this->spp = FeeType::factory()->create(['name' => 'SPP']);
    $this->syahriah = FeeType::factory()->create(['name' => 'Syahriah']);
    FeeRate::create(['fee_type_id' => $this->spp->id, 'academic_year_id' => $yearId, 'amount' => 1_000_000]);
    FeeRate::create(['fee_type_id' => $this->syahriah->id, 'academic_year_id' => $yearId, 'amount' => 600_000]);

    $this->student = Student::factory()->create();
    app(ManageClassEnrollments::class)->enroll($this->semester, $this->class, [$this->student->id]);
    $this->approver = User::factory()->withRole(Role::AdminPayment)->create();
});

function scopedScholarship(object $test, ScholarshipType $type, int $value, array $feeTypes = []): Scholarship
{
    $scholarship = Scholarship::create([
        'academic_year_id' => $test->semester->academic_year_id, 'name' => 'Beasiswa '.$type->value.' '.$value,
        'funding_source' => 'Yayasan', 'type' => $type, 'value' => $value,
    ]);
    $scholarship->feeTypes()->sync(collect($feeTypes)->pluck('id')->all());

    return $scholarship;
}

function scopedAward(object $test, Scholarship $scholarship): void
{
    app(ManageScholarshipAwards::class)->award($scholarship, $test->student, $test->semester, $test->approver);
}

function scopedBill(object $test): Bill
{
    return Bill::query()->where('student_id', $test->student->id)->sole();
}

/**
 * @return array<string, int> fee name => due after discounts
 */
function scopedDue(Bill $bill): array
{
    return BillFees::of($bill->fresh())->mapWithKeys(fn (array $fee) => [$fee['line']->description => $fee['due']])->all();
}

test('a percentage on chosen fees discounts only those fees', function () {
    scopedAward($this, scopedScholarship($this, ScholarshipType::Percent, 50, [$this->spp]));
    app(GenerateBills::class)->handle($this->semester);

    $bill = scopedBill($this);
    $line = $bill->lines()->where('amount', '<', 0)->sole();

    expect($bill->net_amount)->toBe(1_100_000)
        ->and($line->amount)->toBe(-500_000)
        ->and($line->covers)->toBe([$this->spp->id])
        ->and($line->description)->toContain('(SPP)')
        ->and(scopedDue($bill))->toBe(['SPP' => 500_000, 'Syahriah' => 600_000]);
});

test('a fixed amount is shared over the chosen fees; a fee the bill lacks gives nothing', function () {
    scopedAward($this, scopedScholarship($this, ScholarshipType::Fixed, 320_000, [$this->spp, $this->syahriah]));
    $pendaftaran = FeeType::factory()->create(['name' => 'Pendaftaran']);
    scopedAward($this, scopedScholarship($this, ScholarshipType::Fixed, 100_000, [$pendaftaran]));
    app(GenerateBills::class)->handle($this->semester);

    $bill = scopedBill($this);

    expect($bill->net_amount)->toBe(1_280_000)
        ->and($bill->lines()->where('amount', '<', 0)->count())->toBe(1)
        // 320,000 over 1,000,000 and 600,000: 200,000 and 120,000.
        ->and(scopedDue($bill))->toBe(['SPP' => 800_000, 'Syahriah' => 480_000]);
});

test('awarding onto an existing bill: full on one fee, and a second scholarship on it has nothing left', function () {
    app(GenerateBills::class)->handle($this->semester);
    scopedAward($this, scopedScholarship($this, ScholarshipType::Full, 0, [$this->syahriah]));
    scopedAward($this, scopedScholarship($this, ScholarshipType::Percent, 50, [$this->syahriah]));

    $bill = scopedBill($this)->fresh();

    expect($bill->net_amount)->toBe(1_000_000)
        ->and($bill->lines()->where('amount', '<', 0)->count())->toBe(1)
        ->and(scopedDue($bill))->toBe(['SPP' => 1_000_000, 'Syahriah' => 0]);
});

test('a scholarship for every fee still works as before', function () {
    scopedAward($this, scopedScholarship($this, ScholarshipType::Percent, 25));
    app(GenerateBills::class)->handle($this->semester);

    $bill = scopedBill($this);

    expect($bill->net_amount)->toBe(1_200_000)
        ->and($bill->lines()->where('amount', '<', 0)->sole()->covers)->toBeNull()
        ->and(scopedDue($bill))->toBe(['SPP' => 750_000, 'Syahriah' => 450_000]);
});

test('a fee added later is discounted only when the scholarship covers it', function () {
    scopedAward($this, scopedScholarship($this, ScholarshipType::Percent, 50, [$this->spp]));
    app(GenerateBills::class)->handle($this->semester);
    $yearId = $this->semester->academic_year_id;

    $kitab = FeeType::factory()->create(['name' => 'Uang Kitab']);
    FeeRate::create(['fee_type_id' => $kitab->id, 'academic_year_id' => $yearId, 'amount' => 200_000]);
    app(AddFeeToBills::class)->handle($kitab, $this->semester, $this->approver);

    expect(scopedBill($this)->fresh()->net_amount)->toBe(1_300_000);
});

test('changing the scholarship later does not move discounts already on bills', function () {
    $scholarship = scopedScholarship($this, ScholarshipType::Percent, 50, [$this->spp]);
    scopedAward($this, $scholarship);
    app(GenerateBills::class)->handle($this->semester);

    $scholarship->feeTypes()->sync([$this->syahriah->id]);

    expect(scopedDue(scopedBill($this)))->toBe(['SPP' => 500_000, 'Syahriah' => 600_000]);
});

test('the scholarship page sets the fees a scholarship covers', function () {
    $this->actingAs($this->approver);
    ActiveRole::set(Role::AdminPayment);

    Livewire::test('pages::finance.scholarships')
        ->call('create')
        ->set('name', 'Beasiswa Tahfidz')
        ->set('fundingSource', 'Yayasan')
        ->set('type', 'percent')
        ->set('value', 50)
        ->set('coverage', 'selected')
        ->call('save')
        ->assertHasErrors('feeTypeIds')
        ->set('feeTypeIds', [(string) $this->spp->id])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Covers SPP', false);

    $scholarship = Scholarship::query()->where('name', 'Beasiswa Tahfidz')->sole();
    expect($scholarship->covers())->toBe([$this->spp->id]);

    // Back to every fee.
    Livewire::test('pages::finance.scholarships')
        ->call('edit', $scholarship->id)
        ->assertSet('coverage', 'selected')
        ->set('coverage', 'all')
        ->call('save')
        ->assertHasNoErrors();

    expect($scholarship->fresh()->covers())->toBeNull();
});

test('the API saves and lists the fees a scholarship covers', function () {
    $api = fn () => $this->withToken($this->approver->createToken('Test')->plainTextToken)->withHeader('X-Role', Role::AdminPayment->value);
    $year = $this->semester->academic_year_id;

    $id = $api()->postJson('/api/v1/finance/scholarships', [
        'academic_year_id' => $year, 'name' => 'Beasiswa SPP', 'funding_source' => 'Yayasan', 'type' => 'percent', 'value' => 50,
        'fee_type_ids' => [$this->spp->id],
    ])->assertOk()->json('data.id');

    $api()->getJson("/api/v1/finance/scholarships?year={$year}")->assertOk()
        ->assertJsonPath('data.scholarships.0.fee_type_ids', [$this->spp->id])
        ->assertJsonPath('data.scholarships.0.covers_label', 'SPP');

    // Left out: kept. Empty: every fee.
    $api()->postJson('/api/v1/finance/scholarships', ['id' => $id, 'academic_year_id' => $year, 'name' => 'Beasiswa SPP', 'funding_source' => 'Yayasan', 'type' => 'percent', 'value' => 60])->assertOk();
    expect(Scholarship::query()->findOrFail($id)->load('feeTypes')->covers())->toBe([$this->spp->id]);

    $api()->postJson('/api/v1/finance/scholarships', ['id' => $id, 'academic_year_id' => $year, 'name' => 'Beasiswa SPP', 'funding_source' => 'Yayasan', 'type' => 'percent', 'value' => 60, 'fee_type_ids' => []])->assertOk();
    expect(Scholarship::query()->findOrFail($id)->load('feeTypes')->covers())->toBeNull();
});

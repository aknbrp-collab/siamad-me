<?php

use App\Actions\Enrollment\ManageClassEnrollments;
use App\Actions\Finance\AddFeeToBills;
use App\Actions\Finance\GenerateBills;
use App\Actions\Finance\ManageScholarshipAwards;
use App\Actions\Finance\RecordPayment;
use App\Actions\Finance\ReviewPayments;
use App\Enums\BillStatus;
use App\Enums\PaymentSource;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\ScholarshipType;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\ClassGroup;
use App\Models\FeeRate;
use App\Models\FeeType;
use App\Models\Scholarship;
use App\Models\ScholarshipAward;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use App\Support\ActiveRole;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * after-deploy D66–D67: cancelling an award, with a reason, keeps it on record and takes its discount off the bill.
 */

beforeEach(function () {
    $this->semester = Semester::factory()->active()->create();
    $class = ClassGroup::factory()->create();
    $this->spp = FeeType::factory()->create(['name' => 'SPP']);
    FeeRate::create(['fee_type_id' => $this->spp->id, 'academic_year_id' => $this->semester->academic_year_id, 'amount' => 1_000_000]);

    $this->student = Student::factory()->create();
    app(ManageClassEnrollments::class)->enroll($this->semester, $class, [$this->student->id]);
    $this->cashier = User::factory()->withRole(Role::AdminPayment)->create();
    $this->manage = app(ManageScholarshipAwards::class);

    $this->scholarship = Scholarship::create([
        'academic_year_id' => $this->semester->academic_year_id, 'name' => 'Beasiswa Tahfidz', 'funding_source' => 'Yayasan',
        'type' => ScholarshipType::Percent, 'value' => 50, 'quota' => 1,
    ]);
});

function cancelBill(object $test): Bill
{
    return Bill::query()->where('student_id', $test->student->id)->sole();
}

test('cancelling needs a reason, keeps the award on record and takes every discount line off the bill', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    app(GenerateBills::class)->handle($this->semester);

    // A fee added later gives the award a second discount line.
    $kitab = FeeType::factory()->create(['name' => 'Uang Kitab']);
    FeeRate::create(['fee_type_id' => $kitab->id, 'academic_year_id' => $this->semester->academic_year_id, 'amount' => 200_000]);
    app(AddFeeToBills::class)->handle($kitab, $this->semester, $this->cashier);
    expect(cancelBill($this)->net_amount)->toBe(600_000)
        ->and($award->fresh()->load('billLines.bill')->discount())->toBe(600_000);

    expect(fn () => $this->manage->cancel($award, $this->cashier, ' '))->toThrow(ValidationException::class);

    $this->manage->cancel($award, $this->cashier, 'Hafalan tidak memenuhi target');

    $award->refresh();
    expect(cancelBill($this)->net_amount)->toBe(1_200_000)
        ->and($award->isCancelled())->toBeTrue()
        ->and($award->cancel_reason)->toBe('Hafalan tidak memenuhi target')
        ->and($award->cancelled_by)->toBe($this->cashier->id)
        ->and($award->billLines()->count())->toBe(0)
        ->and(AuditLog::query()->where('auditable_type', $award->getMorphClass())->where('auditable_id', $award->id)->where('event', 'updated')->exists())->toBeTrue()
        ->and($this->student->user->notifications()->get()->pluck('data.title')->contains(fn ($title) => str_contains($title, 'Beasiswa Tahfidz')))->toBeTrue();

    expect(fn () => $this->manage->cancel($award, $this->cashier, 'Lagi'))->toThrow(ValidationException::class, 'already cancelled');
});

test('a paid bill owes again after a cancellation; the payment stays', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    app(GenerateBills::class)->handle($this->semester);

    $payment = app(RecordPayment::class)->handle(cancelBill($this), $this->student->user, [
        'amount' => 500_000, 'method' => 'transfer', 'paid_on' => now()->toDateString(), 'reference' => 'TRX-1',
    ], PaymentSource::Payer);
    app(ReviewPayments::class)->verifyTransfer($payment, $this->cashier);
    expect(cancelBill($this)->status)->toBe(BillStatus::Paid);

    $this->manage->cancel($award, $this->cashier, 'Mengundurkan diri');

    expect(cancelBill($this))->status->toBe(BillStatus::Partial)->net_amount->toBe(1_000_000)->paid_amount->toBe(500_000)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Verified);
});

test('a cancelled award frees the quota, can be given again, and is not billed', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    $other = Student::factory()->create();
    expect(fn () => $this->manage->award($this->scholarship, $other, $this->semester, $this->cashier))->toThrow(ValidationException::class, 'quota');

    $this->manage->cancel($award, $this->cashier, 'Salah orang');
    app(GenerateBills::class)->handle($this->semester);
    expect(cancelBill($this)->net_amount)->toBe(1_000_000);

    // The same mahasantri again (a new award), now onto the bill.
    $again = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    expect($again->id)->not->toBe($award->id)
        ->and(cancelBill($this)->net_amount)->toBe(500_000)
        ->and(ScholarshipAward::query()->count())->toBe(2)
        ->and(ScholarshipAward::query()->live()->count())->toBe(1);
});

test('a closed semester keeps its awards', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    $this->semester->update(['status' => 'closed']);

    expect(fn () => $this->manage->cancel($award->fresh(), $this->cashier, 'Terlambat'))->toThrow(ValidationException::class);
});

test('the scholarship page cancels with a reason and lists the cancelled award', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    $this->actingAs($this->cashier);
    ActiveRole::set(Role::AdminPayment);

    Livewire::test('pages::finance.scholarships', ['selectedId' => $this->scholarship->id])
        ->set('selectedId', $this->scholarship->id)
        ->assertSeeHtml('data-test="cancel-award"')
        ->call('openCancel', $award->id)
        ->call('cancelAward')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Pindah ke beasiswa lain')
        ->call('cancelAward')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="cancelled-award"')
        ->assertSee('Pindah ke beasiswa lain')
        ->assertDontSeeHtml('data-test="cancel-award"');

    expect($award->fresh()->isCancelled())->toBeTrue();
});

test('the API cancels with a reason and lists cancelled awards', function () {
    $award = $this->manage->award($this->scholarship, $this->student, $this->semester, $this->cashier);
    $api = fn () => $this->withToken($this->cashier->createToken('Test')->plainTextToken)->withHeader('X-Role', Role::AdminPayment->value);

    $api()->deleteJson("/api/v1/finance/scholarship-awards/{$award->id}")->assertUnprocessable()->assertJsonValidationErrors('reason');
    $api()->deleteJson("/api/v1/finance/scholarship-awards/{$award->id}", ['reason' => 'Salah input'])->assertNoContent();

    $api()->getJson("/api/v1/finance/scholarships?scholarship={$this->scholarship->id}")->assertOk()
        ->assertJsonPath('data.awards.0.cancel_reason', 'Salah input')
        ->assertJsonPath('data.awards.0.discount', null);
});

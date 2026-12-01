<?php

namespace App\Actions\Finance;

use App\Enums\BillStatus;
use App\Enums\PaymentStatus;
use App\Enums\StudentStatus;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Scholarship;
use App\Models\ScholarshipAward;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use App\Support\BillFees;
use App\Support\Money;
use App\Support\Notify;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageScholarshipAwards
{
    /**
     * Award a scholarship to a mahasantri for one semester. If the semester's
     * bill already exists, the discount is added to it straight away.
     */
    public function award(Scholarship $scholarship, Student $student, Semester $semester, User $approver, ?string $note = null): ScholarshipAward
    {
        $semester->assertOpen();

        if (! $scholarship->is_active) {
            $this->fail(__('This scholarship is no longer active.'));
        }

        if ($semester->academic_year_id !== $scholarship->academic_year_id) {
            $this->fail(__('The semester is not in this scholarship\'s academic year.'));
        }

        if ($student->status !== StudentStatus::Active) {
            $this->fail(__('Only active mahasantri can receive a scholarship.'));
        }

        return DB::transaction(function () use ($scholarship, $student, $semester, $approver, $note) {
            if ($scholarship->awards()->live()->where('student_id', $student->id)->where('semester_id', $semester->id)->exists()) {
                $this->fail(__('This mahasantri already has this scholarship for the semester.'));
            }

            // Cancelled awards free their place in the quota (after-deploy D66).
            $recipients = $scholarship->awards()->live()->distinct()->pluck('student_id');

            if ($scholarship->quota !== null && ! $recipients->contains($student->id) && $recipients->count() >= $scholarship->quota) {
                $this->fail(__('The quota of :quota mahasantri is full.', ['quota' => $scholarship->quota]));
            }

            $award = $scholarship->awards()->create([
                'student_id' => $student->id,
                'semester_id' => $semester->id,
                'approved_by' => $approver->id,
                'note' => $note,
            ]);

            $bill = $this->liveBill($student, $semester);

            if ($bill !== null) {
                // On the fees it covers (after-deploy D65), after the discounts already on the bill.
                $bill->load('lines');
                $covers = $scholarship->loadMissing('feeTypes')->covers();
                $fees = $bill->lines->where('amount', '>', 0)->sortBy('id')
                    ->mapWithKeys(fn (BillLine $line) => [$line->id => ['fee_type_id' => $line->fee_type_id, 'amount' => $line->amount]])->all();
                $given = $bill->lines->where('amount', '<', 0)->sortBy('id')
                    ->map(fn (BillLine $line) => ['covers' => $line->covers, 'amount' => -$line->amount])->values()->all();
                $amount = BillFees::scholarshipDiscount($scholarship, $fees, $given, $covers);

                if ($amount > 0) {
                    $this->ensureCovers($bill, $bill->net_amount - $amount);

                    $bill->lines()->create([
                        'scholarship_award_id' => $award->id,
                        'description' => app(GenerateBills::class)->discountText($scholarship),
                        'amount' => -$amount,
                        'covers' => $covers,
                    ]);
                    $bill->recalculate();
                }
            }

            return $award;
        });
    }

    /**
     * Cancel an award with a reason (after-deploy D66, D67). It stays on record as cancelled; its discount leaves
     * the bill, which may then owe again (a paid bill becomes partly paid). The mahasantri and wali are told.
     */
    public function cancel(ScholarshipAward $award, User $by, string $reason): void
    {
        $award->loadMissing(['semester', 'scholarship', 'student.user', 'student.guardians.user']);
        $award->semester->assertOpen();
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['cancelReason' => __('Give the reason for cancelling (at least 3 characters).')]);
        }

        $bill = DB::transaction(function () use ($award, $by, $reason) {
            $award = ScholarshipAward::query()->whereKey($award->id)->lockForUpdate()->firstOrFail();

            if ($award->isCancelled()) {
                $this->fail(__('This award is already cancelled.'));
            }

            $lines = $award->billLines()->with('bill')->get()->filter(fn ($line) => $line->bill->status !== BillStatus::Void);
            $bill = $lines->first()?->bill;

            foreach ($lines as $line) {
                $line->delete();
            }

            $bill?->recalculate();
            $award->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => $reason]);

            return $bill;
        });

        if ($bill !== null) {
            $student = $award->student;
            $bill->refresh();

            Notify::send(
                [$student->user, ...$student->guardians->pluck('user')],
                'payment',
                __('Scholarship cancelled: :name', ['name' => $award->scholarship->name]),
                __(':reason. Bill :number now totals :total; :left is left to pay.', [
                    'reason' => $reason,
                    'number' => $bill->number,
                    'total' => Money::format($bill->net_amount),
                    'left' => Money::format($bill->outstanding()),
                ]),
                fn (User $user) => route($user->is($student->user) ? 'mahasantri.bills' : 'wali.bills'),
                'document-currency-dollar',
                $by,
            );
        }
    }

    private function liveBill(Student $student, Semester $semester): ?Bill
    {
        return Bill::query()
            ->where('student_id', $student->id)
            ->where('semester_id', $semester->id)
            ->where('status', '!=', BillStatus::Void)
            ->lockForUpdate()
            ->first();
    }

    /**
     * A discount may not push the bill below what is already paid or pending.
     */
    private function ensureCovers(Bill $bill, int $newNet): void
    {
        $reserved = (int) $bill->payments()->whereIn('status', PaymentStatus::counting())->sum('amount');

        if ($newNet < $reserved) {
            $this->fail(__('Payments of :amount are already recorded on this bill; the discount would exceed what is left.', [
                'amount' => Money::format($reserved),
            ]));
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['award' => $message]);
    }
}

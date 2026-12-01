<?php

namespace App\Actions\Finance;

use App\Enums\BillStatus;
use App\Enums\FeeFrequency;
use App\Enums\StudentStatus;
use App\Models\Bill;
use App\Models\ClassEnrollment;
use App\Models\FeeRate;
use App\Models\FeeType;
use App\Models\Scholarship;
use App\Models\ScholarshipAward;
use App\Models\Semester;
use App\Models\Setting;
use App\Support\BillFees;
use App\Support\NumberSequence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds semester bills from the fee rates of the semester's academic year.
 */
class GenerateBills
{
    /**
     * What would be billed: one entry per enrolled, active mahasantri without
     * a live bill this semester.
     *
     * @return Collection<int, array{enrollment: ClassEnrollment, lines: list<array{fee_type_id: int|null, scholarship_award_id: int|null, description: string, amount: int, max_installments?: int, months?: int|null, covers?: list<int>|null}>, gross: int, discount: int, net: int}>
     */
    public function preview(Semester $semester): Collection
    {
        $rates = FeeRate::query()
            ->with('feeType')
            ->where('academic_year_id', $semester->academic_year_id)
            ->whereHas('feeType', fn ($query) => $query->where('is_active', true))
            ->get();

        $billed = Bill::query()
            ->where('semester_id', $semester->id)
            ->where('status', '!=', BillStatus::Void)
            ->pluck('student_id');

        $enrollments = ClassEnrollment::query()
            ->with(['student.user', 'classGroup'])
            ->where('semester_id', $semester->id)
            ->whereNotIn('student_id', $billed)
            ->whereHas('student', fn ($query) => $query->where('status', StudentStatus::Active))
            ->get()
            ->sortBy('student.nim')
            ->values();

        // Fee types each student was already billed for (for one-time fees).
        $onceBilled = DB::table('bill_lines')
            ->join('bills', 'bills.id', '=', 'bill_lines.bill_id')
            ->where('bills.status', '!=', BillStatus::Void->value)
            ->whereNotNull('bill_lines.fee_type_id')
            ->whereIn('bills.student_id', $enrollments->pluck('student_id'))
            ->get(['bills.student_id', 'bill_lines.fee_type_id'])
            ->groupBy('student_id')
            ->map(fn ($rows) => $rows->map(fn ($row) => (int) $row->fee_type_id)->all());

        $awards = ScholarshipAward::query()
            ->live()
            ->with('scholarship.feeTypes')
            ->where('semester_id', $semester->id)
            ->whereHas('scholarship', fn ($query) => $query->where('is_active', true))
            ->get()
            ->groupBy('student_id');

        return $enrollments->map(function (ClassEnrollment $enrollment) use ($rates, $onceBilled, $awards) {
            $lines = [];

            foreach ($rates->groupBy('fee_type_id') as $feeTypeRates) {
                $rate = $this->bestRate($feeTypeRates, $enrollment);

                if ($rate === null) {
                    continue;
                }

                $feeType = $rate->feeType;

                if ($feeType->frequency === FeeFrequency::Once && in_array($feeType->id, $onceBilled->get($enrollment->student_id, []), true)) {
                    continue;
                }

                $lines[] = $this->feeLine($feeType, $rate->amount);
            }

            $gross = 0;
            foreach ($lines as $line) {
                $gross += $line['amount'];
            }

            $discount = 0;
            $fees = array_map(fn (array $line) => ['fee_type_id' => $line['fee_type_id'], 'amount' => $line['amount']], $lines);
            $given = [];

            // Each scholarship on the fees it covers (after-deploy D65), never more than is left of them.
            foreach ($awards->get($enrollment->student_id, collect()) as $award) {
                $scholarship = $award->scholarship;
                $covers = $scholarship->covers();
                $amount = BillFees::scholarshipDiscount($scholarship, $fees, $given, $covers);

                if ($amount > 0) {
                    $lines[] = $this->line(null, $award->id, $this->discountText($scholarship), -$amount, $covers);
                    $given[] = ['covers' => $covers, 'amount' => $amount];
                    $discount += $amount;
                }
            }

            return [
                'enrollment' => $enrollment,
                'lines' => $lines,
                'gross' => $gross,
                'discount' => $discount,
                'net' => $gross - $discount,
            ];
        })->values();
    }

    /**
     * Create the bills from the preview. Students with nothing to bill are skipped.
     *
     * @return int Number of bills created.
     */
    public function handle(Semester $semester, ?string $dueOn = null): int
    {
        $semester->assertOpen();

        return DB::transaction(function () use ($semester, $dueOn) {
            $created = 0;
            $maxInstallments = (int) Setting::get('payment.max_installments', 3);

            foreach ($this->preview($semester) as $entry) {
                if ($entry['gross'] === 0) {
                    continue;
                }

                $bill = Bill::create([
                    'student_id' => $entry['enrollment']->student_id,
                    'semester_id' => $semester->id,
                    'number' => NumberSequence::next('INV'),
                    'due_on' => $dueOn,
                    'gross_amount' => 0,
                    'net_amount' => 0,
                    'max_installments' => $maxInstallments,
                    'status' => BillStatus::Unpaid,
                ]);

                $bill->lines()->createMany($entry['lines']);
                $bill->recalculate();
                $created++;
            }

            return $created;
        });
    }

    /**
     * @param  Collection<int, FeeRate>  $rates  Rates of one fee type.
     */
    public function bestRate(Collection $rates, ClassEnrollment $enrollment): ?FeeRate
    {
        return $rates
            ->filter(fn (FeeRate $rate) => ($rate->class_group_id === null || $rate->class_group_id === $enrollment->class_group_id)
                && ($rate->entry_year === null || $rate->entry_year === $enrollment->student->entry_year))
            ->sortByDesc(fn (FeeRate $rate) => $rate->specificity())
            ->first();
    }

    public function describe(FeeType $feeType): string
    {
        return $feeType->frequency === FeeFrequency::Monthly
            ? $this->text(':fee (:months months)', ['fee' => $feeType->name, 'months' => $feeType->monthsBilled()])
            : $feeType->name;
    }

    /**
     * The bill line of a fee at a rate: the rate times its months (after-review D56), with the fee's instalment
     * limit (D55) and months kept on the line.
     *
     * @return array{fee_type_id: int, scholarship_award_id: null, description: string, amount: int, max_installments: int, months: int|null}
     */
    public function feeLine(FeeType $feeType, int $rate): array
    {
        return [
            'fee_type_id' => $feeType->id,
            'scholarship_award_id' => null,
            'description' => $this->describe($feeType),
            'amount' => $rate * $feeType->monthsBilled(),
            'max_installments' => max(1, $feeType->max_installments),
            'months' => $feeType->frequency === FeeFrequency::Monthly ? $feeType->monthsBilled() : null,
        ];
    }

    /**
     * The discount line's text: the scholarship, and the fees it covers when not every fee.
     */
    public function discountText(Scholarship $scholarship): string
    {
        return $scholarship->covers() === null
            ? $this->text('Scholarship: :name', ['name' => $scholarship->name])
            : $this->text('Scholarship: :name (:fee)', ['name' => $scholarship->name, 'fee' => $scholarship->coverageLabel()]);
    }

    /**
     * @param  list<int>|null  $covers  for a discount: the fee types it covers (null: every fee)
     * @return array{fee_type_id: int|null, scholarship_award_id: int|null, description: string, amount: int, max_installments?: int, months?: int|null, covers?: list<int>|null}
     */
    private function line(?int $feeTypeId, ?int $awardId, string $description, int $amount, ?array $covers = null): array
    {
        return ['fee_type_id' => $feeTypeId, 'scholarship_award_id' => $awardId, 'description' => $description, 'amount' => $amount, 'covers' => $covers];
    }

    /**
     * A translated line; falls back to the key if a translation file maps it to an array.
     *
     * @param  array<string, string|int>  $replace
     */
    private function text(string $key, array $replace): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }
}

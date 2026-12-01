<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\BillStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property int $scholarship_id
 * @property int $student_id
 * @property int $semester_id
 * @property int|null $approved_by
 * @property string|null $note
 * @property Carbon|null $cancelled_at Cancelled (after-deploy D66); the award stays on record
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property-read Scholarship $scholarship
 * @property-read Student $student
 * @property-read Semester $semester
 * @property-read User|null $canceller
 * @property-read Collection<int, BillLine> $billLines
 */
#[Fillable(['scholarship_id', 'student_id', 'semester_id', 'approved_by', 'note', 'cancelled_at', 'cancelled_by', 'cancel_reason'])]
class ScholarshipAward extends Model
{
    use Auditable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['cancelled_at' => 'datetime'];
    }

    /**
     * Awards that are not cancelled.
     *
     * @param  Builder<ScholarshipAward>  $query
     */
    #[Scope]
    protected function live(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * What the award takes off its semester's bill now: its discount lines on bills that are not void (a fee
     * added later can add a second line).
     */
    public function discount(): ?int
    {
        $lines = $this->billLines->filter(fn (BillLine $line) => $line->bill->status !== BillStatus::Void);

        return $lines->isEmpty() ? null : (int) -$lines->sum('amount');
    }

    /**
     * @return BelongsTo<Scholarship, $this>
     */
    public function scholarship(): BelongsTo
    {
        return $this->belongsTo(Scholarship::class);
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return BelongsTo<Semester, $this>
     */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * The discount lines on the semester's bill, once applied.
     *
     * @return HasMany<BillLine, $this>
     */
    public function billLines(): HasMany
    {
        return $this->hasMany(BillLine::class);
    }
}

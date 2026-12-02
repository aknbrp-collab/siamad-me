<?php

namespace App\Actions\People;

use App\Models\Student;
use App\Support\CreatedAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A new credentials sheet for mahasantri who never used their login (the import's sheet is not stored and
 * passwords are only kept hashed). Only logins still waiting for their first password change, and not
 * disabled, get a new temporary password; anyone who already set their own password is left alone. Each
 * reset is in the audit log like a single "Atur ulang kata sandi".
 */
class ResetUnusedStudentLogins
{
    public function __construct(private ResetUserPassword $resetUserPassword) {}

    /**
     * The students among these whose login was never used.
     *
     * @param  Builder<Student>  $students
     * @return Builder<Student>
     */
    public static function unused(Builder $students): Builder
    {
        return $students->whereHas('user', fn (Builder $query) => $query->where('must_change_password', true)->where('is_active', true));
    }

    /**
     * @param  Builder<Student>  $students
     * @return list<CreatedAccount> in NIM order
     */
    public function handle(Builder $students): array
    {
        $chosen = self::unused($students)->with('user')->reorder()->orderBy('nim')->get();

        return DB::transaction(function () use ($chosen) {
            $accounts = [];

            foreach ($chosen as $student) {
                $accounts[] = new CreatedAccount($student, $student->user->username, $student->user->name, $this->resetUserPassword->handle($student->user));
            }

            return $accounts;
        });
    }
}

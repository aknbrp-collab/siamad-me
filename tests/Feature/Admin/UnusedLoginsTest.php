<?php

use App\Actions\People\ResetUnusedStudentLogins;
use App\Enums\Role;
use App\Models\Student;
use App\Models\StudyProgram;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
 * The import's credentials sheet is not stored: mahasantri who never used their login get a new sheet.
 */

beforeEach(function () {
    $this->fresh = Student::factory()->create(['nim' => '2026110002']);
    $this->other = Student::factory()->create(['nim' => '2026110001']);
    $this->used = Student::factory()->create(['nim' => '2026110003']);
    $this->disabled = Student::factory()->create(['nim' => '2026110004']);

    foreach ([$this->fresh, $this->other, $this->disabled] as $student) {
        $student->user->forceFill(['must_change_password' => true, 'password' => 'old-temporary'])->save();
    }
    $this->used->user->forceFill(['must_change_password' => false, 'password' => 'my-own-password'])->save();
    $this->disabled->user->forceFill(['is_active' => false])->save();
});

test('only logins never used get a new temporary password, in NIM order', function () {
    $this->fresh->user->createToken('Phone');

    $accounts = app(ResetUnusedStudentLogins::class)->handle(Student::query());

    expect(array_map(fn ($account) => $account->username, $accounts))->toBe(['2026110001', '2026110002']);

    $user = $this->fresh->user->fresh();
    expect(Hash::check($accounts[1]->password, $user->password))->toBeTrue()
        ->and(Hash::check('old-temporary', $user->password))->toBeFalse()
        ->and($user->must_change_password)->toBeTrue()
        ->and($user->tokens()->count())->toBe(0)
        // Someone who set their own password, and a disabled login, are not touched.
        ->and(Hash::check('my-own-password', $this->used->user->fresh()->password))->toBeTrue()
        ->and(Hash::check('old-temporary', $this->disabled->user->fresh()->password))->toBeTrue();
});

test('the Mahasantri page resets the unused logins shown and downloads one sheet', function () {
    $program = StudyProgram::factory()->create();
    $this->other->update(['study_program_id' => $program->id]);
    $this->actingAs(User::factory()->withRole(Role::Admin)->create());

    $this->get(route('admin.students.index'))->assertOk()->assertSee('data-test="unused-logins"', false);

    Livewire::test('pages::admin.students.index')
        ->assertSee(__('Unused logins (:count)', ['count' => 2]))
        // Narrowed to one study program: only that mahasantri.
        ->set('program', (string) $program->id)
        ->assertSee(__('Unused logins (:count)', ['count' => 1]))
        ->call('resetUnusedLogins')
        ->assertFileDownloaded();

    expect(Hash::check('old-temporary', $this->other->user->fresh()->password))->toBeFalse()
        ->and(Hash::check('old-temporary', $this->fresh->user->fresh()->password))->toBeTrue();
});

test('the button is not shown when every login was used', function () {
    Student::query()->with('user')->get()->each(fn (Student $student) => $student->user->forceFill(['must_change_password' => false])->save());
    $this->actingAs(User::factory()->withRole(Role::Admin)->create());

    Livewire::test('pages::admin.students.index')->assertDontSeeHtml('data-test="unused-logins"');
});

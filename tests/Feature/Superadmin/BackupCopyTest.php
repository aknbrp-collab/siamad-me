<?php

use App\Enums\Role;
use App\Models\User;
use App\Support\BackupCopy;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/*
 * after-deploy v2 D75: the Data page shows the copies on the Raspberry Pi, and Superadmins hear when they stop.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/siakad-copy-test-'.uniqid();
    File::ensureDirectoryExists($this->root.'/backups');
    config(['siakad.backup.path' => $this->root.'/backups', 'siakad.backup.copy_report_path' => $this->root.'/copy']);
    $this->superadmin = User::factory()->withRole(Role::Superadmin)->create();
});

afterEach(fn () => File::deleteDirectory($this->root));

/**
 * As deploy/pi/pull_backup.py writes it.
 */
function piReport(array $changes = []): void
{
    $made = now()->subHours(6);
    File::ensureDirectoryExists(BackupCopy::folder());
    File::put(BackupCopy::folder().'/report.json', (string) json_encode([
        'format' => 'siakad-backup-copy', 'format_version' => 1, 'ok' => true, 'code' => 'copied', 'message' => 'Copied.',
        'checked_at' => now()->subHours(4)->toIso8601String(), 'backup' => $made->format('Y-m-d_His'), 'backup_created_at' => $made->toIso8601String(),
        'count' => 11, 'oldest' => $made->copy()->subWeeks(5)->format('Y-m-d_His'), 'free_bytes' => 20 * 1024 ** 3, 'total_bytes' => 60 * 1024 ** 3,
        'env_saved' => '2026-12-01_090000', ...$changes,
    ]));
}

test('without a Raspberry Pi the page says nothing and nobody is warned', function () {
    Livewire::actingAs($this->superadmin)->test('pages::superadmin.data')->assertDontSeeHtml('data-test="pi-copy"');
    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    expect($this->superadmin->notifications()->count())->toBe(0);
});

test('a good copy is shown with its age, number and free space', function () {
    piReport();

    Livewire::actingAs($this->superadmin)->test('pages::superadmin.data')
        ->assertSeeHtml('data-test="pi-copy"')
        ->assertSee(now()->subHours(6)->translatedFormat('j M Y, H:i'))
        ->assertSee('11')->assertSee('20.0 GB')
        ->assertDontSeeHtml('data-test="pi-problem"');

    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    expect($this->superadmin->notifications()->count())->toBe(0);
});

test('one failed night is shown, but only two days without a copy warn the Superadmins', function () {
    $admin = User::factory()->withRole(Role::Admin)->create();
    piReport(['ok' => false, 'code' => 'no_space', 'message' => 'Not enough space on the card: …']);
    Livewire::actingAs($this->superadmin)->test('pages::superadmin.data')->assertSeeHtml('data-test="pi-problem"')->assertSee('storage of the Raspberry Pi is full');
    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    expect($this->superadmin->notifications()->count())->toBe(0);

    $old = now()->subDays(3);
    piReport(['ok' => false, 'code' => 'no_space', 'backup' => $old->format('Y-m-d_His'), 'backup_created_at' => $old->toIso8601String()]);
    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    expect($this->superadmin->notifications()->count())->toBe(1)
        ->and($this->superadmin->notifications()->first()->data['body'])->toContain('storage of the Raspberry Pi is full')
        ->and($admin->notifications()->count())->toBe(0);

    // Still broken a week later: once more.
    $this->travel(7)->days();
    $this->artisan('siakad:check-backup-copy')->assertSuccessful();
    expect($this->superadmin->notifications()->count())->toBe(2);
});

test('a Pi that went silent or never reported is noticed', function () {
    piReport();
    $this->travel(3)->days();
    expect(BackupCopy::current())->isLate()->toBeTrue()->explanation()->toContain('Nothing heard');

    File::delete(BackupCopy::folder().'/report.json');
    touch(BackupCopy::folder(), now()->getTimestamp());
    expect(BackupCopy::current())->isLate()->toBeFalse();
    touch(BackupCopy::folder(), now()->subDays(3)->getTimestamp());
    clearstatcache();
    expect(BackupCopy::current())->isLate()->toBeTrue()->explanation()->toContain('not reported yet');
});

test('a server that stopped making backups is named as the cause', function () {
    $old = now()->subDays(3);
    piReport(['code' => 'vps_stale', 'backup' => $old->format('Y-m-d_His'), 'backup_created_at' => $old->toIso8601String()]);
    expect(BackupCopy::current())->isLate()->toBeTrue()->explanation()->toContain('This server has not made a new backup');
});

test('an odd report does not break the page', function (string $content) {
    File::ensureDirectoryExists(BackupCopy::folder());
    File::put(BackupCopy::folder().'/report.json', $content);
    Livewire::actingAs($this->superadmin)->test('pages::superadmin.data')->assertOk()->assertSeeHtml('data-test="pi-copy"')->assertDontSeeHtml('<script>alert');
})->with([
    'not JSON' => ['{half'],
    'another format' => ['{"format":"x"}'],
    'wrong types' => ['{"format":"siakad-backup-copy","ok":"yes","code":[1],"message":{"a":1},"checked_at":"soon","backup":"../../etc","backup_created_at":5,"count":"many","free_bytes":-3}'],
    'markup' => ['{"format":"siakad-backup-copy","ok":false,"code":"other","message":"<script>alert(1)</script>","checked_at":"2026-12-22T03:30:00+07:00"}'],
    'too large' => [str_repeat('x', 70000)],
]);

test('the page says whether the encrypted .env copy is missing, old or safe', function () {
    piReport(['env_saved' => null]);
    expect(BackupCopy::current()->envState())->toBe('none');

    $copy = $this->root.'/backups/env.gpg';
    File::put($copy, 'encrypted');
    $env = app()->environmentFilePath();
    $changed = File::isFile($env) ? File::lastModified($env) : now()->getTimestamp();

    touch($copy, $changed + 60);
    clearstatcache();
    expect(BackupCopy::current()->envState())->toBe('waiting');
    piReport();
    expect(BackupCopy::current()->envState())->toBe('ok');

    if (File::isFile($env)) {
        touch($copy, $changed - 60);
        clearstatcache();
        expect(BackupCopy::current()->envState())->toBe('old');
    }
});

<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Support\BackupCopy;
use App\Support\Notify;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Daily: warn the Superadmins when the Raspberry Pi has had no good copy of a backup for two days (after-deploy v2
 * D75), and again every week while it lasts.
 */
#[Signature('siakad:check-backup-copy')]
#[Description('Warn the Superadmins when the Raspberry Pi has no recent copy of the backups')]
class CheckBackupCopy extends Command
{
    public function handle(): int
    {
        $copy = BackupCopy::current();

        if ($copy === null || ! $copy->isLate()) {
            $this->components->info($copy === null ? 'No Raspberry Pi is set up.' : 'The Raspberry Pi has a recent copy.');

            return self::SUCCESS;
        }

        $since = $copy->backupAt ?? $copy->since ?? now();
        // One warning per week and per newest copy: a repaired Pi that fails again later warns again.
        $key = 'backup-copy:'.($copy->backup ?? 'none').':'.intdiv((int) $since->diffInDays(now(), true), 7);
        $title = __('No recent backup copy on the Raspberry Pi');
        $body = ($copy->backupAt !== null ? __('The newest copy is from :time.', ['time' => $copy->backupAt->translatedFormat('j M Y, H:i')]).' ' : '').$copy->explanation();

        $sent = User::query()->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('role', Role::Superadmin))
            ->get()
            ->filter(fn (User $user) => Notify::remindOnce($user, $key, 'system', $title, trim($body), route('superadmin.data'), 'circle-stack'))
            ->count();

        $this->components->warn("The Raspberry Pi has no recent copy; {$sent} Superadmin(s) told.");

        return self::SUCCESS;
    }
}

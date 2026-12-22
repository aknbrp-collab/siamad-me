<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * The copies of the backups on the Raspberry Pi (after-deploy v2 D75), as the Pi itself reports them: every night it
 * leaves report.json here (deploy/pi/pull_backup.py). The folder exists once deploy/pi/allow-pi.sh has let a Pi in.
 *
 * The report comes from another machine, so nothing in it is trusted: unknown or odd values are dropped.
 */
final class BackupCopy
{
    /** Without a copy of a backup at most this old, the Superadmins are warned. */
    public const LATE_AFTER_HOURS = 48;

    private const MAX_REPORT_BYTES = 65536;

    /**
     * @param  Carbon|null  $since  when the Pi was let in, for a Pi that has never reported
     * @param  Carbon|null  $backupAt  when the newest backup on the Pi was made
     * @param  string|null  $problem  what went wrong in the last run: a code from the Pi
     */
    private function __construct(
        public readonly ?Carbon $since,
        public readonly ?Carbon $checkedAt,
        public readonly ?string $backup,
        public readonly ?Carbon $backupAt,
        public readonly int $count,
        public readonly ?string $oldest,
        public readonly ?int $freeBytes,
        public readonly ?string $problem,
        public readonly ?string $detail,
        public readonly bool $hasEnv,
    ) {}

    public static function folder(): string
    {
        return (string) config('siakad.backup.copy_report_path');
    }

    /**
     * What the Pi last reported, or null when no Pi is set up.
     */
    public static function current(): ?self
    {
        if (! File::isDirectory(self::folder())) {
            return null;
        }

        $report = self::report();
        $name = fn (string $key) => is_string($report[$key] ?? null) && preg_match(Backups::NAME, $report[$key]) === 1 ? $report[$key] : null;
        $text = fn (string $key) => is_string($report[$key] ?? null) && $report[$key] !== '' ? $report[$key] : null;
        $number = fn (string $key) => is_int($report[$key] ?? null) && $report[$key] >= 0 ? $report[$key] : null;

        return new self(
            since: Carbon::createFromTimestamp(File::lastModified(self::folder()), config('app.timezone')),
            checkedAt: self::time($text('checked_at')),
            backup: $name('backup'),
            backupAt: $name('backup') !== null ? self::time($text('backup_created_at')) : null,
            count: $number('count') ?? 0,
            oldest: $name('oldest'),
            freeBytes: $number('free_bytes'),
            problem: $report === null || ($report['ok'] ?? null) === true && ($report['code'] ?? null) !== 'vps_stale' ? null : ($text('code') ?? 'error'),
            detail: $text('message') !== null ? mb_substr($text('message'), 0, 500) : null,
            hasEnv: $text('env_saved') !== null,
        );
    }

    /**
     * No copy of a recent backup: the Pi is off, cannot copy, or there is nothing new to copy.
     */
    public function isLate(): bool
    {
        return ($this->backupAt ?? $this->since)?->lt(now()->subHours(self::LATE_AFTER_HOURS)) ?? true;
    }

    /**
     * The Pi itself has not been heard from.
     */
    public function isSilent(): bool
    {
        return ($this->checkedAt ?? $this->since)?->lt(now()->subHours(self::LATE_AFTER_HOURS)) ?? true;
    }

    /**
     * What is wrong and what to do, or null when all is well.
     */
    public function explanation(): ?string
    {
        if ($this->isSilent()) {
            return $this->checkedAt === null
                ? __('The Raspberry Pi has not reported yet. Run the first copy on it.')
                : __('Nothing heard from the Raspberry Pi since :time. Check that it is on and connected to the internet.', ['time' => $this->checkedAt->translatedFormat('j M Y, H:i')]);
        }

        if ($this->problem === null) {
            if ($this->isLate() && $this->backupAt !== null) {
                return __('The newest backup on the Raspberry Pi is old.');
            }

            return null;
        }

        return match ($this->problem) {
            'no_space' => __('The storage of the Raspberry Pi is full. Keep fewer backups on it or use a larger card.'),
            'checksum' => __('The last copy was damaged and was thrown away; the Raspberry Pi tries again. If this repeats, the backup on this server is damaged: make a new one.'),
            'connection' => __('The Raspberry Pi could not copy the backup from this server; it tries again.'),
            'no_disk' => __('The Raspberry Pi cannot find its storage. Check that the disk is connected.'),
            'no_backup', 'vps_stale' => __('This server has not made a new backup. See whether the daily backup still runs.'),
            default => __('The last run on the Raspberry Pi failed; it tries again.'),
        };
    }

    /**
     * The encrypted copy of .env (deploy/pi/save-env.sh): none | old (.env changed since) | waiting (the Pi takes it
     * along with its next run) | ok.
     */
    public function envState(): string
    {
        $copy = Backups::root().DIRECTORY_SEPARATOR.'env.gpg';

        if (! File::isFile($copy)) {
            return 'none';
        }

        $env = app()->environmentFilePath();

        if (File::isFile($env) && File::lastModified($env) > File::lastModified($copy)) {
            return 'old';
        }

        return $this->hasEnv ? 'ok' : 'waiting';
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function report(): ?array
    {
        $file = self::folder().DIRECTORY_SEPARATOR.'report.json';

        // Never follow a link the other machine may have made.
        if (is_link($file) || ! File::isFile($file) || File::size($file) > self::MAX_REPORT_BYTES) {
            return null;
        }

        $report = json_decode(File::get($file), true);

        return is_array($report) && ($report['format'] ?? null) === 'siakad-backup-copy' ? $report : null;
    }

    private static function time(?string $value): ?Carbon
    {
        try {
            return $value === null ? null : Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}

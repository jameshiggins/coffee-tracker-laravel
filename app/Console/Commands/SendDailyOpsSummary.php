<?php

namespace App\Console\Commands;

use App\Mail\DailyOpsSummary;
use App\Models\Setting;
use App\Services\DailyOpsReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Ops notifications: build the daily ops summary and email it to the ops
 * address. Covers the four signals an operator asked to be told about —
 * roasters added, import errors, dropped variants, and mail delivery — over a
 * rolling window (default 24h).
 *
 * Schedule: dailyAt('11:30') — 30 min after the daily import (11:00 UTC) so the
 * import's outcome is captured. By default it sends every day; the reliable
 * daily arrival is itself the "scheduler + mail are alive" signal, and its
 * absence is the alarm (backstopped by the GET /up uptime monitor). Pass
 * --only-when-notable to suppress all-clear days.
 *
 * Read-only: --dry-run prints the JSON report instead of sending.
 */
class SendDailyOpsSummary extends Command
{
    protected $signature = 'reports:daily-ops
                            {--dry-run : Print the report as JSON instead of emailing it}
                            {--email= : Override the recipient address}
                            {--window-hours=24 : How many hours back to count roasters added}
                            {--only-when-notable : Skip sending on all-clear days}';

    /** Settings key for the snapshot the next run compares against. */
    public const SNAPSHOT_KEY = 'ops.daily_snapshot';

    protected $description = 'Email the daily ops summary: roasters added, import errors, dropped variants, mail delivery.';

    public function handle(DailyOpsReport $reporter): int
    {
        $previous = json_decode((string) Setting::get(self::SNAPSHOT_KEY), true) ?: null;
        $report = $reporter->build((int) $this->option('window-hours'), $previous);
        $notable = $reporter->isNotable($report);

        if ($this->option('dry-run')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->newLine();
            $this->info($notable
                ? 'Dry run: notable activity an operator should review.'
                : 'Dry run: all clear — nothing notable.');

            return self::SUCCESS;
        }

        if ($this->option('only-when-notable') && ! $notable) {
            Setting::put(self::SNAPSHOT_KEY, json_encode($reporter->snapshot($report, $previous)));
            $this->info("Nothing notable in the last {$report['window_hours']}h; skipping send (--only-when-notable).");

            return self::SUCCESS;
        }

        // Recipient precedence: explicit --email, then the ops address
        // (OPS_EMAIL — the human who reads these), then the from-address as the
        // historical fallback. Sends here go to whoever operates the directory,
        // NOT the sender identity, so a personal inbox actually receives them.
        $recipient = $this->option('email') ?: config('mail.ops_address') ?: config('mail.from.address');

        if (empty($recipient)) {
            $this->error('No recipient: pass --email or set OPS_EMAIL / mail.from.address.');

            return self::FAILURE;
        }

        Mail::to($recipient)->send(new DailyOpsSummary($report, $notable));

        // Tomorrow's email compares against this: recoveries and repeat failures.
        Setting::put(self::SNAPSHOT_KEY, json_encode($reporter->snapshot($report, $previous)));

        $this->info("Sent daily ops summary to {$recipient} (".$reporter->status($report, $notable).').');

        return self::SUCCESS;
    }
}

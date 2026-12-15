<?php

namespace App\Console\Commands;

use App\Mail\WeeklyDataQualityDigest;
use App\Models\Setting;
use App\Services\DataQualityReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Trust#2: build the weekly data-quality report and email it to the ops
 * address. Composes the per-concern audits (imports, sanity-gate drops,
 * duplicates, address gaps) into one digest.
 *
 * Schedule: weeklyOn(1, '13:00') — Monday 13:00 UTC (≈ 06:00 PST), after
 * the daily import (11:00 UTC) so the week opens on a settled snapshot.
 *
 * Read-only: --dry-run prints the JSON report instead of sending.
 */
class SendWeeklyDigest extends Command
{
    protected $signature = 'reports:weekly-digest
                            {--dry-run : Print the report as JSON instead of emailing it}
                            {--email= : Override the recipient address}
                            {--stale-days=7 : Treat a roaster as stale after this many days without a clean import}';

    /** Settings key for last week's headline numbers. */
    public const COUNTS_KEY = 'ops.weekly_counts';

    protected $description = 'Email the weekly data-quality digest: import health, dropped variants, likely duplicates, address gaps.';

    public function handle(DataQualityReport $reporter): int
    {
        $previous = json_decode((string) Setting::get(self::COUNTS_KEY), true) ?: null;
        $report = $reporter->build((int) $this->option('stale-days'), $previous);

        if ($this->option('dry-run')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->newLine();
            $this->info($reporter->hasIssues($report)
                ? 'Dry run: report has issues an operator should review.'
                : 'Dry run: directory is clean — nothing to flag.');

            return self::SUCCESS;
        }

        // Same precedence as the daily summary: explicit --email, then the ops
        // address (OPS_EMAIL — the human who reads these), then the from-address.
        // This used to go straight to the from-address, so the digest landed in
        // the sender mailbox and the operator never saw a single one.
        $recipient = $this->option('email') ?: config('mail.ops_address') ?: config('mail.from.address');

        if (empty($recipient)) {
            $this->error('No recipient: pass --email or set OPS_EMAIL / mail.from.address.');

            return self::FAILURE;
        }

        Mail::to($recipient)->send(new WeeklyDataQualityDigest($report));

        // Next week's digest shows the change against these numbers.
        Setting::put(self::COUNTS_KEY, json_encode($reporter->counts($report)));

        $this->info($reporter->hasIssues($report)
            ? "Sent data-quality digest to {$recipient} (issues flagged)."
            : "Sent data-quality digest to {$recipient} (all clear).");

        return self::SUCCESS;
    }
}

<?php

namespace App\Mail;

use App\Services\DailyOpsReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Ops notifications: the daily ops summary. Wraps the structured array from
 * DailyOpsReport in a plain Markdown email so an operator gets one glance-able
 * pulse of the last 24h — roasters added, import errors, dropped variants, and
 * whether mail is still flowing. Internal-only: sent to the ops address, never
 * to directory users. The subject leads with a status word and the failing
 * count, so an inbox skim separates "all clear" from "no changes, 4 failing"
 * and from the days that need a look.
 *
 * @property array $report  the DailyOpsReport::build() payload
 */
class DailyOpsSummary extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public array $report, public bool $notable)
    {
    }

    public function envelope(): Envelope
    {
        $date = Carbon::parse($this->report['generated_at'])
            ->setTimezone(config('mail.ops_timezone', 'UTC'))
            ->toFormattedDateString();
        $status = app(DailyOpsReport::class)->status($this->report, $this->notable);

        // The failing count rides in the subject so an inbox skim shows it
        // without opening the email ("no changes, 4 failing").
        $errors = $this->report['import_errors'];
        $counts = [];
        if ($errors['count'] > 0) $counts[] = "{$errors['count']} failing";
        if ($errors['new'] > 0) $counts[] = "{$errors['new']} new";
        $detail = $counts ? $status.', '.implode(', ', $counts) : $status;

        return new Envelope(
            subject: "Roastmap daily ops ({$detail}), {$date}",
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.daily-ops-summary', with: [
            'report' => $this->report,
            'notable' => $this->notable,
        ]);
    }
}

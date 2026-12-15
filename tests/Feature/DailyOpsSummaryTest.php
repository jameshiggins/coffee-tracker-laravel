<?php

namespace Tests\Feature;

use App\Mail\DailyOpsSummary;
use App\Models\Roaster;
use App\Models\ScraperRejectionLog;
use App\Models\SystemHeartbeat;
use App\Services\DailyOpsReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Ops notifications: the daily ops summary — DailyOpsReport aggregation, the
 * DailyOpsSummary mailable, and the reports:daily-ops command.
 *
 * Like the weekly digest test, fixtures keep each signal independent so the
 * top-level counts are deterministic: "infrastructure" roasters (the failing
 * one, the rejection sources) are backdated outside the added-window so they
 * don't also inflate roasters_added, and only the rows meant to count as
 * "added" are created fresh.
 */
class DailyOpsSummaryTest extends TestCase
{
    use RefreshDatabase;

    /** A clean, active, freshly-imported roaster created "now". Override per concern. */
    private function roaster(string $slug, string $name, array $extra = []): Roaster
    {
        return Roaster::create(array_merge([
            'name' => $name,
            'slug' => $slug,
            'city' => 'Vancouver',
            'region' => 'BC',
            'website' => "https://{$slug}.example.com",
            'is_active' => true,
            'is_online_only' => false,
            'last_import_status' => 'success',
            'last_imported_at' => now(),
        ], $extra));
    }

    /** Move a roaster's created_at outside the added-window (DB write avoids timestamp magic). */
    private function backdate(Roaster $r, int $hours): void
    {
        DB::table('roasters')->where('id', $r->id)->update(['created_at' => now()->subHours($hours)]);
    }

    private function reject(Roaster $r, string $reason, string $coffeeName = 'Some Bean'): void
    {
        ScraperRejectionLog::create([
            'roaster_id' => $r->id,
            'coffee_id' => null,
            'coffee_name' => $coffeeName,
            'reason' => $reason,
            // Realistic offending numbers so the itemized email lines render.
            'context' => [
                'price' => 19,
                'grams' => 100,
                'cpg' => $reason === ScraperRejectionLog::REASON_CPG_OUT_OF_BAND ? 19.0 : null,
                'source_size_label' => '100g',
            ],
        ]);
    }

    /** Builds a directory with one of every signal and returns the report. */
    private function messyReport(): array
    {
        // Two fresh additions (inside the 24h window).
        $this->roaster('aroma', 'Aroma Coffee');
        $this->roaster('brew', 'Brew Coffee');

        // A currently-failing roaster, backdated so it doesn't count as "added".
        $broken = $this->roaster('crash', 'Crash Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => 'HTTP 500 from storefront feed',
        ]);
        $this->backdate($broken, 48);

        // An inactive failing roaster must NOT count (matches /up's is_active filter).
        $ghost = $this->roaster('ghost', 'Ghost Coffee', [
            'is_active' => false,
            'last_import_status' => 'error',
            'last_import_error' => 'should be ignored',
        ]);
        $this->backdate($ghost, 48);

        // A rejection source, also backdated.
        $rej = $this->roaster('reject-source', 'Reject Source Coffee');
        $this->backdate($rej, 48);

        // Three outstanding sanity-gate drops: rej ×2, broken ×1.
        $this->reject($rej, ScraperRejectionLog::REASON_PRICE_NON_POSITIVE);
        $this->reject($rej, ScraperRejectionLog::REASON_CPG_OUT_OF_BAND);
        $this->reject($broken, ScraperRejectionLog::REASON_CPG_OUT_OF_BAND);

        // Mail confirmed flowing.
        SystemHeartbeat::ping('mail.sent');

        return app(DailyOpsReport::class)->build(24);
    }

    public function test_report_aggregates_every_signal(): void
    {
        $report = $this->messyReport();

        // Added — only the two fresh roasters; backdated ones excluded.
        $this->assertSame(2, $report['roasters_added']['count']);
        $addedSlugs = array_column($report['roasters_added']['list'], 'slug');
        $this->assertContains('aroma', $addedSlugs);
        $this->assertContains('brew', $addedSlugs);
        $this->assertNotContains('crash', $addedSlugs);

        // Import errors — active failing only; inactive ghost excluded; message carried.
        $this->assertSame(1, $report['import_errors']['count']);
        $this->assertSame('Crash Coffee', $report['import_errors']['list'][0]['name']);
        $this->assertStringContainsString('HTTP 500', $report['import_errors']['list'][0]['error']);

        // Rejections (current snapshot).
        $this->assertSame(3, $report['rejections']['total']);
        $this->assertSame(1, $report['rejections']['by_reason']['price_non_positive']);
        $this->assertSame(2, $report['rejections']['by_reason']['cpg_out_of_band']);
        $this->assertSame(2, $report['rejections']['top_roasters'][0]['count']); // worst offender first

        // Itemized drops: which beans, which reason, with the offending numbers.
        $this->assertCount(3, $report['rejections']['items']);
        $item = $report['rejections']['items'][0];
        $this->assertSame('Some Bean', $item['coffee']);
        $this->assertContains($item['reason'], [
            ScraperRejectionLog::REASON_PRICE_NON_POSITIVE,
            ScraperRejectionLog::REASON_CPG_OUT_OF_BAND,
        ]);
        $this->assertSame(100, $item['grams']);

        // Mail — confirmed flowing.
        $this->assertTrue($report['mail']['healthy']);
        $this->assertNotNull($report['mail']['last_sent']);

        $this->assertTrue(app(DailyOpsReport::class)->isNotable($report));
    }

    public function test_added_respects_the_window(): void
    {
        $this->roaster('inside', 'Inside Coffee');
        $old = $this->roaster('outside', 'Outside Coffee');
        $this->backdate($old, 48);

        $report = app(DailyOpsReport::class)->build(24);

        $this->assertSame(1, $report['roasters_added']['count']);
        $this->assertSame('inside', $report['roasters_added']['list'][0]['slug']);
    }

    public function test_clean_directory_is_not_notable(): void
    {
        $solo = $this->roaster('solo', 'Solo Coffee');
        $this->backdate($solo, 48); // not even "added"
        SystemHeartbeat::ping('mail.sent');

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24);

        $this->assertFalse($reporter->isNotable($report));
        $this->assertSame(0, $report['roasters_added']['count']);
        $this->assertSame(0, $report['import_errors']['count']);
        $this->assertSame(0, $report['rejections']['total']);
        $this->assertTrue($report['mail']['healthy']);
    }

    public function test_mail_states(): void
    {
        $reporter = app(DailyOpsReport::class);

        // Never sent.
        $this->assertNull($reporter->build(24)['mail']['last_sent']);
        $this->assertFalse($reporter->build(24)['mail']['healthy']);

        // Stale: last send older than the healthy window.
        SystemHeartbeat::create(['key' => 'mail.sent', 'last_seen_at' => now()->subHours(48)]);
        $stale = $reporter->build(24)['mail'];
        $this->assertNotNull($stale['last_sent']);
        $this->assertFalse($stale['healthy']);

        // Fresh: just sent.
        SystemHeartbeat::ping('mail.sent');
        $this->assertTrue($reporter->build(24)['mail']['healthy']);
    }

    public function test_mailable_renders_for_both_states(): void
    {
        $notableReport = $this->messyReport();
        $issues = (new DailyOpsSummary($notableReport, true))->render();
        $this->assertStringContainsString('Roastmap daily ops', $issues);
        $this->assertStringContainsString('New roasters', $issues);
        $this->assertStringContainsString('Crash Coffee', $issues);
        $this->assertStringContainsString('failing their import', $issues);
        // The itemized dropped-bean list renders the bean name + reason detail.
        $this->assertStringContainsString('Which beans', $issues);
        $this->assertStringContainsString('Some Bean', $issues);
        $this->assertStringContainsString('Price-per-gram out of band', $issues);

        // Reset to a clean state for the all-clear render.
        Roaster::query()->delete();
        ScraperRejectionLog::query()->delete();
        SystemHeartbeat::query()->delete();
        $solo = $this->roaster('solo', 'Solo Coffee');
        $this->backdate($solo, 48);
        SystemHeartbeat::ping('mail.sent');

        $cleanReport = app(DailyOpsReport::class)->build(24);
        $clean = (new DailyOpsSummary($cleanReport, false))->render();
        $this->assertStringContainsString('All clear: nothing is failing', $clean);
        $this->assertStringContainsString('No roasters added', $clean);
        $this->assertStringContainsString('Working', $clean);
    }

    public function test_command_sends_the_summary(): void
    {
        Mail::fake();
        $this->messyReport();

        $this->artisan('reports:daily-ops')
            ->expectsOutputToContain('action needed')
            ->assertExitCode(0);

        Mail::assertQueued(DailyOpsSummary::class);
    }

    public function test_command_honors_email_override(): void
    {
        Mail::fake();
        $solo = $this->roaster('solo', 'Solo Coffee');
        $this->backdate($solo, 48);
        SystemHeartbeat::ping('mail.sent');

        $this->artisan('reports:daily-ops', ['--email' => 'ops@roastmap.ca'])
            ->expectsOutputToContain('all clear')
            ->assertExitCode(0);

        Mail::assertQueued(DailyOpsSummary::class, fn ($mail) => $mail->hasTo('ops@roastmap.ca'));
    }

    public function test_defaults_recipient_to_the_ops_address(): void
    {
        // Regression: the scheduled run passes no --email, so the summary must
        // go to the ops recipient (OPS_EMAIL) rather than the sender identity —
        // otherwise it lands on the from-mailbox and the operator never sees it.
        Mail::fake();
        config([
            'mail.ops_address' => 'me@personal.example',
            'mail.from.address' => 'sender@verified.example',
        ]);
        $this->messyReport();

        $this->artisan('reports:daily-ops')->assertExitCode(0);

        Mail::assertQueued(DailyOpsSummary::class, fn ($mail) => $mail->hasTo('me@personal.example'));
    }

    public function test_only_when_notable_skips_a_clean_day(): void
    {
        Mail::fake();
        $solo = $this->roaster('solo', 'Solo Coffee');
        $this->backdate($solo, 48);
        SystemHeartbeat::ping('mail.sent');

        $this->artisan('reports:daily-ops', ['--only-when-notable' => true])
            ->expectsOutputToContain('skipping send')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_only_when_notable_still_sends_when_notable(): void
    {
        Mail::fake();
        $this->messyReport();

        $this->artisan('reports:daily-ops', ['--only-when-notable' => true])
            ->assertExitCode(0);

        Mail::assertQueued(DailyOpsSummary::class);
    }

    public function test_dry_run_prints_without_sending(): void
    {
        Mail::fake();
        $this->messyReport();

        $this->artisan('reports:daily-ops', ['--dry-run' => true])
            ->expectsOutputToContain('"roasters_added"')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_import_errors_are_split_into_new_ongoing_and_watching(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $mk = fn (string $slug, string $error, ?int $failingHours) => $this->backdate($this->roaster($slug, ucfirst($slug).' Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => $error,
            'import_failing_since' => $failingHours === null ? null : now()->subHours($failingHours),
        ]), 72);

        $mk('fresh', 'Shopify fetch failed: 500 for https://fresh.example.com', 3);       // new
        $mk('stuck', 'Shopify fetch failed: 401 for https://stuck.example.com', 24 * 49); // stuck, 7 weeks
        $mk('slow', 'cURL error 28: Connection timed out after 10002 milliseconds', 12);  // watching: first slow night
        $mk('slower', 'cURL error 28: Connection timed out after 10002 milliseconds', 60); // ongoing: repeated
        $mk('throttled', 'Shopify fetch failed: 429 for https://t.example.com', 2);       // watching: our problem

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24);
        $errors = $report['import_errors'];

        $this->assertSame(5, $errors['count']);
        $this->assertSame(['fresh'], array_column($errors['groups']['new'], 'slug'));
        $this->assertSame(['slower'], array_column($errors['groups']['ongoing'], 'slug'));
        $this->assertSame(['stuck'], array_column($errors['groups']['stuck'], 'slug'), 'over a week old is stuck');
        $this->assertEqualsCanonicalizing(['slow', 'throttled'], array_column($errors['groups']['watching'], 'slug'));

        $stuck = collect($errors['list'])->firstWhere('slug', 'stuck');
        $this->assertSame('blocked', $stuck['kind']);
        $this->assertSame(49, $stuck['age_days']);
        $this->assertNotNull($stuck['failing_since_label']);

        $this->assertTrue($reporter->isNotable($report), 'a roaster that started failing today is notable');
    }

    public function test_only_ongoing_errors_do_not_make_the_day_notable(): void
    {
        // The seven-week-old 401s. They are listed, with their age, but they
        // no longer put "action needed" in the subject every single morning.
        SystemHeartbeat::ping('mail.sent');
        $this->backdate($this->roaster('stuck', 'Stuck Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => 'Shopify fetch failed: 401 for https://stuck.example.com',
            'import_failing_since' => now()->subDays(49),
        ]), 72);

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24);

        $this->assertSame(1, $report['import_errors']['stuck']);
        $this->assertSame(0, $report['import_errors']['new']);
        $this->assertFalse($reporter->isNotable($report));
        // Not "all clear": something is still failing.
        $this->assertSame('no changes', $reporter->status($report, false));

        $mail = new DailyOpsSummary($report, false);
        $this->assertStringContainsString('(no changes, 1 failing)', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('Stuck', $html);
        $this->assertStringContainsString('Stuck Coffee', $html);
        $this->assertStringContainsString('(49d)', $html);
        $this->assertStringContainsString('refusing our requests', $html, 'a 401 gets the blocked next step');
        $this->assertStringContainsString('/admin/roasters/stuck/edit', $html);
        $this->assertStringContainsString('still failing their import', $html);
    }

    public function test_rejections_split_new_from_ongoing_and_hide_reviewed_rows(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $src = $this->roaster('src', 'Source Coffee');
        $this->backdate($src, 72);

        $mkRow = fn (string $name, ?int $firstSeenHours, bool $reviewed = false) => ScraperRejectionLog::create([
            'roaster_id' => $src->id, 'coffee_id' => null, 'coffee_name' => $name,
            'reason' => ScraperRejectionLog::REASON_CPG_OUT_OF_BAND,
            'context' => ['price' => 69, 'grams' => 3000, 'cpg' => 2.3, 'source_size_label' => '3 kg',
                'suspected' => ScraperRejectionLog::SUSPECT_BULK_PRICING],
            'first_seen_at' => $firstSeenHours === null ? null : now()->subHours($firstSeenHours),
            'reviewed_at' => $reviewed ? now() : null,
        ]);
        $mkRow('Fresh Drop', 2);
        $mkRow('Old Drop', 24 * 49);
        $mkRow('Checked Drop', 24 * 49, reviewed: true);

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24);
        $rej = $report['rejections'];

        $this->assertSame(2, $rej['total'], 'reviewed row not counted');
        $this->assertSame(1, $rej['new']);
        $this->assertSame(1, $rej['ongoing']);
        $this->assertSame(1, $rej['reviewed']);
        $this->assertSame(['Fresh Drop'], array_column($rej['new_items'], 'coffee'));
        // Seven weeks unreviewed: collapsed to one line, not itemized daily.
        $this->assertSame([], $rej['ongoing_items']);
        $this->assertSame(1, $rej['long_standing']['count']);
        $this->assertNotContains('Checked Drop', array_column($rej['items'], 'coffee'));
        $this->assertSame('plausible bulk pricing', $rej['new_items'][0]['suspected_label']);
        $this->assertTrue($reporter->isNotable($report));

        $html = (new DailyOpsSummary($report, true))->render();
        $this->assertStringContainsString('new since yesterday', $html);
        $this->assertStringContainsString('plausible bulk pricing', $html);
        $this->assertStringContainsString('1 reviewed row(s) hidden', $html);
        $this->assertStringContainsString('1</strong> older drop(s) have gone unreviewed for over a week', $html);
        $this->assertStringNotContainsString('Old Drop', $html);
        $this->assertStringContainsString('/admin/rejections', $html);
        $this->assertStringNotContainsString('Checked Drop', $html);

        // Retire the fresh one too and the day stops being notable.
        ScraperRejectionLog::where('coffee_name', 'Fresh Drop')->update(['reviewed_at' => now()]);
        $this->assertFalse($reporter->isNotable($reporter->build(24)));
    }

    public function test_recoveries_and_auto_hidden_roasters_are_reported(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $back = $this->roaster('back', 'Back Coffee', ['last_import_status' => 'success']);
        $gone = $this->roaster('gone', 'Gone Coffee', ['last_import_status' => 'error', 'is_active' => false]);
        $this->backdate($back, 72);
        $this->backdate($gone, 72);

        // Both were failing when yesterday's email went out.
        $previous = ['failing' => ['back' => now()->subDays(3)->toIso8601String(), 'gone' => now()->subDays(40)->toIso8601String()], 'episodes' => []];

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24, $previous);

        $this->assertSame(['back'], array_column($report['recoveries']['recovered'], 'slug'));
        $this->assertSame(['gone'], array_column($report['recoveries']['hidden'], 'slug'));
        $this->assertTrue($reporter->isNotable($report), 'a roaster dropping off the site is notable');

        $html = (new DailyOpsSummary($report, true))->render();
        $this->assertStringContainsString('Back Coffee</strong> recovered', $html);
        $this->assertStringContainsString('Gone Coffee</strong> was auto-hidden', $html);
    }

    public function test_a_recovery_alone_is_not_notable(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $back = $this->roaster('back', 'Back Coffee', ['last_import_status' => 'success']);
        $this->backdate($back, 72);

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24, ['failing' => ['back' => now()->subDays(3)->toIso8601String()], 'episodes' => []]);

        $this->assertCount(1, $report['recoveries']['recovered']);
        $this->assertFalse($reporter->isNotable($report));
        $this->assertSame('all clear', $reporter->status($report, false));
    }

    public function test_a_new_failure_after_an_earlier_one_is_marked_as_a_repeat(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $flap = $this->roaster('flap', 'Flap Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => 'Generic fetch failed: 500 for https://flap.example.com',
            'import_failing_since' => now()->subHours(3),
        ]);
        $this->backdate($flap, 24 * 30);

        $earlier = now()->subDays(6)->toDateString();
        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24, ['failing' => [], 'episodes' => ['flap' => [$earlier]]]);

        $row = $report['import_errors']['groups']['new'][0];
        $this->assertSame([now()->subDays(6)->format('M j')], $row['earlier_failures']);

        $html = (new DailyOpsSummary($report, true))->render();
        $this->assertStringContainsString('Repeat failure: it also failed on', $html);
    }

    public function test_snapshot_records_failures_and_prunes_old_episodes(): void
    {
        SystemHeartbeat::ping('mail.sent');
        $this->roaster('bad', 'Bad Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => 'boom',
            'import_failing_since' => now()->subDays(2),
        ]);

        $reporter = app(DailyOpsReport::class);
        $report = $reporter->build(24);
        $snap = $reporter->snapshot($report, ['failing' => [], 'episodes' => [
            'ancient' => [now()->subDays(90)->toDateString()],
            'bad' => [now()->subDays(20)->toDateString()],
        ]]);

        $this->assertSame(['bad'], array_keys($snap['failing']));
        $this->assertArrayNotHasKey('ancient', $snap['episodes'], 'episodes past the lookback are dropped');
        $this->assertSame([now()->subDays(20)->toDateString(), now()->subDays(2)->toDateString()], $snap['episodes']['bad']);
    }

    public function test_command_saves_the_snapshot_after_sending(): void
    {
        Mail::fake();
        SystemHeartbeat::ping('mail.sent');
        $this->roaster('bad', 'Bad Coffee', [
            'last_import_status' => 'error',
            'last_import_error' => 'boom',
            'import_failing_since' => now()->subDays(2),
        ]);

        $this->artisan('reports:daily-ops')->assertExitCode(0);

        $saved = json_decode(\App\Models\Setting::query()->find(\App\Console\Commands\SendDailyOpsSummary::SNAPSHOT_KEY)->value, true);
        $this->assertSame(['bad'], array_keys($saved['failing']));
    }

    public function test_subject_carries_the_failing_count_and_local_date(): void
    {
        config(['mail.ops_timezone' => 'America/Vancouver']);
        $report = app(DailyOpsReport::class)->build(24);
        $report['generated_at'] = '2026-12-15T05:30:00+00:00'; // still Dec 14 in Vancouver
        $report['import_errors']['count'] = 4;
        $report['import_errors']['new'] = 1;

        $subject = (new DailyOpsSummary($report, true))->envelope()->subject;

        $this->assertSame('Roastmap daily ops (action needed, 4 failing, 1 new), Dec 14, 2026', $subject);
    }

    public function test_next_step_suggestions_match_the_failure(): void
    {
        $this->assertStringContainsString('product feed is gone', DailyOpsReport::nextStep('error', 'Shopify fetch failed: 404 for https://x/products.json'));
        $this->assertStringContainsString('server keeps erroring', DailyOpsReport::nextStep('error', 'WooCommerce fetch failed: 520 for https://x'));
        $this->assertStringContainsString('connection keeps dropping', DailyOpsReport::nextStep('error', 'cURL error 56: OpenSSL SSL_read: unexpected eof'));
        $this->assertStringContainsString('no longer resolves', DailyOpsReport::nextStep('dead_domain', 'Could not resolve host'));
    }
}

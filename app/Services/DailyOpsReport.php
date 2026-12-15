<?php

namespace App\Services;

use App\Models\Roaster;
use App\Models\ScraperRejectionLog;
use App\Models\SystemHeartbeat;
use Illuminate\Support\Carbon;

/**
 * Ops notifications: roll the last day's operational signals into one
 * structured array for the daily ops summary email. Where the weekly
 * DataQualityReport is a comprehensive audit (duplicates, address gaps), this
 * is the tight "what happened in the last 24h + is everything alive" pulse:
 *
 *   roasters_added — roasters created inside the window (directory growth).
 *   import_errors  — active roasters whose last import errored, split into
 *                    NEW (started failing inside the window), ONGOING (older;
 *                    listed with how long) and WATCHING (a first slow night,
 *                    or a stale rate-limit verdict — real, but not yet worth
 *                    an operator's morning).
 *   rejections     — variants the importer dropped at the sanity gate, the
 *                    current outstanding snapshot, split NEW vs ONGOING by
 *                    first_seen_at, with reviewed rows kept out of the email.
 *   mail           — delivery confirmation from the mail.sent heartbeat.
 *
 * Only the NEW halves (plus a roaster added or mail going quiet) make a day
 * notable. The first version flagged any nonzero count, and because both the
 * error list and the rejection snapshot are standing state it said "action
 * needed" fifty mornings in a row — a subject line that never changes is one
 * nobody reads.
 *
 * Pure read: builds a plain array, mutates nothing.
 */
class DailyOpsReport
{
    /**
     * Mail is considered healthy if the transport accepted a message within
     * this window. The daily email sends every day and bumps mail.sent itself,
     * so once running, a gap longer than this means mail is genuinely broken.
     * Slightly over 24h to avoid edge-of-window false positives.
     */
    public const MAIL_STALE_AFTER_HOURS = 26;

    /** Cap the itemized dropped-bean list so a runaway feed can't bloat the email. */
    public const MAX_REJECTION_ITEMS = 50;

    /** A timeout only counts once it has repeated: hosts have slow nights. */
    public const TIMEOUT_GRACE_HOURS = 36;

    /** An ongoing failure this old is "stuck": listed with a suggested next step. */
    public const STUCK_AFTER_DAYS = 7;

    /** A new failure is a repeat when the roaster also failed within this many days. */
    public const REPEAT_LOOKBACK_DAYS = 30;

    /** An unreviewed dropped variant this old collapses to one line in the daily email. */
    public const LONG_STANDING_DROP_DAYS = 7;

    /** Error kinds that describe our run rather than the roaster; never notable. */
    public const WATCH_ONLY_KINDS = ['rate_limited'];

    public const ERROR_KIND_LABELS = [
        'dead_domain' => 'dead domain',
        'blocked' => 'blocked (401/403)',
        'rate_limited' => 'rate limited (429)',
        'timeout' => 'timed out',
        'error' => 'error',
    ];

    /**
     * @param  array|null  $previous  the snapshot() saved after the last send,
     *                                used to report recoveries and repeat failures.
     */
    public function build(int $windowHours = 24, ?array $previous = null): array
    {
        $now = Carbon::now();
        $since = $now->copy()->subHours($windowHours);

        // --- Roasters added (directory growth in the window) -------------------
        $added = Roaster::where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->get(['name', 'slug', 'city', 'region', 'is_active', 'created_at'])
            ->map(fn (Roaster $r) => [
                'name' => $r->name,
                'slug' => $r->slug,
                'city' => $r->city,
                'region' => $r->region,
                'is_active' => (bool) $r->is_active,
                'created_at' => $r->created_at?->toIso8601String(),
            ])
            ->all();

        // --- Import errors (current failing roasters, bucketed) ---------------
        $errored = Roaster::where('is_active', true)
            ->where('last_import_status', 'error')
            ->orderByDesc('last_imported_at')
            ->get(['name', 'slug', 'last_import_status', 'last_import_error', 'last_imported_at', 'import_failing_since'])
            ->map(function (Roaster $r) use ($since, $now, $previous) {
                $kind = $r->importErrorKind() ?? 'error';
                $failingSince = $r->import_failing_since ?? $r->last_imported_at;
                $ageHours = $failingSince ? (int) $failingSince->diffInHours($now) : null;

                if (in_array($kind, self::WATCH_ONLY_KINDS, true)) {
                    $bucket = 'watching';
                } elseif ($kind === 'timeout' && $ageHours !== null && $ageHours < self::TIMEOUT_GRACE_HOURS) {
                    $bucket = 'watching';
                } elseif ($failingSince === null || $failingSince->gte($since)) {
                    $bucket = 'new';
                } elseif ($ageHours !== null && intdiv($ageHours, 24) >= self::STUCK_AFTER_DAYS) {
                    $bucket = 'stuck';
                } else {
                    $bucket = 'ongoing';
                }

                // Earlier failure episodes inside the lookback (excluding this one).
                $cutoff = $now->copy()->subDays(self::REPEAT_LOOKBACK_DAYS)->toDateString();
                $thisEpisode = $failingSince?->toDateString();
                $earlier = collect($previous['episodes'][$r->slug] ?? [])
                    ->filter(fn ($d) => $d >= $cutoff && $d !== $thisEpisode)
                    ->sort()->values();

                return [
                    'name' => $r->name,
                    'slug' => $r->slug,
                    'kind' => $kind,
                    'kind_label' => self::ERROR_KIND_LABELS[$kind] ?? $kind,
                    'error' => $this->truncate($r->last_import_error),
                    'last_imported_at' => $r->last_imported_at?->toIso8601String(),
                    'failing_since' => $failingSince?->toIso8601String(),
                    'failing_since_label' => $failingSince?->format('M j'),
                    'age_days' => $ageHours === null ? null : intdiv($ageHours, 24),
                    'bucket' => $bucket,
                    'hint' => self::nextStep($kind, $r->last_import_error),
                    'admin_url' => url('/admin/roasters/'.$r->slug.'/edit'),
                    'earlier_failures' => $earlier->map(fn ($d) => Carbon::parse($d)->format('M j'))->all(),
                ];
            });
        $errorGroups = [
            'new' => $errored->where('bucket', 'new')->values()->all(),
            'ongoing' => $errored->where('bucket', 'ongoing')->sortBy('failing_since')->values()->all(),
            'stuck' => $errored->where('bucket', 'stuck')->sortBy('failing_since')->values()->all(),
            'watching' => $errored->where('bucket', 'watching')->values()->all(),
        ];

        // --- Recoveries: failing at the last send, not failing now ------------
        $failingNow = $errored->pluck('slug')->all();
        $goneSlugs = array_values(array_diff(array_keys($previous['failing'] ?? []), $failingNow));
        $recovered = [];
        $hidden = [];
        if ($goneSlugs) {
            foreach (Roaster::whereIn('slug', $goneSlugs)->get(['name', 'slug', 'is_active', 'last_import_status']) as $r) {
                $row = ['name' => $r->name, 'slug' => $r->slug, 'status' => $r->last_import_status];
                if (! $r->is_active) {
                    $hidden[] = $row;
                } else {
                    $recovered[] = $row;
                }
            }
        }

        // --- Variant rejections (current snapshot, reviewed rows hidden) -------
        $newSeen = fn ($q) => $q->where(fn ($w) => $w->whereNull('first_seen_at')->orWhere('first_seen_at', '>=', $since));
        $rejectionTotal = ScraperRejectionLog::unreviewed()->count();
        $rejectionNew = ScraperRejectionLog::unreviewed()->tap($newSeen)->count();
        $rejectionReviewed = ScraperRejectionLog::reviewed()->count();
        $rejectionByReason = ScraperRejectionLog::unreviewed()
            ->selectRaw('reason, COUNT(*) as cnt')
            ->groupBy('reason')
            ->pluck('cnt', 'reason')
            ->map(fn ($c) => (int) $c)
            ->all();
        $rejectionTopRoasters = ScraperRejectionLog::unreviewed()
            ->selectRaw('roaster_id, COUNT(*) as cnt')
            ->groupBy('roaster_id')
            ->orderByDesc('cnt')
            ->limit(5)
            ->with('roaster:id,name')
            ->get()
            ->map(fn ($row) => [
                'roaster' => $row->roaster?->name ?? "#{$row->roaster_id}",
                'count' => (int) $row->cnt,
            ])
            ->all();
        $items = collect(ScraperRejectionLog::itemizedSnapshot(self::MAX_REJECTION_ITEMS))
            ->map(function (array $it) use ($since) {
                $firstSeen = $it['first_seen_at'] ? Carbon::parse($it['first_seen_at']) : null;
                $it['is_new'] = $firstSeen === null || $firstSeen->gte($since);
                $it['is_long_standing'] = $firstSeen !== null
                    && $firstSeen->lt(Carbon::now()->subDays(self::LONG_STANDING_DROP_DAYS));
                $it['first_seen_label'] = $firstSeen?->format('M j');
                $it['suspected_label'] = ScraperRejectionLog::suspectLabels()[$it['suspected']] ?? $it['suspected'];

                return $it;
            });

        // --- Mail delivery confirmation ---------------------------------------
        $lastSent = SystemHeartbeat::lastSeen('mail.sent');
        $mailHealthy = $lastSent !== null
            && $lastSent->gt($now->copy()->subHours(self::MAIL_STALE_AFTER_HOURS));

        return [
            'generated_at' => $now->toIso8601String(),
            'window_hours' => $windowHours,
            'since' => $since->toIso8601String(),
            'roasters_added' => [
                'count' => count($added),
                'list' => $added,
            ],
            'import_errors' => [
                'count' => $errored->count(),
                'new' => count($errorGroups['new']),
                'ongoing' => count($errorGroups['ongoing']),
                'watching' => count($errorGroups['watching']),
                'stuck' => count($errorGroups['stuck']),
                'list' => $errored->values()->all(),
                'groups' => $errorGroups,
            ],
            'recoveries' => [
                'recovered' => $recovered,
                'hidden' => $hidden,
            ],
            'rejections' => [
                'total' => $rejectionTotal,
                'new' => $rejectionNew,
                'ongoing' => $rejectionTotal - $rejectionNew,
                'reviewed' => $rejectionReviewed,
                'by_reason' => $rejectionByReason,
                'top_roasters' => $rejectionTopRoasters,
                // The actual dropped beans (name + reason + offending numbers +
                // suspected cause), so the email says WHICH beans went and why.
                'items' => $items->all(),
                'new_items' => $items->where('is_new', true)->values()->all(),
                'ongoing_items' => $items->where('is_new', false)->where('is_long_standing', false)->values()->all(),
                // Unreviewed for over a week: one line with a review link, not a
                // repeat of the same bean every morning.
                'long_standing' => [
                    'count' => $items->where('is_long_standing', true)->count(),
                    'oldest' => $items->where('is_long_standing', true)->min('first_seen_at'),
                    'oldest_label' => ($o = $items->where('is_long_standing', true)->min('first_seen_at'))
                        ? Carbon::parse($o)->format('M j') : null,
                ],
            ],
            'mail' => [
                'last_sent' => $lastSent?->toIso8601String(),
                'healthy' => $mailHealthy,
                'age_hours' => $lastSent ? (int) round($lastSent->diffInHours($now)) : null,
            ],
        ];
    }

    /**
     * What the next run compares against: who is failing now, and each
     * roaster's failure-episode start dates (pruned to the lookback window).
     * Saved by the send command after a successful send.
     */
    public function snapshot(array $report, ?array $previous = null): array
    {
        $cutoff = Carbon::parse($report['generated_at'])->subDays(self::REPEAT_LOOKBACK_DAYS)->toDateString();
        $episodes = $previous['episodes'] ?? [];
        $failing = [];

        foreach ($report['import_errors']['list'] as $r) {
            $failing[$r['slug']] = $r['failing_since'];
            if ($r['failing_since']) {
                $episodes[$r['slug']][] = Carbon::parse($r['failing_since'])->toDateString();
            }
        }

        foreach ($episodes as $slug => $dates) {
            $kept = array_values(array_unique(array_filter($dates, fn ($d) => $d >= $cutoff)));
            sort($kept);
            if ($kept) {
                $episodes[$slug] = $kept;
            } else {
                unset($episodes[$slug]);
            }
        }

        return ['failing' => $failing, 'episodes' => $episodes];
    }

    /**
     * Subject status: "action needed" when something changed, "no changes"
     * when nothing changed but roasters are still failing, and "all clear"
     * only when nothing is failing at all.
     */
    public function status(array $report, bool $notable): string
    {
        if ($notable) return 'action needed';

        return $report['import_errors']['count'] > 0 ? 'no changes' : 'all clear';
    }

    /** A plain suggestion for a roaster that has been failing a while. */
    public static function nextStep(string $kind, ?string $error): string
    {
        $error = (string) $error;

        return match (true) {
            $kind === 'dead_domain' => 'The domain no longer resolves. Search for the shop\'s new site and update the website in the admin, or let it auto-hide.',
            $kind === 'blocked' => 'The shop is refusing our requests. Check the site in a browser; if the shop is fine, it is blocking scrapers and will auto-hide after 30 days.',
            (bool) preg_match('/\b404\b/', $error) => 'The product feed is gone. The shop has probably moved platforms or changed its URL: check the site and update the website in the admin.',
            (bool) preg_match('/\b5\d\d\b/', $error) => 'Their server keeps erroring. Check the site in a browser; if it is down for good, deactivate the roaster.',
            (bool) preg_match('/SSL|cURL error|timed out|timeout/i', $error) => 'The connection keeps dropping. Check the site loads in a browser; if it does, the host may be blocking us.',
            default => 'Open the roaster in the admin, check the site, and use Refresh once it looks right.',
        };
    }

    /**
     * True when something CHANGED that an operator should look at today: a
     * roaster added, a roaster that started failing, a variant newly dropped,
     * a failing roaster auto-hidden from the site, or mail going quiet.
     * Ongoing state is listed but does not re-flag, and a recovery is good
     * news, so it is listed without flagging.
     */
    public function isNotable(array $report): bool
    {
        return $report['roasters_added']['count'] > 0
            || $report['import_errors']['new'] > 0
            || $report['rejections']['new'] > 0
            || $report['mail']['healthy'] === false
            || ! empty($report['recoveries']['hidden'] ?? []);
    }

    /** Keep import-error messages to one readable line in the email. */
    private function truncate(?string $value, int $limit = 160): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim(preg_replace('/\s+/', ' ', $value));

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1).'…' : $value;
    }
}

@php
    $reasonLabels = \App\Models\ScraperRejectionLog::reasonLabels();
    $suspectLabels = \App\Models\ScraperRejectionLog::suspectLabels();
    $bucketLabels = [
        'junk_street' => 'Street address is scraped page text (shown on the site as-is)',
        'unplaced' => 'No coordinates (invisible on map)',
        'centroid_only' => 'City-centroid only (never resolved)',
        'missing_street' => 'Missing street address',
        'missing_postal' => 'Missing postal code',
        'stale' => 'Verification missing or stale',
    ];
    $tz = config('mail.ops_timezone', 'UTC');
    $generated = \Illuminate\Support\Carbon::parse($report['generated_at'])->setTimezone($tz)->format('M j, Y g:i A T');
    $deltas = $report['deltas'] ?? null;
    // "(+3 since last week)" / "(no change)" / "" when there's no baseline yet.
    $delta = function (string $key) use ($deltas): string {
        if ($deltas === null || ($deltas[$key] ?? null) === null) return '';
        $d = $deltas[$key];
        return $d === 0 ? ' (no change)' : ' ('.($d > 0 ? '+' : '').$d.' since last week)';
    };
    // Comma-separated roaster names, escaped (they're scraped), with a tail count.
    $nameList = function (array $rows, int $total): string {
        $out = implode(', ', array_map(fn ($r) => e($r['name']), $rows));
        if ($total > count($rows)) $out .= ', and '.($total - count($rows)).' more';
        return $out;
    };
    $lists = $report['imports']['lists'] ?? [];
@endphp
@component('mail::message')
# Roastmap data-quality digest

Snapshot generated {{ $generated }}. Freshness window: {{ $report['window_days'] }} days.

## Imports
Across {{ $report['imports']['total'] }} active roaster(s):

- **{{ $report['imports']['success'] }}** last imported cleanly{{ $delta('success') }}
- **{{ $report['imports']['empty'] }}** returned no products{{ $delta('empty') }}
- **{{ $report['imports']['error'] }}** errored{{ $delta('error') }}
- **{{ $report['imports']['never'] }}** have never imported{{ $delta('never') }}
- **{{ $report['imports']['stale'] }}** are stale (no successful import inside the window){{ $delta('stale') }}

@foreach(['empty' => 'No products', 'error' => 'Errored', 'never' => 'Never imported', 'stale' => 'Stale'] as $key => $label)
@if(!empty($lists[$key]))
**{{ $label }}:** {!! $nameList($lists[$key], $report['imports'][$key]) !!}

@endif
@endforeach
@if(!empty($lists['empty']))
"No products" usually means the shop moved platforms or its coffee lives under a different collection. Check the site and fix the website or platform in the admin.

@endif
@if(($report['imports']['error'] ?? 0) > 0)
Failing roasters, with retry buttons: {{ url('/admin/attention') }}
@endif

## Roaster icons
@if(empty($report['icons']['placeholder']))
No roaster is showing a site builder's or parked domain's logo. ✓{{ $delta('placeholder_icons') }}
@else
**{{ count($report['icons']['placeholder']) }}** roaster(s) show someone else's logo (a site builder's default or a parked-domain page){{ $delta('placeholder_icons') }}:

@foreach($report['icons']['placeholder'] as $r)
- **[{{ $r['name'] }}]({{ url('/admin/roasters/'.$r['slug'].'/edit') }})**
@endforeach

The next import re-scrapes these. If a shop has no favicon at all, paste its logo URL into the admin's logo field.
@endif

## Dropped variants (sanity gate)
@if($report['rejections']['total'] === 0)
No variants were dropped at the price / price-per-gram gate. ✓
@else
**{{ $report['rejections']['total'] }}** variant(s) currently dropped at the import sanity gate{{ $delta('rejections') }}.{{ ($report['rejections']['reviewed'] ?? 0) > 0 ? ' '.$report['rejections']['reviewed'].' reviewed row(s) hidden.' : '' }}

By reason:
@foreach($report['rejections']['by_reason'] as $reason => $count)
- {{ $reasonLabels[$reason] ?? $reason }} — **{{ $count }}**
@endforeach

@if(!empty($report['rejections']['top_roasters']))
Worst offenders:
@foreach($report['rejections']['top_roasters'] as $row)
- {{ $row['roaster'] }} — **{{ $row['count'] }}**
@endforeach
@endif

@if(!empty($report['rejections']['items']))
Which beans:
@foreach($report['rejections']['items'] as $it)
@php
    $bits = [];
    if (($it['price'] ?? null) !== null) { $bits[] = '$'.$it['price']; }
    if (($it['grams'] ?? null) !== null) { $bits[] = $it['grams'].'g'; }
    $detail = implode(' / ', $bits);
    if (($it['cpg'] ?? null) !== null) { $detail .= ' = '.$it['cpg'].'¢/g'; }
    if (!empty($it['size_label'])) { $detail .= ' — “'.$it['size_label'].'”'; }
@endphp
- **{{ $it['coffee'] ?: 'Unnamed variant' }}** ({{ $it['roaster'] }}) — {{ $reasonLabels[$it['reason']] ?? $it['reason'] }}{{ $detail !== '' ? ': '.$detail : '' }} — _{{ $suspectLabels[$it['suspected'] ?? 'unknown'] ?? $it['suspected'] }}_
@endforeach
@if($report['rejections']['total'] > count($report['rejections']['items']))
_…and {{ $report['rejections']['total'] - count($report['rejections']['items']) }} more not shown._
@endif
@endif

Checked one and it's fine? Mark it reviewed and it leaves both emails: {{ url('/admin/rejections') }}
@endif

## Possible duplicates
@php($dups = $report['duplicates'])
@if($dups['host_groups'] === 0 && $dups['name_groups'] === 0 && $dups['similar_pairs'] === 0)
No likely-duplicate roasters detected. ✓
@else
- **{{ $dups['host_groups'] }}** shared-website group(s)
- **{{ $dups['name_groups'] }}** identical-name group(s)
- **{{ $dups['similar_pairs'] }}** similar-name pair(s)

Review with `php artisan roasters:find-duplicates`.
@endif

## Address quality
@php($addr = $report['addresses'])
@if($addr['flagged'] === 0)
All {{ $addr['ok'] }} physical roaster(s) have complete, current addresses. ✓
@else
**{{ $addr['flagged'] }}** physical roaster(s) flagged{{ $delta('address_flagged') }} ({{ $addr['ok'] }} OK, {{ $addr['online_only'] }} online-only excluded):

@foreach($addr['buckets'] as $bucket => $count)
@if($count > 0)
- {{ $bucketLabels[$bucket] ?? $bucket }}: **{{ $count }}**
@if(!empty($addr['names'][$bucket] ?? []))
  - {!! $nameList($addr['names'][$bucket], $count) !!}
@endif
@endif
@endforeach

Fix an address in the admin (edit the roaster, or use Geocode). The full list with details is in `php artisan roasters:check-addresses`.
@endif

---

Automated weekly digest from the Roastmap importer. Read-only — nothing here was changed.
@endcomponent

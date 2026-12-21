<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>{{ $report->title }}</title>
<style>
    @page { margin: 30px 34px 42px 34px; }
    * { box-sizing: border-box; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: {{ $compact ? '7pt' : '8pt' }}; color: #000; line-height: 1.3; }
    .kop { width: 100%; border-collapse: collapse; border-bottom: 1px solid #000; margin-bottom: 10px; }
    .kop td { vertical-align: middle; padding: 0 0 6px 0; }
    .kop td.logo, .kop td.balance { width: 70px; }
    .kop td.logo img { width: 62px; height: auto; }
    .kop td.center { text-align: center; }
    .kop .name { font-size: 15pt; font-weight: bold; }
    .kop .contact { font-size: 8pt; margin-top: 2px; }
    h1 { font-size: 13pt; font-weight: bold; text-align: center; margin: 4px 0 8px 0; }
    .info { width: 100%; border-collapse: collapse; margin-bottom: 4px; font-size: 8pt; }
    .info td { vertical-align: top; padding: 1px 0; }
    .info td.right { text-align: right; white-space: nowrap; padding-left: 12px; }
    .summary { border-collapse: collapse; margin: 6px 0 2px 0; font-size: 8pt; }
    .summary td { padding: 2px 6px; border: 0.5px solid #999; }
    .summary td.label { background: #f0f0f0; }
    .summary td.value { font-weight: bold; text-align: right; white-space: nowrap; }
    h2 { page-break-after: avoid; font-size: 9pt; font-weight: bold; margin: 12px 0 4px 0; }
    table.data { width: 100%; border-collapse: collapse; margin-top: 8px; table-layout: fixed; }
    table.data.cont { margin-top: 0; page-break-before: always; }
    table.data thead { display: table-header-group; }
    table.data tr { page-break-inside: avoid; }
    table.data th { background: #f0f0f0; font-weight: bold; text-align: center; vertical-align: middle; padding: 4px {{ $compact ? '3px' : '4px' }}; border: 1px solid #000; font-size: {{ $compact ? '6.8pt' : '7.6pt' }}; white-space: normal; }
    table.data td { padding: 3px {{ $compact ? '3px' : '4px' }}; border: 1px solid #000; vertical-align: top; overflow: hidden; word-wrap: break-word; }
    table.data .num { text-align: right; white-space: nowrap; }
    table.data .mid { text-align: center; white-space: nowrap; }
    table.data .nw { white-space: nowrap; }
    table.data tbody tr.total td { background: #f0f0f0; font-weight: bold; }
    table.data td.empty { text-align: center; font-style: italic; padding: 10px; }
    table.data td.no { text-align: center; white-space: nowrap; padding-left: 1px; padding-right: 1px; }
    .notes { margin-top: 8px; font-size: 7pt; }
    .notes p { margin: 1px 0; }
    .sign { width: 100%; margin-top: 20px; page-break-inside: avoid; border-collapse: collapse; }
    .sign td { width: 35%; text-align: center; vertical-align: top; font-size: 8.5pt; }
    .sign td.gap { width: 30%; }
    .sign .space { height: 56px; }
    .sign .name { font-weight: bold; text-decoration: underline; }
</style>
</head>
<body>

<table class="kop">
    <tr>
        @if ($logo)
            <td class="logo"><img src="{{ $logo }}" alt=""></td>
        @endif
        <td class="center">
            <div class="name">{{ $head['cooperative'] }}</div>
            @if ($contact !== '')
                <div class="contact">{{ $contact }}</div>
            @endif
        </td>
        @if ($logo)
            <td class="balance"></td>
        @endif
    </tr>
</table>

<h1>{{ $title }}</h1>

<table class="info">
    <tr>
        <td>
            @if ($report->period)
                <div>Periode: {{ $report->period }}</div>
            @endif
            @foreach ($report->filters as $label => $value)
                <div>{{ $label }}: {{ $value }}</div>
            @endforeach
        </td>
        <td class="right">
            <div>Tanggal Cetak: {{ $printedAt }}</div>
            @if ($report->printedBy)
                <div>Dicetak oleh: {{ $report->printedBy }}</div>
            @endif
        </td>
    </tr>
</table>

@if ($summary !== [])
    <table class="summary">
        @foreach (array_chunk($summary, 2) as $pair)
            <tr>
                @foreach ($pair as $item)
                    <td class="label">{{ $item['label'] }}</td>
                    <td class="value">{{ $item['value'] }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>
@endif

@foreach ($tables as $table)
    @if (count($tables) > 1)
        <h2>{{ $table['title'] }}</h2>
    @endif
    @foreach ($table['chunks'] as $chunk)
    <table class="data{{ $loop->first ? '' : ' cont' }}">
        <thead>
            @if ($table['groups'] === null)
                <tr>
                    <th style="width: 4%">No</th>
                    @foreach ($table['columns'] as $i => $column)
                        <th style="width: {{ $table['widths'][$i] }}%">{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            @else
                <tr>
                    <th rowspan="2" style="width: 4%">No</th>
                    @foreach ($table['groups'] as $group)
                        @if ($group['label'] === null)
                            <th rowspan="2" style="width: {{ $table['widths'][$group['start']] }}%">{{ $table['columns'][$group['start']]['label'] }}</th>
                        @else
                            <th colspan="{{ $group['span'] }}">{{ mb_strtoupper($group['label']) }}</th>
                        @endif
                    @endforeach
                </tr>
                <tr>
                    @foreach ($table['groups'] as $group)
                        @if ($group['label'] !== null)
                            @for ($i = $group['start']; $i < $group['start'] + $group['span']; $i++)
                                <th style="width: {{ $table['widths'][$i] }}%">{{ $table['columns'][$i]['label'] }}</th>
                            @endfor
                        @endif
                    @endforeach
                </tr>
            @endif
        </thead>
        <tbody>
            @forelse ($chunk as $index => $row)
                <tr>
                    <td class="no">{{ $index + 1 }}</td>
                    @foreach ($row as $i => $cell)
                        <td class="{{ $table['columns'][$i]['align'] }}{{ $table['columns'][$i]['nowrap'] ? ' nw' : '' }}">{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td class="empty" colspan="{{ count($table['columns']) + 1 }}">{{ $table['emptyText'] }}</td></tr>
            @endforelse
            @if ($loop->last && $table['totals'] !== null)
                <tr class="total">
                    @php($labelPlaced = false)
                    @php($span = 1)
                    @foreach ($table['totals'] as $i => $total)
                        @if ($total === null && ! $labelPlaced)
                            @php($span++)
                            @continue
                        @endif
                        @if (! $labelPlaced)
                            @php($labelPlaced = true)
                            <td colspan="{{ $span }}">TOTAL KESELURUHAN</td>
                        @endif
                        <td class="num">{{ $total }}</td>
                    @endforeach
                    @if (! $labelPlaced)
                        <td colspan="{{ $span }}">TOTAL KESELURUHAN</td>
                    @endif
                </tr>
            @endif
        </tbody>
    </table>
    @endforeach
@endforeach

@if ($report->notes !== [])
    <div class="notes">
        @foreach ($report->notes as $note)
            <p>{{ $note }}</p>
        @endforeach
    </div>
@endif

<table class="sign">
    <tr>
        <td>
            @if ($sign['approver'] !== null)
                <div>&nbsp;</div>
                @if ($sign['approver_lead'] !== '')
                    <div>{{ $sign['approver_lead'] }}</div>
                @else
                    <div>&nbsp;</div>
                @endif
                <div>{{ $sign['approver'] }}</div>
                <div class="space"></div>
                <div>( .................................... )</div>
            @endif
        </td>
        <td class="gap"></td>
        <td>
            <div>{{ $sign['place_date'] }}</div>
            <div>&nbsp;</div>
            <div>{{ $sign['title'] }},</div>
            <div class="space"></div>
            @if ($sign['name'] !== '')
                <div class="name">{{ $sign['name'] }}</div>
            @else
                <div>( .................................... )</div>
            @endif
        </td>
    </tr>
</table>

</body>
</html>

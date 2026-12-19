<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>{{ $report->title }}</title>
<style>
    @page { margin: 26px 28px 40px 28px; }
    * { box-sizing: border-box; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: {{ $compact ? '6.9pt' : ($landscape ? '7.6pt' : '8pt') }}; color: #1d2420; line-height: 1.3; }
    .kop { width: 100%; border-bottom: 2px solid #b8913a; padding-bottom: 6px; margin-bottom: 10px; }
    .kop td { vertical-align: bottom; }
    .kop .name { font-family: 'DejaVu Serif', serif; font-size: 15pt; font-weight: bold; color: #1f4d3a; letter-spacing: 0.2px; }
    .kop .contact { font-size: 7.5pt; color: #5f6b64; margin-top: 2px; }
    .kop .printed { text-align: right; font-size: 7pt; color: #5f6b64; white-space: nowrap; }
    h1 { font-family: 'DejaVu Serif', serif; font-size: 12.5pt; margin: 0 0 3px 0; color: #1a1a1a; }
    .meta { font-size: 8pt; color: #333; margin: 1px 0; }
    .meta b { color: #1f4d3a; }
    .summary { width: 100%; border-collapse: collapse; margin: 10px 0 4px 0; }
    .summary td { width: 25%; padding: 0 6px 6px 0; vertical-align: top; }
    .summary td.last { padding-right: 0; }
    .summary .box { background: #f7efd9; border-left: 3px solid #b8913a; padding: 5px 8px; }
    .summary .label { font-size: 6.8pt; color: #5f6b64; }
    .summary .value { font-size: 10.5pt; font-weight: bold; color: #1f4d3a; margin-top: 1px; white-space: nowrap; }
    h2 { page-break-after: avoid; font-size: 9.5pt; color: #1f4d3a; margin: 14px 0 5px 0; padding-bottom: 2px; border-bottom: 1px solid #d3dcd6; }
    table.data { width: 100%; border-collapse: collapse; margin-top: 8px; table-layout: fixed; }
    table.data.cont { margin-top: 0; page-break-before: always; }
    table.data thead { display: table-header-group; }
    table.data tr { page-break-inside: avoid; }
    table.data th { background: #1f4d3a; color: #fff; font-weight: bold; text-align: left; padding: 4px {{ $compact ? '3px' : '5px' }}; border: 0.5px solid #1f4d3a; border-bottom: 1.5px solid #b8913a; font-size: {{ $compact ? '6.6pt' : '7.2pt' }}; }
    table.data td { padding: 3px {{ $compact ? '3px' : '5px' }}; border: 0.5px solid #d3dcd6; vertical-align: top; overflow: hidden; word-wrap: break-word; }
    table.data tbody tr:nth-child(even) td { background: #f3f6f4; }
    table.data .num { text-align: right; white-space: nowrap; }
    table.data .mid { text-align: center; white-space: nowrap; }
    table.data .nw { white-space: nowrap; }
    table.data th, table.data th.num, table.data th.mid { white-space: normal; }
    table.data th.num { text-align: right; }
    table.data th.mid { text-align: center; }
    table.data tbody tr.total td { background: #f7efd9; font-weight: bold; border-top: 1.5px solid #b8913a; border-bottom: 1.5px solid #b8913a; }
    table.data td.empty { text-align: center; color: #5f6b64; font-style: italic; padding: 10px; }
    table.data td.no, table.data th.no { text-align: right; color: #5f6b64; padding-left: 2px; padding-right: 4px; }
    table.data th.no { color: #c9dccf; }
    .notes { margin-top: 10px; font-size: 7pt; color: #5f6b64; }
    .notes p { margin: 1px 0; }
    .sign { width: 100%; margin-top: 22px; page-break-inside: avoid; }
    .sign td { width: 50%; text-align: center; vertical-align: top; font-size: 8pt; }
    .sign .space { height: 52px; }
    .sign .name { font-weight: bold; text-decoration: underline; }
    .sign .line { color: #5f6b64; }
</style>
</head>
<body>

<table class="kop">
    <tr>
        <td>
            <div class="name">{{ $head['cooperative'] }}</div>
            @php($contact = array_values(array_filter([$head['store'], $head['address'], $head['phone'] !== '' ? 'Telp. '.$head['phone'] : ''])))
            @if ($contact !== [])
                <div class="contact">{{ implode(' · ', $contact) }}</div>
            @endif
        </td>
        <td class="printed">Dicetak {{ $printedAt }}@if ($report->printedBy)<br>oleh {{ $report->printedBy }}@endif</td>
    </tr>
</table>

<h1>{{ $report->title }}</h1>
@if ($report->period)
    <div class="meta"><b>Periode:</b> {{ $report->period }}</div>
@endif
@if ($report->filters !== [])
    <div class="meta"><b>Filter:</b>
        @foreach ($report->filters as $label => $value){{ $label }}: {{ $value }}@if (! $loop->last); @endif @endforeach
    </div>
@endif

@if ($summary !== [])
    @foreach (array_chunk($summary, 4) as $chunk)
        <table class="summary">
            <tr>
                @foreach ($chunk as $item)
                    <td class="{{ $loop->index === 3 ? 'last' : '' }}"><div class="box"><div class="label">{{ $item['label'] }}</div><div class="value">{{ $item['value'] }}</div></div></td>
                @endforeach
                @for ($i = count($chunk); $i < 4; $i++)
                    <td></td>
                @endfor
            </tr>
        </table>
    @endforeach
@endif

@foreach ($tables as $table)
    @if (count($tables) > 1)
        <h2>{{ $table['title'] }}</h2>
    @endif
    @foreach ($table['chunks'] as $chunk)
    <table class="data{{ $loop->first ? '' : ' cont' }}">
        <thead>
            <tr>
                <th class="no" style="width: 3%">No</th>
                @foreach ($table['columns'] as $i => $column)
                    <th class="{{ $column['align'] }}" style="width: {{ $table['widths'][$i] }}%">{{ $column['label'] }}</th>
                @endforeach
            </tr>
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
                    <td class="no"></td>
                    @php($labelPlaced = false)
                    @foreach ($table['totals'] as $i => $total)
                        @if ($total !== null)
                            <td class="num">{{ $total }}</td>
                        @elseif (! $labelPlaced)
                            @php($labelPlaced = true)
                            <td>TOTAL</td>
                        @else
                            <td></td>
                        @endif
                    @endforeach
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
            <div>&nbsp;</div>
            <div>Dibuat oleh,</div>
            <div class="space"></div>
            @if ($report->printedBy)
                <div class="name">{{ $report->printedBy }}</div>
            @else
                <div class="line">(..............................................)</div>
            @endif
        </td>
        <td>
            <div>{{ $signDate }}</div>
            <div>Mengetahui,@if ($head['signer_title'] !== '') {{ $head['signer_title'] }}@endif</div>
            <div class="space"></div>
            @if ($head['signer_name'] !== '')
                <div class="name">{{ $head['signer_name'] }}</div>
            @else
                <div class="line">(..............................................)</div>
            @endif
        </td>
    </tr>
</table>

</body>
</html>

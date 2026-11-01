<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $reportName }} {{ $reports[0]['meta']['calendar_year'] }}</title>
    <style>
        @page { margin: 24px 18px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #1f2937; }
        h1 { font-size: 15px; margin: 0 0 2px; color: #0f766e; }
        .meta { font-size: 8px; color: #4b5563; margin-bottom: 2px; }
        .meta div { line-height: 1.6; }
        .official {
            display: inline-block; margin: 4px 0 8px; padding: 3px 8px;
            background: #ecfdf5; border: 1px solid #6ee7b7; border-radius: 3px;
            font-size: 8px; color: #065f46;
        }
        table { width: 100%; border-collapse: collapse; table-layout: auto; }
        thead th {
            background: #0f766e; color: #fff; text-align: left; font-size: 7.5px;
            padding: 4px; border: 1px solid #0b5e58; text-transform: uppercase;
        }
        tbody td { padding: 3px 4px; border: 1px solid #d6dee8; font-size: 7.5px; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .num { text-align: right; }
        tfoot td { padding: 4px; font-size: 7.5px; color: #6b7280; border: 0; }
    </style>
</head>
<body>
    @foreach ($reports as $index => $built)
        @php($meta = $built['meta'])
        @php($columns = $built['columns'])
        @php($rows = $built['rows'])
        <div @if ($index > 0) style="page-break-before: always;" @endif>
            <h1>{{ $reportName }}@if (count($reports) > 1) — {{ $meta['barangay'] }}@endif</h1>
            <div class="meta">
                <div>Calendar Year: <b>{{ $meta['calendar_year'] }}</b></div>
                <div>Barangay: <b>{{ $meta['barangay'] }}</b></div>
                <div>Purok: <b>{{ $meta['purok'] }}</b></div>
                <div>Name of BHW: <b>{{ $meta['bhw'] }}</b></div>
                <div>Name of Midwife: <b>{{ $meta['midwife'] ?? '—' }}</b></div>
            </div>
            <div class="official">Official records received by PHN · Generated {{ $meta['generated_at'] }}</div>

            <table>
                <thead>
                    <tr>
                        <th style="width:26px">#</th>
                        @foreach ($columns as $c)
                            <th>{{ $c[1] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $i => $row)
                        <tr>
                            <td class="num">{{ $i + 1 }}</td>
                            @foreach ($columns as $c)
                                <td>{{ $row[$c[0]] ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($columns) + 1 }}">No official records for these filters.</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr><td colspan="{{ count($columns) + 1 }}">{{ count($rows) }} record(s)</td></tr>
                </tfoot>
            </table>
        </div>
    @endforeach
</body>
</html>
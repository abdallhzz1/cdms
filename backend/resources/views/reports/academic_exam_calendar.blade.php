@php
    $arabic = new \ArPHP\I18N\Arabic();
    $shape = fn ($text) => preg_match('/\p{Arabic}/u', (string) $text) ? $arabic->utf8Glyphs((string) $text, 10000, false, false) : (string) $text;
    $tr = fn ($key) => $shape(__('academic_calendar.'.$key, [], $locale));
    // Data URLs avoid platform-dependent file URI handling, including Windows
    // drive letters. The trusted, bundled fonts are embedded without network I/O.
    $fontUrl = fn ($path) => 'data:font/ttf;base64,'.base64_encode(file_get_contents($path));
@endphp
<!doctype html>
<html lang="{{ $locale }}" dir="ltr">
<head><meta charset="utf-8"><style>
    @font-face { font-family: Calendar; src: url('{{ $fontUrl(resource_path('fonts/amiri/Amiri-Regular.ttf')) }}') format('truetype'); font-weight: normal; }
    @font-face { font-family: Calendar; src: url('{{ $fontUrl(resource_path('fonts/amiri/Amiri-Bold.ttf')) }}') format('truetype'); font-weight: bold; }
    @page { size: A4 portrait; margin: 12mm 16mm; }
    body { font-family: Calendar, "DejaVu Sans", sans-serif; color: #000; font-size: 10pt; line-height: 1; margin: 0; direction: ltr; }
    table { width: 100%; border-collapse: collapse; direction: ltr; }
    th, td { border: .6pt solid #000; padding: 1pt 4pt; text-align: center; vertical-align: middle; overflow-wrap: break-word; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    th { font-weight: bold; background: #fff; }
    .title { font-size: 12pt; line-height: 1.15; padding: 5pt; }
    .date { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; direction: ltr; white-space: nowrap; }
    .entry { margin: 0; padding: 0; }
</style>@include('reports.partials.branding-style')
</head>
<body>
@include('reports.partials.letterhead')
<table>
    <colgroup><col style="width:27%"><col style="width:30%"><col style="width:43%"></colgroup>
    <thead>
        <tr><th colspan="3" class="title">{{ $tr('pdf_title') }} {{ $year->code }}<br>{{ $tr('clinical_department') }}@if($level !== 'all') - {{ $tr($level) }}@endif</th></tr>
        <tr><th style="width:27%">{{ $tr('date') }}</th><th style="width:30%">{{ $tr('day') }}</th><th style="width:43%">{{ $tr('event') }}</th></tr>
    </thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
            <td class="date">{{ $row['date_label'] }}</td>
            @if($row['show_day'])<td>{{ $shape($row['day_label']) }}</td>@endif
            <td @if(!$row['show_day'])colspan="2"@endif>
                @foreach($row['events'] as $event)
                    @foreach(explode("\n", $event['name']) as $line)<div class="entry">{{ $shape($line) }}</div>@endforeach
                @endforeach
            </td>
        </tr>
    @empty
        <tr><td colspan="3">{{ $tr('empty') }}</td></tr>
    @endforelse
    </tbody>
</table>
</body></html>

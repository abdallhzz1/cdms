@php
    $ar = $locale === 'ar';
    $shape = fn ($value) => \App\Support\ArabicPdfText::visual($value === null || $value === '' ? '—' : $value);
    $summaryHeadings = $ar
        ? ['المشرف السريري', 'عدد الأسابيع', 'عدد الأيام', 'الأسابيع حسب الفترة', 'مراكز التدريب']
        : ['Clinical supervisor', 'Weeks', 'Days', 'Weeks by period', 'Training sites'];
    $detailHeadings = $ar
        ? ['المشرف السريري', 'الفترة السريرية', 'الأسبوع', 'اليوم', 'التاريخ', 'مركز التدريب', 'المساق']
        : ['Clinical supervisor', 'Clinical period', 'Week', 'Day', 'Date', 'Training site', 'Course'];
@endphp
<!doctype html>
<html lang="{{ $locale }}" dir="{{ $ar ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-size: 10px; line-height: 1.5; direction: {{ $ar ? 'rtl' : 'ltr' }}; }
        h1 { margin: 0 0 4px; text-align: center; font-size: 18px; }
        .scope { margin: 0 0 16px; text-align: center; font-size: 11px; }
        h2 { margin: 17px 0 7px; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; direction: ltr; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { border: 1px solid #777; padding: 5px 6px; vertical-align: top; text-align: {{ $ar ? 'right' : 'left' }}; overflow-wrap: break-word; }
        th { font-weight: bold; background: #f2f2f2; }
        .number { text-align: center; white-space: nowrap; }
        .note { margin-top: 13px; font-size: 9px; }
    </style>
    @include('reports.partials.branding-style')
</head>
<body>
    @include('reports.partials.letterhead')
    <h1>{{ $shape($title) }}</h1>
    <p class="scope">{{ $shape($scope) }}</p>

    <h2>{{ $shape($ar ? 'ملخص أسابيع المشرفين' : 'Supervisor weeks summary') }}</h2>
    <table>
        <thead><tr>@foreach($ar ? array_reverse($summaryHeadings) : $summaryHeadings as $heading)<th>{{ $shape($heading) }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($summaryRows as $row)
                <tr>@foreach($ar ? array_reverse($row, true) : $row as $index => $value)<td class="{{ $index === 1 || $index === 2 ? 'number' : '' }}">{{ $shape($value) }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="5">{{ $shape($ar ? 'لا توجد تكليفات منشورة في الفترة المختارة.' : 'No published assignments in the selected period.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    @if(count($detailRows))
        <h2>{{ $shape($ar ? 'تفصيل أيام العمل والمراكز' : 'Duty days and training sites') }}</h2>
        <table>
            <thead><tr>@foreach($ar ? array_reverse($detailHeadings) : $detailHeadings as $heading)<th>{{ $shape($heading) }}</th>@endforeach</tr></thead>
            <tbody>@foreach($detailRows as $row)<tr>@foreach($ar ? array_reverse($row) : $row as $value)<td>{{ $shape($value) }}</td>@endforeach</tr>@endforeach</tbody>
        </table>
    @endif
    <p class="note">{{ $shape($ar ? 'البيانات من التوزيع السريري المنشور؛ لا تثبت الحضور الفعلي أو اعتماد الصرف.' : 'Based on the published clinical distribution; this does not confirm attendance or approve payment.') }}</p>
</body>
</html>

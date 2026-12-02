@php
    $ar = $locale === 'ar';
    $arabic = new \ArPHP\I18N\Arabic();
    $text = fn ($v) => preg_match('/\p{Arabic}/u', (string) $v) ? $arabic->utf8Glyphs((string) $v, 10000, false, false) : (string) $v;
    $tr = fn ($a, $e) => $text($ar ? $a : $e);
@endphp
<!doctype html><html lang="{{ $locale }}" dir="{{ $ar ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8">
<style>body{font-size:13px;line-height:1.6;text-align:{{ $ar ? 'right' : 'left' }}}h1{text-align:center;font-size:18px;margin:0 0 10px}h2{font-size:14px;border-bottom:1px solid #777;page-break-after:avoid;margin:16px 0 5px}p{white-space:pre-wrap;margin:4px 0}table{width:100%;border-collapse:collapse;direction:ltr}td,th{border:1px solid #777;padding:6px;text-align:{{ $ar ? 'right' : 'left' }}}.meta{text-align:center;font-size:11px}.page:after{content:counter(page)}.footer{position:fixed;bottom:-28px;left:0;right:0;text-align:center;font-size:10px}</style>
@include('reports.partials.branding-style')
</head><body>@include('reports.partials.letterhead')
<h1>{{ $tr('محضر اجتماع', 'Meeting minutes') }}</h1>
<p class="meta">{{ $text($meeting->meeting_type) }}<br>{{ $meeting->minutes_number }} — {{ $meeting->meeting_date->format('Y-m-d') }}@if($meeting->meeting_time) — {{ substr($meeting->meeting_time, 0, 5) }}@endif</p>
@foreach([[$ar ? 'المكان' : 'Location', $meeting->location], [$ar ? 'رئيس الجلسة' : 'Chairperson', $meeting->chairperson], [$ar ? 'الحضور' : 'Attendees', $meeting->attendees], [$ar ? 'المعتذرون والغائبون' : 'Absentees', $meeting->absentees], [$ar ? 'جدول الأعمال' : 'Agenda', $meeting->agenda], [$ar ? 'ملخص النقاش' : 'Discussion summary', $meeting->discussion_summary], [$ar ? 'خلاصة القرارات' : 'Decisions summary', $meeting->decisions_summary], [$ar ? 'مسؤول المتابعة' : 'Implementation owner', $meeting->implementation_owner]] as [$label, $value])
@if(filled($value))<h2>{{ $text($label) }}</h2>@foreach(explode("\n", (string) $value) as $line)<p>{{ $text($line) }}</p>@endforeach @endif
@endforeach
@if($meeting->actionItems->isNotEmpty())<h2>{{ $tr('القرارات والتكليفات', 'Decisions and action items') }}</h2>
@foreach($meeting->actionItems as $item)<p>{{ $loop->iteration }}. {{ $text($item->description) }}@if($item->responsible) — {{ $text($item->responsible) }}@endif @if($item->due_date) — {{ substr($item->due_date, 0, 10) }}@endif</p>@endforeach @endif
<p class="meta">{{ $tr('حالة المحضر:', 'Minutes status:') }} {{ $text($ar ? (['held'=>'محفوظ','draft'=>'مسودة','scheduled'=>'مجدول','minutes_draft'=>'قيد الاعتماد','approved'=>'معتمد','cancelled'=>'ملغى'][$meeting->status] ?? $meeting->status) : $meeting->status) }}</p>
<div class="footer">{{ $tr('صفحة', 'Page') }} <span class="page"></span></div>
</body></html>

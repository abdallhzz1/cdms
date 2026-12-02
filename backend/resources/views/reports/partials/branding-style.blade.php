<style>
    @font-face { font-family: CDMSReport; font-weight:400; src:url('data:font/ttf;base64,{{ base64_encode(file_get_contents(resource_path('fonts/amiri/Amiri-Regular.ttf'))) }}') format('truetype'); }
    @font-face { font-family: CDMSReport; font-weight:700; src:url('data:font/ttf;base64,{{ base64_encode(file_get_contents(resource_path('fonts/amiri/Amiri-Bold.ttf'))) }}') format('truetype'); }
    @page { margin:175px 36px 48px; }
    body { margin:0; color:#000 !important; font-family:CDMSReport, 'DejaVu Sans', sans-serif !important; }
    h1,h2,h3,p,th,td,.meta,.subject,.summary,.message,.body,.month-title,.site-title { color:#000 !important; background-color:#fff !important; border-color:#777 !important; }
    th { background-color:#f2f2f2 !important; }
    .cdms-letterhead { position:fixed; top:-150px; left:0; right:0; text-align:center; height:135px; }
    .cdms-letterhead img { width:640px; max-width:100%; }
    tr { page-break-inside:avoid; }
    thead { display:table-header-group; }
</style>

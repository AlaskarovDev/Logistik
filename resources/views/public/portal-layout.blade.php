<!doctype html>
<html lang="az">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} — {{ $company }}</title>
    <style>
        :root { --bg:#f4f6f9; --card:#fff; --text:#0f172a; --muted:#5b6b82; --line:#dfe5ec; --brand:#1d4ed8; --bad:#b91c1c; }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--bg); color:var(--text); font:16px/1.5 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
        main { max-width:720px; margin:0 auto; padding:16px 16px 96px; }
        header { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:12px; margin-bottom:16px; }
        h1 { font-size:20px; margin:0; } h2 { font-size:16px; margin:20px 0 8px; }
        .muted { color:var(--muted); font-size:14px; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:14px 16px; margin-bottom:10px; }
        .row { display:flex; justify-content:space-between; gap:12px; align-items:center; }
        .btn { display:inline-block; background:var(--brand); color:#fff; border:0; border-radius:10px; padding:11px 18px; font:600 15px/1.2 inherit; text-decoration:none; cursor:pointer; min-height:44px; }
        .link { color:var(--brand); }
        .chip { border-radius:999px; padding:3px 10px; font-size:13px; font-weight:600; background:#e8edf5; white-space:nowrap; }
        .chip-success { background:#dcfce7; color:#166534; } .chip-warning { background:#fef3c7; color:#92400e; }
        .chip-danger { background:#fee2e2; color:#991b1b; } .chip-info { background:#dbeafe; color:#1e40af; }
        summary { cursor:pointer; padding:6px 0; color:var(--brand); font-size:14px; }
        ul { margin:0; padding-left:18px; }
        input, textarea { font:inherit; border:1px solid #b9c4d2; border-radius:8px; padding:9px 11px; width:100%; background:#fff; color:inherit; }
        input:focus-visible, textarea:focus-visible, .btn:focus-visible, a:focus-visible, summary:focus-visible { outline:3px solid #93c5fd; outline-offset:1px; }
        label { display:block; font-size:14px; font-weight:600; margin-bottom:4px; }
        .note { border-radius:10px; padding:12px 14px; margin-bottom:12px; }
        .ok { background:#dcfce7; color:#14532d; } .err { background:#fee2e2; color:#7f1d1d; }
    </style>
</head>
<body><main>@yield('body')</main></body>
</html>

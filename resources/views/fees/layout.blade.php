<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>@yield('title') | {{ $record->school_name }}</title>
    <style>
        @page { size: A4; margin: 15mm; }
        * { box-sizing: border-box; }
        body { max-width: 760px; margin: 25px auto; padding: 12px; color: #14213b; background: #f4f6fb; font: 16px/1.5 system-ui, sans-serif; overflow-wrap: anywhere; }
        main { padding: clamp(15px, 5vw, 42px); border: 1px solid #d9dfeb; border-radius: 12px; background: white; }
        header { border-bottom: 2px solid #263857; margin-bottom: 18px; padding-bottom: 15px; }
        h1, h2 { line-height: 1.17; margin: 6px 0; }
        h1 { font-size: 27px; } h2 { font-size: 17px; }
        p { margin: 6px 0; } small, .muted { color: #47536c; } .label { font-size: 12px; text-transform: uppercase; letter-spacing: .1em; }
        dl { display: grid; grid-template-columns: max-content 1fr; row-gap: 3px; column-gap: 15px; margin: 0 0 18px; }
        dt { color: #47536c; } dd { margin: 0; font-weight: 600; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { padding: 7px 5px; border-bottom: 1px solid #d9dfeb; text-align: left; }
        tr > :last-child { text-align: right; font-variant-numeric: tabular-nums; width: 38%; }
        tfoot th, tfoot td { font-weight: 700; } .totals { margin-top: 20px; }
        footer { font-size: 13px; color: #47536c; margin-top: 22px; }
        @media (max-width: 380px) { body { padding: 6px; } dl { grid-template-columns: 1fr; row-gap: 1px; } dd { margin-bottom: 4px; } }
        @media print { body { padding: 0; margin: 0; max-width: none; background: white; color: black; font-size: 12pt; } main { padding: 0; border: 0; } .screen-only { display: none; } tr { break-inside: avoid; } thead { display: table-header-group; } }
    </style>
    @if ($forPdf ?? false)
        <style>
            body { max-width: none; margin: 0; padding: 0; font: 10pt/1.45 "DejaVu Sans", sans-serif; }
            main { padding: 0; border: 0; }
            h1 { font-size: 18pt; }
            .label { font-size: 8.5pt; }
            dl { display: block; margin-bottom: 10pt; }
            dt { float: left; clear: left; width: 116pt; font-size: 9pt; }
            dd { display: block; margin: 0 0 2pt 122pt; font-size: 9pt; }
            table { clear: both; table-layout: fixed; }
            thead { display: table-header-group; }
            th, td { padding: 4pt; word-wrap: break-word; }
            tr { page-break-inside: avoid; }
            .totals { page-break-inside: avoid; }
            footer { font-size: 8pt; }
            .screen-only { display: none; }
        </style>
    @endif
</head>
<body>
<main>
    <header>
        <p class="label">@yield('label')</p>
        <h1>{{ $record->school_name }}</h1>
        <p class="muted">@yield('reference')</p>
    </header>
    @yield('body')
    <footer>
        @yield('note')
        <p class="screen-only">Use your browser’s Print command to print or save this document.</p>
    </footer>
</main>
</body>
</html>

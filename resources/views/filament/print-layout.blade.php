{{-- A sheet to print, without the panel around it: light whatever the panel's scheme, A4 upright --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title ?? '' }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 16mm 14mm 18mm;

            @bottom-right { content: counter(page) " / " counter(pages); font: 9pt system-ui, sans-serif; color: #57534e; }
        }

        :root { color-scheme: light; }

        * { box-sizing: border-box; }

        html, body { margin: 0; padding: 0; }

        body {
            background: #e7e5e4;
            color: #1c1917;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 14px;
            line-height: 1.45;
        }

        .impersonation { margin: 0; padding: 10px 16px; background: #b45309; color: #ffffff; font-weight: 600; }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px 24px;
            align-items: end;
            padding: 12px 16px;
            background: #ffffff;
            border-bottom: 1px solid #d6d3d1;
        }

        .toolbar .choice p { margin: 0 0 4px; font-size: 13px; color: #57534e; }

        .toolbar .choice div, .toolbar .actions { display: flex; flex-wrap: wrap; gap: 8px; }

        .toolbar .actions { margin-left: auto; }

        .toolbar a, .toolbar button {
            display: inline-flex;
            align-items: center;
            min-height: 40px;
            padding: 6px 14px;
            border: 1px solid #78716c;
            border-radius: 8px;
            background: #ffffff;
            color: #1c1917;
            font: inherit;
            text-decoration: none;
            cursor: pointer;
        }

        .toolbar a[aria-current] { background: #e7e5e4; border: 2px solid #1c1917; font-weight: 600; }

        .toolbar button { background: #1c1917; border-color: #1c1917; color: #ffffff; font-weight: 600; }

        .toolbar a:focus-visible, .toolbar button:focus-visible { outline: 3px solid #2563eb; outline-offset: 2px; }

        .stage { padding: 24px 12px; }

        .sheet {
            position: relative;
            max-width: 210mm;
            margin: 0 auto;
            padding: 16mm 14mm;
            background: #ffffff;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.15);
            overflow-wrap: anywhere;
        }

        .sheet header { border-bottom: 2px solid #1c1917; padding-bottom: 10px; margin-bottom: 20px; }

        .sheet header p { margin: 4px 0 0; }

        .site { font-size: 13px; letter-spacing: 0.02em; text-transform: uppercase; color: #44403c; }

        .draft { display: inline-block; padding: 1px 10px; border: 2px solid #1c1917; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; }

        .draft-mark { display: none; }

        h1 { margin: 4px 0 0; font-size: 24px; line-height: 1.25; }

        h2 { margin: 28px 0 10px; font-size: 18px; line-height: 1.3; break-after: avoid; }

        h3 { margin: 18px 0 8px; font-size: 15px; line-height: 1.3; break-after: avoid; }

        .written { margin: 0 0 12px; white-space: pre-line; orphans: 3; widows: 3; }

        .help { margin: 0 0 8px; color: #57534e; }

        .why { margin: 14px 0 0; }

        dl { margin: 0; }

        dl.figures { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 14px 20px; }

        dl.figures div { break-inside: avoid; }

        dl.figures dt, dl.lines dt { font-size: 13px; color: #44403c; }

        dl.figures dd { margin: 0; }

        dl.figures .value { font-size: 20px; font-weight: 700; line-height: 1.25; }

        dl.figures .small { font-size: 12px; color: #57534e; }

        dl.lines { margin-top: 14px; }

        dl.lines div { margin-top: 8px; break-inside: avoid; }

        dl.lines dd { margin: 0; }

        table { width: 100%; border-collapse: collapse; table-layout: fixed; }

        thead { display: table-header-group; }

        tr { break-inside: avoid; }

        th, td { padding: 6px 6px; border-bottom: 1px solid #d6d3d1; text-align: left; vertical-align: top; }

        thead th { font-size: 11.5px; border-bottom: 1px solid #1c1917; overflow-wrap: normal; }

        tbody th { font-weight: 400; }

        .when { width: 17%; }

        /* No figure is ever broken in two, only the words next to it go to another line */
        .number, .told, .value { overflow-wrap: normal; }

        .number { width: 8%; text-align: right; }

        td.number { font-size: 12.5px; padding-inline: 4px; }

        .number.wide { width: 11%; }

        .number.unknown { text-align: center; }

        .told { width: 22%; }

        .told.wide { width: 34%; }

        .title { display: block; font-weight: 700; }

        .detail { display: block; font-size: 12.5px; color: #44403c; white-space: pre-line; }

        .notes { margin-top: 28px; padding-top: 10px; border-top: 1px solid #a8a29e; font-size: 13px; }

        .notes h2 { margin-top: 0; font-size: 15px; }

        .notes p { margin: 0 0 6px; break-inside: avoid; }

        .signatures { margin-top: 32px; break-inside: avoid; }

        .signatures p { margin: 0; }

        .signatures .spaces { display: grid; grid-template-columns: 1fr 1fr; gap: 20px 32px; margin-top: 18px; }

        .signatures .space { min-height: 36mm; display: flex; flex-direction: column; justify-content: space-between; break-inside: avoid; }

        .signatures .line { border-top: 1px solid #1c1917; padding-top: 4px; font-size: 12px; color: #44403c; }

        @media screen and (max-width: 900px) {
            .sheet { padding: 28px 24px; }
        }

        @media screen and (max-width: 720px) {
            .toolbar .actions { margin-left: 0; }

            .sheet { padding: 20px 14px; }

            .signatures .spaces { grid-template-columns: 1fr; }

            /* One under another, each figure with its name */
            table, tbody, tr, th, td { display: block; }

            thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }

            tr { padding: 10px 0; border-bottom: 1px solid #a8a29e; }

            tbody th, tbody td, .when, .number, .number.wide, .number.unknown, .told, .told.wide { width: auto; padding: 2px 0; border: 0; text-align: left; }

            tbody td.number { display: inline-block; margin-right: 16px; }

            td.number::before, td.told::before { content: attr(data-label) ": "; color: #44403c; }
        }

        @media print {
            body { background: #ffffff; font-size: 10.5pt; }

            .toolbar, .impersonation { display: none; }

            .stage { padding: 0; }

            .sheet { max-width: none; padding: 0; box-shadow: none; }

            .annex { break-before: page; }

            /* Fixed, so the browser repeats it on every sheet; behind nothing and over nothing that is read */
            .draft-mark {
                display: block;
                position: fixed;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%) rotate(-45deg);
                font-size: 96pt;
                white-space: nowrap;
                font-weight: 800;
                line-height: 1;
                text-transform: uppercase;
                color: rgba(28, 25, 23, 0.1);
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                pointer-events: none;
            }
        }
    </style>
</head>
<body>
    {{ $slot }}
</body>
</html>

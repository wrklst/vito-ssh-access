<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($refresh)
        <meta http-equiv="refresh" content="4">
    @endif
    @if ($embed)
        <script>
            // Tell Vito's page around this frame that the numbers may have changed.
            window.parent !== window && window.parent.postMessage('ssh-access:changed', location.origin);
        </script>
        <style>body { background: transparent !important; } main { padding-top: 20px !important; }</style>
    @endif
    <title>{{ $title }} · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        // Vito keeps the chosen appearance in the browser; what the server knows of it can be out of date.
        (() => {
            let mode = '{{ $appearance ?? 'system' }}';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            let dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            @if ($embed)
                // Inside Vito's page, that page decides, also when the appearance is switched while this is open.
                try {
                    const theirs = window.parent.document.documentElement;
                    dark = theirs.classList.contains('dark');
                    new MutationObserver(() => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark')))
                        .observe(theirs, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
            @endif
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff;
            --warn-bg: #fef3c7; --warn-text: #92400e; --ok-bg: #dcfce7; --ok-text: #166534; --bad-bg: #fee2e2; --bad-text: #991b1b; --info-bg: #e0f2fe; --info-text: #075985; --row: #f4f4f5; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b;
            --warn-bg: #451a03; --warn-text: #fcd34d; --ok-bg: #052e16; --ok-text: #86efac; --bad-bg: #450a0a; --bad-text: #fca5a5; --info-bg: #082f49; --info-text: #7dd3fc; --row: #1f1f23; }
        * { box-sizing: border-box; }
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; }
        main { max-width: 1240px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 16px; font-weight: 600; margin: 32px 0 0; }
        h3 { font-size: 14px; font-weight: 600; margin: 0; }
        p { margin: 0; }
        a { color: inherit; }
        code, .mono { font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; overflow-wrap: anywhere; }
        .muted { color: var(--muted); }
        .small { font-size: 12px; }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn-small { height: 26px; padding: 0 8px; font-size: 12px; }
        .btn-danger { color: var(--bad-text); }
        .btn:focus-visible, summary:focus-visible, .tabs a:focus-visible, select:focus-visible, input:focus-visible, textarea:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        select, input[type="text"], textarea { padding: 0 8px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; }
        select, input[type="text"] { height: 34px; }
        select.small-field, input.small-field { height: 26px; font-size: 12px; padding: 0 4px; }
        textarea { width: 100%; padding: 8px; min-height: 76px; font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; }
        label { display: block; font-weight: 500; margin-bottom: 4px; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--info-bg); color: var(--info-text); }
        .notice.error { background: var(--bad-bg); color: var(--bad-text); }
        .notice.warning { background: var(--warn-bg); color: var(--warn-text); }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 24px; }
        .tabs a { padding: 6px 12px; border-radius: 6px; text-decoration: none; font-weight: 500; color: var(--muted); border: 1px solid transparent; }
        .tabs a[aria-current="page"] { background: var(--card); color: var(--text); border-color: var(--border); }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; margin-top: 12px; overflow: hidden; }
        .card.pad { padding: 14px; }
        .scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 9px 14px; text-align: left; vertical-align: top; border-top: 1px solid var(--border); }
        thead th { border-top: 0; font-size: 12px; font-weight: 500; color: var(--muted); background: var(--row); white-space: nowrap; }
        thead th a { color: var(--text); font-weight: 600; font-size: 13px; }
        tbody th { font-weight: 500; min-width: 200px; }
        td.cell { min-width: 170px; }
        .grant { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 6px; margin-bottom: 6px; }
        .grant.found code { border-bottom: 1px dashed var(--warn-text); }
        .grant form, .inline { display: inline-flex; gap: 4px; align-items: center; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 500; white-space: nowrap; }
        .warn { background: var(--warn-bg); color: var(--warn-text); }
        .ok { background: var(--ok-bg); color: var(--ok-text); }
        .bad { background: var(--bad-bg); color: var(--bad-text); }
        .info { background: var(--info-bg); color: var(--info-text); }
        .plain { background: var(--row); color: var(--muted); }
        .error-text { color: var(--bad-text); font-size: 12px; flex-basis: 100%; overflow-wrap: anywhere; }
        .account-head { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; justify-content: space-between; padding: 10px 14px; background: var(--row); }
        .fields { display: grid; grid-template-columns: minmax(180px, 1fr) minmax(280px, 3fr) auto; gap: 12px; align-items: end; }
        .empty { padding: 32px 20px; text-align: center; }
        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
        [hidden] { display: none !important; }
        .num { font-variant-numeric: tabular-nums; }
        /* Lists that never get wider than the page: the columns share its width and their text wraps. */
        table.list { table-layout: fixed; }
        table.list th, table.list td { min-width: 0; overflow-wrap: anywhere; }
        table.list thead th { white-space: normal; }
        table.list tbody th { min-width: 0; }
        table.list tbody th a { font-weight: 600; }
        .server-line { margin-top: 16px; }
        .section-head { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: flex-end; justify-content: space-between; margin-top: 32px; }
        .section-head h2 { margin: 0; }
        .filter { display: flex; flex-wrap: wrap; gap: 8px; flex: 1 1 280px; max-width: 520px; }
        .filter input { flex: 1 1 200px; min-width: 0; height: 34px; padding: 0 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; }
        .key { margin-top: 16px; }
        .key-head { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: flex-start; justify-content: space-between; padding: 12px 14px; }
        .key-about { flex: 1 1 320px; min-width: 0; }
        .key-about h3 { font-size: 16px; overflow-wrap: anywhere; }
        .key-about .summary { margin-top: 6px; font-weight: 500; }
        .key .list thead th { border-top: 1px solid var(--border); }
        .grant:last-child { margin-bottom: 0; }
        .key-note { padding: 8px 14px; border-top: 1px solid var(--border); }
        .grant-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-top: 1px solid var(--border); background: var(--row); }
        .grant-form label { margin: 0; }
        .grant-form select { height: 28px; font-size: 13px; min-width: 0; max-width: 100%; flex: 0 1 260px; }
        select, input, textarea, button { max-width: 100%; }
        /* On a narrow window the cells of a row stand below each other, each under its heading. */
        @media (max-width: 720px) {
            table.list, table.list tbody, table.list tr, table.list th, table.list td { display: block; width: auto !important; }
            table.list thead { display: none; }
            table.list tbody tr { border-top: 1px solid var(--border); padding: 8px 0; }
            table.list tbody th, table.list tbody td { border-top: 0; padding: 3px 14px; }
            table.list td[data-label]::before { content: attr(data-label); display: block; font-size: 12px; color: var(--muted); }
            table.list td:empty { display: none; }
        }
        @media (max-width: 800px) { .fields { grid-template-columns: 1fr; } }
    </style>
</head>

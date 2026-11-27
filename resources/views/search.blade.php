<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>pgvector RAG — hybrid retrieval demo</title>
    <link rel="icon" href="data:,">
    <style>
        :root {
            color-scheme: light;
            --ink: #16181d;
            --muted: #5c6470;
            --line: #e3e6ec;
            --accent: #1f5eff;
            --card: #ffffff;
            --bg: #f6f7fa;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--ink);
            font: 15px/1.55 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        .wrap { max-width: 1040px; margin: 0 auto; padding: 40px 24px 80px; }
        h1 { font-size: 24px; margin: 0 0 6px; letter-spacing: -0.01em; }
        .lead { color: var(--muted); margin: 0 0 28px; }
        form { display: flex; gap: 10px; margin-bottom: 28px; }
        input[type=text] {
            flex: 1;
            padding: 12px 14px;
            border: 1px solid var(--line);
            border-radius: 10px;
            font: inherit;
            background: var(--card);
        }
        input[type=text]:focus { outline: 2px solid var(--accent); outline-offset: 1px; }
        button {
            padding: 12px 20px;
            border: 0;
            border-radius: 10px;
            background: var(--accent);
            color: #fff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }
        .error { color: #b42318; margin: -16px 0 20px; }
        .plan {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 22px;
        }
        .pill {
            border: 1px solid var(--line);
            background: var(--card);
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 12px;
            color: var(--muted);
        }
        .pill b { color: var(--ink); font-weight: 600; }
        table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--line); border-radius: 12px; overflow: hidden; }
        th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--line); vertical-align: top; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); background: #fbfbfd; }
        tr:last-child td { border-bottom: 0; }
        td.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .ch { display: inline-block; border-radius: 6px; padding: 1px 6px; font-size: 12px; margin-right: 4px; background: #eef2ff; color: #283593; }
        .ch.fts { background: #e7f6ec; color: #1b5e20; }
        .ch.intent { background: #fdf0e6; color: #8a4b00; }
        .ch.summary { background: #f1eefb; color: #4527a0; }
        .empty { color: var(--muted); }
        .setup {
            background: #fff8e6;
            border: 1px solid #f0d9a8;
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        .setup pre {
            margin: 10px 0 0;
            background: #1f2430;
            color: #e8ecf4;
            padding: 10px 12px;
            border-radius: 8px;
            overflow-x: auto;
            font-size: 13px;
        }
        footer { margin-top: 32px; color: var(--muted); font-size: 13px; }
        code { background: #eef0f4; padding: 1px 5px; border-radius: 5px; font-size: 13px; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>Hybrid retrieval over PostgreSQL pgvector</h1>
    <p class="lead">
        Turn planner → four channels (question, summary, intent, full text) → weighted reciprocal rank fusion.
        The corpus is the demo pump manual, seeded with <code>php artisan kb:demo</code>.
    </p>

    @if (! $dbReady)
        <div class="setup">
            <b>The database is not reachable.</b>
            This demo needs PostgreSQL with pgvector, and nothing is listening on the configured port yet.
            Start it, then reload this page:
            <pre>docker compose up --build
# or, with local PHP 8.3+:
make up &amp;&amp; make install</pre>
        </div>
    @elseif (! $schemaReady)
        <div class="setup">
            <b>Connected, but the schema is not migrated.</b>
            Create the tables, then reload:
            <pre>php artisan migrate --force</pre>
        </div>
    @elseif (! $corpusReady)
        <div class="setup">
            <b>The schema exists but the corpus is empty.</b>
            Seed and index the demo documents, then reload:
            <pre>php artisan kb:demo --fresh</pre>
        </div>
    @endif

    @if (session('setup_error'))
        <p class="error">{{ session('setup_error') }}</p>
    @endif

    @if ($dbReady && $schemaReady && $corpusReady)
        <form method="post" action="{{ route('kb.search') }}">
            @csrf
            <input type="text" name="question" value="{{ $question }}" placeholder="e.g. the pump stops after ten minutes and shows E21" autofocus>
            <button type="submit">Search</button>
        </form>
    @endif

    @error('question')
        <p class="error">{{ $message }}</p>
    @enderror

    @if ($plan !== null)
        <div class="plan">
            <span class="pill">kind <b>{{ $plan['kind'] }}</b></span>
            <span class="pill">intents <b>{{ implode(', ', $plan['intents']) ?: '—' }}</b></span>
            <span class="pill">knowledge <b>{{ $plan['knowledge'] }}</b></span>
            <span class="pill">strategy <b>{{ $plan['strategy'] }}</b></span>
            <span class="pill">scope <b>{{ $plan['scope_resolved'] }}</b></span>
            <span class="pill">query <b>{{ $plan['standalone_query'] }}</b></span>
            @if ($plan['intent_phrase'])
                <span class="pill">intent phrase <b>{{ $plan['intent_phrase'] }}</b></span>
            @endif
        </div>

        @if ($results->isEmpty())
            <p class="empty">No page card passed the similarity gate.</p>
        @else
            <table>
                <thead>
                <tr>
                    <th>#</th>
                    <th>Page card</th>
                    <th>Document</th>
                    <th>Page</th>
                    <th>Similarity</th>
                    <th>RRF score</th>
                    <th>Channels</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($results as $index => $row)
                    <tr>
                        <td class="num">{{ $index + 1 }}</td>
                        <td class="num">#{{ $row->pageCardId }}</td>
                        <td>{{ $row->documentName }}</td>
                        <td class="num">{{ $row->page }}</td>
                        <td class="num">{{ number_format($row->similarity, 3) }}</td>
                        <td class="num">{{ number_format($row->score, 5) }}</td>
                        <td>
                            @foreach ($row->origins as $origin)
                                <span class="ch {{ $origin }}">{{ $origin }}</span>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endif

    <footer>
        Without an OpenAI key the planner falls back to the raw question and the embedder is a local hashing provider —
        the retrieval path is the production one, only the model is replaced.
    </footer>
</div>
</body>
</html>

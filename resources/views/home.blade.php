<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Crew Booking API</title>
    <meta name="description" content="A GraphQL API for booking crew, equipment and rooms, which refuses double bookings even under concurrent requests. Laravel, Lighthouse, MySQL.">
    <style>
        :root {
            --bg: #fafaf9; --fg: #1c1917; --muted: #57534e; --line: #e7e5e4;
            --card: #ffffff; --accent: #c2410c; --accent-fg: #ffffff; --code: #f5f5f4;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0c0a09; --fg: #f5f5f4; --muted: #a8a29e; --line: #292524;
                --card: #1c1917; --accent: #fb923c; --accent-fg: #1c1917; --code: #292524;
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: var(--bg); color: var(--fg);
            font: 16px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        main { max-width: 760px; margin: 0 auto; padding: 56px 24px 40px; }
        h1 { font-size: 2.25rem; line-height: 1.2; margin: 0 0 12px; letter-spacing: -0.02em; }
        h2 { font-size: 1.15rem; margin: 40px 0 12px; }
        p { margin: 0 0 12px; }
        .lead { font-size: 1.15rem; color: var(--muted); }
        .lead strong { color: var(--fg); }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin: 24px 0 8px; }
        .btn {
            display: inline-block; padding: 10px 18px; border-radius: 8px; font-weight: 600;
            text-decoration: none; border: 1px solid var(--line); color: var(--fg); background: var(--card);
        }
        .btn.primary { background: var(--accent); color: var(--accent-fg); border-color: var(--accent); }
        .btn:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
        table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
        th, td { text-align: left; padding: 10px 14px; border-bottom: 1px solid var(--line); vertical-align: top; }
        tr:last-child td { border-bottom: 0; }
        th { font-size: 0.85rem; color: var(--muted); font-weight: 600; }
        code, pre { font: 0.9em/1.5 ui-monospace, SFMono-Regular, Consolas, monospace; }
        code { background: var(--code); padding: 1px 5px; border-radius: 4px; }
        pre { background: var(--code); padding: 14px 16px; border-radius: 8px; overflow-x: auto; margin: 8px 0 16px; }
        pre code { background: none; padding: 0; }
        ol { padding-left: 20px; }
        li { margin-bottom: 8px; }
        .num { font-weight: 700; font-variant-numeric: tabular-nums; }
        a { color: var(--accent); }
        footer { margin-top: 48px; padding-top: 16px; border-top: 1px solid var(--line); color: var(--muted); font-size: 0.9rem; }
    </style>
</head>
<body>
<main>
    <h1>Crew Booking API</h1>
    <p class="lead">
        A GraphQL API for booking people, equipment and rooms into time slots for TV and film projects.
        <strong>It refuses double bookings, even when requests arrive at the same moment.</strong>
    </p>

    <div class="actions">
        <a class="btn primary" href="{{ url('/graphiql') }}">Open GraphiQL</a>
        <a class="btn" href="https://github.com/sudan94/crew-booking-laravel-api">Source &amp; write-up on GitHub</a>
    </div>

    <h2>Demo logins</h2>
    <table>
        <thead><tr><th>Email</th><th>Password</th><th>Role</th></tr></thead>
        <tbody>
            <tr><td><code>planner@example.com</code></td><td><code>password</code></td><td>Planner: can do everything</td></tr>
            <tr><td><code>crew@example.com</code></td><td><code>password</code></td><td>Crew: read-only, sees only their own bookings</td></tr>
        </tbody>
    </table>
    <p style="margin-top:8px;color:var(--muted);font-size:0.9rem">The demo data is shared and writable, so others may have changed it.</p>

    <h2>Try it in GraphiQL</h2>
    <ol>
        <li>Log in. This is the only operation that works without a token:
<pre><code>mutation {
  login(email: "planner@example.com", password: "password") { token }
}</code></pre>
        </li>
        <li>Open the <strong>Headers</strong> tab and add <code>{"Authorization": "Bearer &lt;token&gt;"}</code>.</li>
        <li>Book a person, then run the same mutation again:
<pre><code>mutation {
  createBooking(projectId: 1, resourceId: 1, status: CONFIRMED,
                startsAt: "2030-03-01T09:00:00Z", endsAt: "2030-03-01T11:00:00Z") {
    id status
  }
}</code></pre>
            The second run fails with <code>extensions.code = "BOOKING_CONFLICT"</code> and the IDs of the clashing bookings.
        </li>
        <li>Browse the <strong>Docs</strong> panel for the rest of the schema: projects, resources, <code>isAvailable(from, to)</code> and <code>cancelBooking</code>.</li>
    </ol>

    <h2>What's inside</h2>
    <table>
        <tbody>
            <tr>
                <td><strong>Concurrency</strong></td>
                <td>20 parallel processes booking the same slot: <span class="num">20</span> double bookings get through without a lock, and exactly <span class="num">1</span> booking with the resource row lock (<code>SELECT … FOR UPDATE</code>).</td>
            </tr>
            <tr>
                <td><strong>N+1</strong></td>
                <td>The computed <code>isAvailable</code> field for 50 resources: <span class="num">51</span> SQL queries naively, <span class="num">2</span> with a batch loader.</td>
            </tr>
            <tr>
                <td><strong>Indexing</strong></td>
                <td>The overlap query on 60,973 bookings: <span class="num">22.1 ms</span> full scan, <span class="num">0.06 ms</span> with a composite index.</td>
            </tr>
            <tr>
                <td><strong>Security</strong></td>
                <td>Sanctum tokens, role policies, field-level hiding of emails, and query depth and complexity limits that reject abusive queries before any SQL runs.</td>
            </tr>
        </tbody>
    </table>
    <p style="margin-top:12px">How each was measured, and the trade-offs, are in the <a href="https://github.com/sudan94/crew-booking-laravel-api#readme">README</a>.</p>

    <footer>
        Laravel 12 · Lighthouse 6 (GraphQL) · MySQL 8.4 · Sanctum · FrankenPHP · Railway. All times are UTC; slots are half-open <code>[start, end)</code>.
    </footer>
</main>
</body>
</html>

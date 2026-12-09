
---

## Phase 1: EXPLAIN on the overlap query

**What we did.** Ran the overlap query for resource 50, 16:00–18:00 on 2026-06-14, against 60,973 seeded bookings (272 for that resource), with three index setups. Outputs are in `docs/explain/`; the query is in `docs/explain/overlap-query.sql`.

| Setup | Plan | Rows read | Time (one run, noisy) |
|---|---|---|---|
| Composite `(resource_id, starts_at, ends_at)` | `range`, key_len 13, Using index condition | 2 rows fetched (≈126 index entries in range) | 0.06 ms |
| `resource_id` only | `ref` | 272 | 0.62 ms |
| None | `ALL` | 60,973 | 22.1 ms |

**Why it works.** The B-tree seeks on `resource_id =` and then on *one* range column, `starts_at <` (key_len 13 = BIGINT 8 + DATETIME 5). It can't seek on a second range column. `ends_at >` is still useful: Index Condition Pushdown checks it inside the index, so only rows that really overlap are fetched from the table. `status` isn't in the index, so it's filtered last (`Using where`).

**My prediction.** "It uses all 3 columns". Half right: all three are used, but only two narrow the scan. The third is an in-index filter (ICP).

**Side finding.** The foreign key on `resource_id` gets no separate index, because MySQL reuses the composite index, whose leftmost column is `resource_id`. That's why "without the index" can't mean dropping it: MySQL refuses to drop an index a foreign key needs.

**Interview question.** *"You have a composite index on (resource_id, starts_at, ends_at). Does MySQL use all three columns for an overlap query?"*
For seeking, only the first two: equality on resource_id, then one range on starts_at. ends_at is applied via Index Condition Pushdown, which avoids table lookups but doesn't shrink the range. The range still grows with a resource's history; a lower bound like `starts_at > :start - max_duration` would cap it.

---

## Phase 2: N+1 in the computed `isAvailable` field

**Before (naive resolver, measured 2026-12-09).** One request loading `resources(first: 50) { edges { node { id isAvailable(...) } } }` ran **51 queries**: 1 `select * from resources … limit/offset` plus 50 `select exists(select * from bookings where resource_id = ? …)`, one per resource. Test: `tests/Feature/GraphQL/IsAvailableQueryCountTest.php`.

**My prediction:** 51, which was correct. My reasoning included a pagination count query, but there wasn't one: Lighthouse's `optimalPaginationType()` (`vendor/nuwave/lighthouse/src/Pagination/PaginationArgs.php`) switches to simple pagination when `pageInfo` isn't selected, so it skips `count(*)`. Selecting `pageInfo { total }` would make it 52.

**After (batch loader, measured 2026-12-09).** The same request runs **2 queries**: the resources page, plus one `select distinct resource_id from bookings where resource_id in (…50 ids…) and status != ? and starts_at < ? and ends_at > ?`. All 50 results are still correct; the test checks each one.

**How it works.**
- `ResourceIsAvailable` no longer queries. It gets a shared `IsAvailableLoader` from `BatchLoaderRegistry::instance($resolveInfo->path, …)`, calls `load($resource->id)` and returns a `GraphQL\Deferred`, a promise of the answer.
- The registry key is the field path *without list indices*, so all 50 `…edges.N.node.isAvailable` fields share one loader.
- graphql-php resolves every non-deferred field first, then runs the Deferreds. By then all 50 IDs are collected. The first Deferred runs one query (the `overlapping` scope plus `whereIn`) and stores the busy IDs. The other 49 see `$busy !== null` and only do an array lookup.
- Aliases are safe: `morning: isAvailable(...)` and `evening: isAvailable(...)` have different paths, so they get different loaders, each with its own window. There's a test for this.

**Why Lighthouse doesn't do this for you.** Relationship directives (`@belongsTo`, `@hasMany`) know their query shape, so Lighthouse batches them with `RelationBatchLoader`. A custom `@field` resolver is arbitrary PHP, so Lighthouse can't know how to batch it.

**Mistake.** I didn't write this one. I asked Claude to finish it, because too many files had changed at once and I couldn't follow. Lesson: keep the working tree committed before a core piece, so only my change is visible.

**Interview question.** *"Lighthouse batches relationships automatically. Where can N+1 still happen in a GraphQL API, and how do you fix it?"*
In computed fields with custom resolvers. Collect the parent IDs into a batch loader, return a Deferred from each resolver, and resolve them all with one `whereIn` query the first time any Deferred runs. Here: 51 → 2 queries for 50 resources.

---

## Phase 3: The booking transaction and the resource lock

**What we did.** `App\Actions\CreateBooking::handle()` runs inside `DB::transaction()`:
1. `Resource::query()->whereKey($id)->lockForUpdate()->firstOrFail()` → `select … from resources where id = ? for update`
2. the overlap check: `Booking::where('resource_id', …)->overlapping(…)->pluck('id')`
3. if there are clashes, `throw new BookingConflict($ids)`, which rolls the transaction back; otherwise `Booking::create(…)`. The commit releases the lock.

**Why lock the resource row, not the bookings.** The race happens when the slot is *free*: two requests both check, both see no clash, both insert. In that case the overlap query returns zero rows, so `SELECT … FOR UPDATE` on bookings locks nothing. The resource row always exists, so locking it makes every booking for that resource wait in line. The second request waits at step 1, and by the time it runs its check the first booking is committed and visible.

**Trade-off.** Bookings for the *same* resource run one at a time; different resources still run in parallel. Fine for crew booking: contention on one camera is low.

**Why the normal feature tests can't prove the lock.** `RefreshDatabase` runs each test inside one transaction on one connection, so there is never a second request to race with. The 13 tests in `CreateBookingTest` pass with or without `lockForUpdate()`.

**The error.** `App\Exceptions\BookingConflict` implements `ClientAware` (so the message reaches the client instead of "Internal server error") and `ProvidesExtensions` (which adds `extensions.code = "BOOKING_CONFLICT"` and `conflictingBookingIds`).

**Mistake.** I didn't write this one; I was lost after a long break from PHP and Laravel, and GraphQL is new to me, so I asked Claude to write it. Next step for me: retype `CreateBooking::handle()` from memory and explain each line out loud.

**Interview question.** *"Two users book the same room for the same time at the same moment. How do you stop a double booking, and why doesn't locking the conflicting rows work?"*
Check-then-insert has a gap between the check and the insert. Locking conflicting rows fails because when the slot is free there are none to lock. Lock a parent row that always exists (the resource) with `SELECT … FOR UPDATE` inside the transaction, then check, then insert.

---

## Phase 3: The concurrency test

**What we did.** `tests/Concurrency/DoubleBookingRaceTest.php` starts 20 separate PHP processes (`php artisan booking:race-worker`), each with its own MySQL connection. They boot, then sleep until one shared start time and all call `CreateBooking` for the same resource and slot. Each prints `OK <id>`, `CONFLICT` or `ERROR`, plus `LATE` if it missed the start time (that fails the test, because it wouldn't be a real race).

**Why processes and not HTTP requests.** `php artisan serve` handles one request at a time on Windows (`PHP_CLI_SERVER_WORKERS` doesn't work there), so 20 "parallel" HTTP requests would just queue up and the race would never happen.

**Why `DatabaseTruncation`.** The workers use their own connections, so they can only see committed data. `RefreshDatabase` never commits. The race test lives in its own folder (`tests/Concurrency`) with `DatabaseTruncation`.

**Results (measured 2026-12-09, local Windows, MySQL 8.4 in Docker, 20 workers):**

| | Run 1 | Run 2 | Run 3 |
|---|---|---|---|
| **With** the lock: bookings stored | 1 (19 conflicts) | 1 (19 conflicts) | 1 (19 conflicts) |
| **Without** the lock: bookings stored | 20 (0 conflicts) | 20 (0 conflicts) | 20 (0 conflicts) |

Without the lock every single worker got through: 20 confirmed bookings for one resource in one slot. Under REPEATABLE READ a plain `SELECT` is a snapshot read that takes no locks, so all 20 checks ran before any insert was visible.

Run the demonstration again with: `RACE_DEMO=1 php artisan test --testsuite=Concurrency`. It's skipped by default because its count varies.

**Interview question.** *"How do you test a race condition?"*
Not with normal transactional tests: one connection can't race with itself. Use real concurrency (separate processes or connections), synchronise their start, commit the test data so they can see it, assert the invariant (exactly one booking), and show that the test fails without the fix.

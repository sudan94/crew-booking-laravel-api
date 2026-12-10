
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

---

## Phase 4: Validation ran before authentication (found and fixed)

**What happened.** After putting `@guard` on `Query` and on `extend type Mutation`, a test sent `createBooking` *without a token* and expected "Unauthenticated." It got "Validation failed for the field [createBooking]." instead. So the `@rules` validation ran before the auth check. The `exists:projects,id`, `exists:resources,id` and `exists:bookings,id` rules meant that anyone, without logging in, could probe which IDs exist.

**Why (read in the Lighthouse 6.77 source).** `@rules` validation (`ValidateDirective`) is registered as an *argument-set transformer*. `FieldValue::finishResolver()` runs every transformer first, then the resolver wrappers, and `@guard` is a resolver wrapper. So for every field, validation always beats `@guard`, whatever order the directives are written in.

**First attempt (wrong).** A global field middleware, first in `lighthouse.field_middleware`, that wrapped the resolver. That didn't help: it was still a wrapper, so it still ran after the transformers.

**Fix.** `App\GraphQL\Directives\AuthenticateFirstDirective`, first in `lighthouse.field_middleware`, registers an *argument-set transformer* on every field that carries `@guard` (type-level `@guard` is copied onto each field). It's added first, so it runs before validation and throws `AuthenticationException` when no guard has a user. `@guard` still runs afterwards and sets the user on the context.

**Test that would have caught it.** `AuthTest`: "rejects every query and protected mutation without a token", one dataset row per query and mutation.

**Also found.** The Phase 2 test "returns null for a guest" kept passing after `@guard` went in, because an unauthenticated response *also* has `data.me = null`. A test that passes either way proves nothing; removed (guests are covered in `AuthTest`).

**Interview question.** *"In your GraphQL API, what runs first: input validation or authentication? Does it matter?"*
In Lighthouse, validation runs first by default, because `@rules` is an argument transformer and `@guard` wraps the resolver. It matters when validation touches the database (`exists:`): an anonymous caller learns which IDs exist. I added a transformer that authenticates before validation, with a test for every guarded field.

---

## Phase 4: Policies and the @can… directives

**What we did.** Two policies, found automatically by Laravel from the model names:
- `BookingPolicy`: `create`, `cancel` and `viewAny` return `$user->isPlanner()`.
- `ResourcePolicy::viewBookings`: planner, or `$resource->user_id === $user->id` (crew on their own person resource).

The schema calls them with Lighthouse 6's split directives (`@can` is deprecated, to be removed in v7):
- `createBooking @canModel(ability: "create", model: Booking)`: there's no booking yet, so the policy gets the class.
- `cancelBooking @canFind(ability: "cancel", find: "id")`: Lighthouse loads the booking by the `id` argument and passes it to the policy.
- `bookings(resourceId) @canFind(ability: "viewBookings", find: "resourceId", model: Resource)`: the policy gets the *resource*, not the bookings.
- `Project.bookings @canModel(ability: "viewAny", model: Booking)`: planners only.

**The back door.** The rule "crew can only read their own bookings" isn't just about the `bookings` query. `projects { bookings { … } }` lists every booking of a project, so it had to be closed too. Authorization has to cover every path through the graph to a type, not just the obvious query.

**Proving the tests bite.** All 16 role tests passed on the first run, so I made every policy `return true` and re-ran: exactly the 5 "forbidden" tests failed, and the 11 "allowed" ones still passed. Then I restored the policies.

**Known gaps (judgment calls, not fixed):**
- Crew can still see `isAvailable` for any resource. It reveals busy/free, not who or which project. I've treated that as acceptable.
- Crew can read other users' `email` through `resource.user` and `project.creator`. Not in the stated rules; worth deciding in Phase 5.
- For a logged-in crew member, `@rules` validation still runs before `@can…`, so a forbidden call with a bad ID returns a validation error rather than "unauthorized".

**Interview question.** *"How do you do authorization in a GraphQL API, and what's different from REST?"*
Policies hold the rules; directives (`@canModel`, `@canFind`) attach them to fields. The difference: in REST you secure endpoints, but in GraphQL a type can be reached through many paths. Here, `Booking` was reachable through `bookings(resourceId)` *and* `Project.bookings`, so both needed a check. Every path to sensitive data has to be authorized, and tested from the forbidden side.

---

## Phase 5: Query depth and complexity limits

**What we did.** Set `max_query_depth = 15` and `max_query_complexity = 20,000` in `config/lighthouse.php` (env-overridable), from measurements rather than guesses. `tests/Feature/GraphQL/QueryLimitsTest.php` sends two abusive queries and checks they're rejected *before touching the database* (the query log is empty), plus three real queries that must still pass, including GraphiQL's introspection query.

**Measured (2026-12-09, graphql-php `QueryComplexity`/`QueryDepth` against the real schema):**

| Query | Depth | Complexity |
|---|---|---|
| `me` | ≤1 | 7 |
| `resources(first: 50)` with `isAvailable` | 2 | 301 |
| `bookings(first: 200)` (max page) | 3 | 2,001 |
| Planner dashboard: 20 projects × 50 bookings | 6 | 9,101 |
| GraphiQL introspection | 11 | 0 (`__schema` isn't counted) |
| Abuse: fan-out `projects(100) › bookings(200) › project › bookings(200)` | 9 | 12,080,301 |
| Abuse: `me › resource › user › …` ×10 | 20 | 22 |

**Why both limits.** The deep cycle is cheap by complexity (22) and only depth catches it. The fan-out is shallow (depth 9) and only complexity catches it.

**How complexity works.** Each field costs 1. `@paginate` multiplies its children by `first` (`1 + children × first`), so cost tracks how many rows could come back.

**Mistakes and findings along the way:**
1. **Measuring with the limit set to 1 undercounts.** graphql-php skips a field's complexity function when its children are already over the limit (`QueryComplexity::nodeComplexity`, "over the limit already"), so the `× first` multiplier never ran and every list looked cheap. Correct way: limit `PHP_INT_MAX`, then read `getQueryComplexity()`. The same shortcut is why the "got N" in a real rejection message is only a lower bound.
2. **`@hasMany` has no complexity resolver**, even with `type: CONNECTION`. Only `@paginate` has one. So `Project.bookings(first: 200)` counted as 1 booking per project, and the fan-out attack was underpriced. Fixed with `@complexity(resolver: "…ComplexityDirective@defaultComplexityResolver")` on that field. The dashboard went from 281 to an honest 9,101.
3. Proved the tests bite: with `LIGHTHOUSE_MAX_QUERY_DEPTH=0 LIGHTHOUSE_MAX_QUERY_COMPLEXITY=0`, exactly the two abuse tests fail.

**Interview question.** *"How do you protect a GraphQL API from expensive queries?"*
Two validation rules that run before execution: a depth limit (stops deep recursion through cycles like user › resource › user) and a complexity limit (stops fan-out, where list sizes multiply). Choose the numbers by measuring your real heaviest queries and introspection, and check that every paginated relation is actually priced. In Lighthouse, `@hasMany` wasn't until we added `@complexity`.

---

## Phase 5: PHPStan from level 5 to level 10

**What we did.** Counted errors per level first (6: 1, 7: 5, 8: 9, 9: 11, 10: 12), then went straight to level 10, the strictest in PHPStan 2.4. All 12 were fixed in code; nothing went into an ignore list or baseline.

**What level 10 caught, by kind:**
- **`mixed` from the query builder.** `pluck('id')` returns untyped values, so `list<int>` parameters couldn't be trusted. Fix: read the typed model property (`->get(['id'])->map(fn (Booking $b): int => $b->id)`), wrapped in `array_values()` so PHPStan knows it's a *list* (keys 0, 1, 2…). A Laravel `Collection` only promises `array<int, int>`.
- **Nullable relations.** `$booking->resource->user` and `$booking->project->name`: a `belongsTo` can be null as far as PHP knows. Fix: nullsafe `?->` where "nothing" is a valid answer, and `findOrFail()` where it isn't.
- **A nullable library return.** `Carbon::createFromFormat()` is typed `?Carbon`, so the scalar now throws a clear error instead of calling `->utc()` on null.
- **Faker's `words(n, true)`** is typed `array|string`. Fix: `assert(is_string(...))`, keeping *exactly the same Faker calls in the same order*. Changing the calls would shift the seeded random sequence and silently change all 60,973 bookings, breaking the saved EXPLAIN outputs. Verified after the change: still 60,973, and bookings 6023/6024 are unchanged.

**Interview question.** *"What does a high PHPStan level buy you in a Laravel app?"*
It forces you to say what can be null and what's untyped. Here it found every place where query results (`pluck`) and relations were used as if they were guaranteed, which is where runtime "on null" errors come from.

---

## Phase 5½: Hiding other users' emails (field-level authorization)

**What we did.** Crew could read any user's email through `resource { user { email } }` and `project { creator { email } }`. The type-level policies (`@canModel`, `@canFind`) guard whole queries, not single fields, so `User.email` was open to anyone with a token. Fixed with a field policy:
- `UserPolicy::viewEmail(viewer, target)`: planner, or yourself.
- `email: String @canRoot(ability: "viewEmail", action: RETURN_VALUE, returnValue: null)`. `@canRoot` checks the policy against the *parent object*, here the User whose email is being read.

**Why null instead of an error.** With the default action (an exception), one hidden email would put an error in the response for a whole list of projects. `RETURN_VALUE` returns null for that field and leaves the rest of the data intact. The cost: `email` had to change from `String!` to `String`, a breaking schema change (harmless here, as there are no clients yet).

**The catch: login.** A login request carries no token, so Lighthouse's context has no user, and the policy hid the user's *own* email in the login response. Fix: `$context->setUser($result['user'])` in the `Login` resolver. Proved it's needed: with that line commented out, the login test fails (`null` instead of the email).

**Interview question.** *"How do you authorize a single field in GraphQL, not just a query?"*
Put the check on the field and run it against the parent object (in Lighthouse, `@canRoot` plus a policy method). Decide whether a denial should be an error or a null: null keeps list queries usable, but the field must then be nullable in the schema.

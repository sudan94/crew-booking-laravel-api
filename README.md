# Crew Booking API

[![CI](https://github.com/sudan94/crew-booking-laravel-api/actions/workflows/ci.yml/badge.svg)](https://github.com/sudan94/crew-booking-laravel-api/actions/workflows/ci.yml)

A GraphQL API for booking people, equipment and rooms into time slots for TV and film projects. **It refuses double bookings, even when two requests arrive at the same moment.**

Built with Laravel 12, Lighthouse 6 (GraphQL), MySQL 8.4 and Sanctum. Deployed on Railway.

**Live demo:** https://web-production-2c66e6e1.up.railway.app (GraphiQL at [`/graphiql`](https://web-production-2c66e6e1.up.railway.app/graphiql)). Log in as `planner@example.com` / `password` (can do everything) or `crew@example.com` / `password` (read-only, own bookings only).

I built casting and production-planning software for TV channels professionally. This project takes the hardest parts of that domain and solves them in the open, with measurements.

---

## Contents

- [Run it](#run-it)
- [Try it](#try-it)
- [The double-booking problem](#the-double-booking-problem)
- [N+1 in computed fields](#n1-in-computed-fields)
- [Indexing the overlap query](#indexing-the-overlap-query)
- [Security](#security)
- [Known limitations](#known-limitations)
- [Development](#development)

## Run it

```bash
docker compose up
```

This starts MySQL, Mailpit, the API and a queue worker. On first start it migrates the database and seeds ~61,000 bookings (about 10 seconds).

| | |
|---|---|
| GraphiQL | http://localhost:8080/graphiql |
| Mailpit (booking emails) | http://localhost:8025 |

## Try it

The domain rules:

- **Resources.** A resource is a person, a piece of equipment or a room.
- **Bookings.** A booking reserves one resource for one project from `startsAt` to `endsAt`.
- **Half-open slots.** Slots are `[start, end)`, so a booking ending at 10:00 doesn't clash with one starting at 10:00.
- **Status.** `TENTATIVE` bookings block the slot; `CANCELLED` ones don't.
- **Time zone.** All times are UTC.

**1. Log in:** the only operation that works without a token.

```graphql
mutation {
  login(email: "planner@example.com", password: "password") { token }
}
```

Then add the header `{"Authorization": "Bearer <token>"}` (GraphiQL has a Headers tab).

**2. Book Casey (resource 1) for a morning.**

```graphql
mutation {
  createBooking(projectId: 1, resourceId: 1, status: CONFIRMED,
                startsAt: "2027-03-01T09:00:00Z", endsAt: "2027-03-01T11:00:00Z") {
    id status
  }
}
```

A confirmed booking emails the crew member through the queue. Locally the email shows up in Mailpit.

**3. Book an overlapping slot.** You get a structured error, not a generic failure:

```json
{
  "errors": [{
    "message": "The resource is already booked for part of this time.",
    "extensions": { "code": "BOOKING_CONFLICT", "conflictingBookingIds": [60974] }
  }]
}
```

**4. Check who is free.** `isAvailable` is computed per resource:

```graphql
{
  resources(type: PERSON, first: 50) {
    edges { node { name isAvailable(from: "2027-03-01T10:00:00Z", to: "2027-03-01T12:00:00Z") } }
  }
}
```

## The double-booking problem

Creating a booking is *check, then insert*: look for clashing bookings, and insert if there are none. Two requests for the same free slot can both run the check before either one inserts. Both see "no clash", and both insert.

**Why the obvious lock fails.** The usual fix is to lock the rows you read: `SELECT … FOR UPDATE` on the clashing bookings. But the dangerous case is exactly the one where the slot is free, so the query returns zero rows and **there is nothing to lock**.

**The fix.** Lock a row that always exists: the resource itself. [`App\Actions\CreateBooking`](app/Actions/CreateBooking.php) does this inside one transaction:

1. `SELECT … FROM resources WHERE id = ? FOR UPDATE`. Every booking for this resource now waits in line here.
2. Run the overlap check.
3. If anything clashes, throw `BOOKING_CONFLICT`; otherwise insert. The commit releases the lock.

Bookings for the *same* resource run one at a time. Different resources still run in parallel.

**The test.** Normal Laravel tests wrap everything in one transaction on one connection, and one connection can't race with itself. So [the race test](tests/Concurrency/DoubleBookingRaceTest.php) starts **20 separate PHP processes**, each with its own MySQL connection. They wait for a shared start time, then all try to book the same resource for the same slot.

**Measured** (local Windows machine, MySQL 8.4 in Docker, 20 processes, 3 runs each):

| | Run 1 | Run 2 | Run 3 |
|---|---|---|---|
| **With** the resource lock | 1 booking, 19 conflicts | 1 booking, 19 conflicts | 1 booking, 19 conflicts |
| **Without** the lock | **20 bookings**, 0 conflicts | **20 bookings**, 0 conflicts | **20 bookings**, 0 conflicts |

Without the lock, every request got through: 20 confirmed bookings for one person in one slot. Under MySQL's default `REPEATABLE READ`, a plain `SELECT` reads a snapshot and takes no locks, so all 20 checks ran before any insert was visible.

```bash
php artisan test --testsuite=Concurrency                 # asserts exactly 1 succeeds
RACE_DEMO=1 php artisan test --testsuite=Concurrency     # also runs the no-lock demonstration
```

## N+1 in computed fields

Lighthouse already batches relationship directives like `@belongsTo`, so the N+1 problem doesn't show up there. It shows up in **computed fields**: a custom resolver such as `isAvailable(from, to)` runs once per resource, and each run is a query.

| Query: 50 resources with `isAvailable` | SQL queries |
|---|---|
| Naive resolver | **51**: 1 for the page plus 1 per resource |
| Batch loader | **2**: the page, plus one `WHERE resource_id IN (…50 ids…)` |

The fix ([`IsAvailableLoader`](app/GraphQL/BatchLoaders/IsAvailableLoader.php)) works in three steps:

1. Each resolver registers its resource ID and returns a `Deferred` promise.
2. When the first promise is resolved, one query answers all of them.
3. The other promises read from that result.

[`IsAvailableQueryCountTest`](tests/Feature/GraphQL/IsAvailableQueryCountTest.php) pins the count at 2, so a regression fails CI.

## Indexing the overlap query

Two bookings for the same resource clash when `existing.starts_at < new.ends_at AND existing.ends_at > new.starts_at`, and the existing one isn't cancelled. The table has a composite index `(resource_id, starts_at, ends_at)` for this query.

`EXPLAIN ANALYZE` on the seeded data (60,973 bookings, 272 of them for the resource queried; MySQL 8.4):

| Index | Access type | Rows read | Time |
|---|---|---|---|
| Composite `(resource_id, starts_at, ends_at)` | `range` | 2 | **0.06 ms** |
| `resource_id` only (what the foreign key gives you) | `ref` | 272 | 0.62 ms |
| None | full table scan | 60,973 | 22.1 ms |

With the composite index, MySQL narrows to one resource *and* uses `starts_at < :end` as a range on the index. It then checks `ends_at > :start` inside the index (index condition pushdown) before reading table rows.

The `resource_id`-only index is what you'd get by default from the foreign key, and it degrades as one resource collects bookings over the years.

Full outputs: [`docs/explain/`](docs/explain/). Reproduce them with [`overlap-query.sql`](docs/explain/overlap-query.sql).

## Security

- **Authentication.** Sanctum bearer tokens. Every operation except `login` needs a token.
- **Auth before validation.** A custom directive ([`AuthenticateFirstDirective`](app/GraphQL/Directives/AuthenticateFirstDirective.php)) checks the token *before* argument validation runs. Lighthouse validates first by default, and validation rules like `exists:` let an anonymous caller find out which IDs exist.
- **Roles, enforced with Laravel policies.**
  - A **planner** can do everything.
  - A **crew** member is read-only, sees bookings on their own person resource only, and sees no one else's email address. That last rule is a field-level policy: other people's emails come back as `null`, not as an error.
  - [`RoleAuthorizationTest`](tests/Feature/GraphQL/RoleAuthorizationTest.php) covers every role against every operation, allowed and forbidden.
- **Query limits.** A max depth of 15 and a max complexity of 20,000. Both were chosen from measured queries:

  | Query | Depth | Complexity |
  |---|---|---|
  | Planner dashboard (20 projects × 50 bookings) | 6 | 9,101 |
  | GraphiQL introspection | 11 | 0 |
  | Abuse: nested fan-out `projects › bookings › project › bookings` | 9 | **12,080,301** (rejected) |
  | Abuse: `me › resource › user › …` ×10 | **20** (rejected) | 22 |

  Each limit catches an attack the other misses. Both abusive queries are rejected before any SQL runs.
- **Introspection stays on** so the live GraphiQL is usable. Why that's acceptable here, and how to turn it off: [`docs/DECISIONS.md`](docs/DECISIONS.md).

## Known limitations

These are deliberate. They're what I'd work on next.

- **Pagination cursors are offsets.** Lighthouse's `CONNECTION` pagination encodes an offset in the cursor, so it isn't true keyset pagination. Deep pages get slower, and rows can shift between pages if data changes.
- **No recurring bookings.** A weekly shoot is N separate bookings.
- **UTC only.** No per-user time zones; clients convert.
- **One write at a time per resource.** That's the cost of the lock. It's fine for crew booking, where contention on one resource is low; it would be a bottleneck for something like ticket sales.
- **The demo data is public and writable.** Anyone can create and cancel bookings on the live demo (see [`DECISIONS.md`](docs/DECISIONS.md)).
- **Demo data depends on the PHP version.** The seeder uses a fixed random seed, but PHP 8.3 produces a different data set (60,793 bookings) from PHP 8.2 (60,973). The Docker image is pinned to PHP 8.2 so the numbers above stay reproducible.

## Development

Local development uses native PHP with MySQL and Mailpit in Docker:

```bash
docker compose up -d mysql mailpit
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve
```

```bash
php artisan test                 # 106 passing (+1 opt-in demo), against real MySQL
vendor/bin/phpstan analyse       # level 10 (the strictest)
```

Tests always run on MySQL, never SQLite. Locking, `CHECK` constraints and overlap behaviour are the point of this project, and SQLite behaves differently. CI (GitHub Actions) runs PHPStan and the full suite against a MySQL 8.4 service container.

**Where things live:**

| | |
|---|---|
| GraphQL schema | [`graphql/schema.graphql`](graphql/schema.graphql) |
| Business logic | [`app/Actions/`](app/Actions/): resolvers stay thin |
| Authorization | [`app/Policies/`](app/Policies/) |
| Deployment | [`docs/DEPLOY.md`](docs/DEPLOY.md) (Railway: web, worker and MySQL services; migrations in the pre-deploy step) |
| Decisions and trade-offs | [`docs/DECISIONS.md`](docs/DECISIONS.md) |
| What I learned, per phase | [`docs/LEARNING.md`](docs/LEARNING.md) |

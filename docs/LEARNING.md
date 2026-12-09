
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

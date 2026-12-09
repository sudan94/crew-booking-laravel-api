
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

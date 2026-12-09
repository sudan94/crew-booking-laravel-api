-- Reproduce: php artisan migrate:fresh --seed (fixed seed 42), then
--   docker exec -i crew-booking-mysql mysql -t -ucrew -psecret crew_booking < docs/explain/overlap-query.sql
-- The query is exactly what Booking::where('resource_id', ...)->overlapping(...) generates.

ANALYZE TABLE bookings;

SELECT COUNT(*) AS bookings_total FROM bookings;
SELECT COUNT(*) AS bookings_for_resource_50 FROM bookings WHERE resource_id = 50;

-- 1. Composite index (resource_id, starts_at, ends_at): the real schema.
EXPLAIN
SELECT * FROM bookings
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';
EXPLAIN ANALYZE
SELECT * FROM bookings
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';

-- 2. Index on resource_id only (what the foreign key alone would give you).
CREATE INDEX tmp_bookings_resource_only ON bookings (resource_id);
EXPLAIN
SELECT * FROM bookings IGNORE INDEX (bookings_resource_time)
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';
EXPLAIN ANALYZE
SELECT * FROM bookings IGNORE INDEX (bookings_resource_time)
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';
DROP INDEX tmp_bookings_resource_only ON bookings;

-- 3. No usable index: full table scan.
EXPLAIN
SELECT * FROM bookings IGNORE INDEX (bookings_resource_time)
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';
EXPLAIN ANALYZE
SELECT * FROM bookings IGNORE INDEX (bookings_resource_time)
WHERE resource_id = 50 AND status != 'cancelled'
  AND starts_at < '2026-06-14 18:00:00' AND ends_at > '2026-06-14 16:00:00';

-- Runs once, on the first start of an empty volume.
-- A separate database for the test suite, so tests never wipe dev data.
CREATE DATABASE IF NOT EXISTS crew_booking_test;
GRANT ALL PRIVILEGES ON crew_booking_test.* TO 'crew'@'%';
FLUSH PRIVILEGES;

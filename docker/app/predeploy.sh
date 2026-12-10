#!/bin/sh
# Railway's pre-deploy command: runs once per deploy, in its own container,
# before the new version receives traffic. If it fails, the deploy stops.
# A script (rather than "a && b" in the dashboard) because Railway's docs don't
# say whether that field goes through a shell.
set -e

php artisan migrate --force
php artisan app:seed-demo

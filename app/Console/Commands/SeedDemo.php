<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;

/**
 * Seeds the demo data only into an empty database, so it is safe to run on
 * every container start or deploy without duplicating 60k bookings.
 */
final class SeedDemo extends Command
{
    protected $signature = 'app:seed-demo';

    protected $description = 'Seed the demo data if the database has no users yet';

    public function handle(): int
    {
        if (User::query()->exists()) {
            $this->info('Database already has data; skipping the demo seed.');

            return self::SUCCESS;
        }

        $this->call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        return self::SUCCESS;
    }
}

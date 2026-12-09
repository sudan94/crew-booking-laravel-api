<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BookingStatus;
use App\Enums\ResourceType;
use App\Models\Project;
use App\Models\Resource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    private const CREW_COUNT = 30;
    private const EQUIPMENT_COUNT = 120;
    private const ROOM_COUNT = 50;
    private const PROJECT_COUNT = 60;
    private const CHUNK_SIZE = 1000;

    /**
     * Seed a year of realistic bookings: tens of thousands of rows, so the
     * overlap index actually matters. Seeded with a fixed value, so every
     * run produces the same data and EXPLAIN results can be reproduced.
     */
    public function run(): void
    {
        mt_srand(42);
        fake()->seed(42);

        $planner = User::factory()->planner()->create([
            'name' => 'Pat Planner',
            'email' => 'planner@example.com',
        ]);

        $crew = User::factory()->count(self::CREW_COUNT)->create();
        $crew->first()?->update(['name' => 'Casey Crew', 'email' => 'crew@example.com']);

        foreach ($crew as $user) {
            Resource::factory()->person($user)->create(['name' => $user->name]);
        }
        Resource::factory()->count(self::EQUIPMENT_COUNT)->create(['type' => ResourceType::EQUIPMENT]);
        Resource::factory()->count(self::ROOM_COUNT)->room()->create();

        $projectIds = array_values(Project::factory()
            ->count(self::PROJECT_COUNT)
            ->create(['created_by' => $planner->id])
            ->map(static fn (Project $project): int => $project->id)
            ->all());

        $total = 0;
        foreach (Resource::query()->get(['id']) as $resource) {
            $total += $this->seedTimeline($resource->id, $projectIds, $planner->id);
        }

        $this->command->info("Seeded {$total} bookings.");
    }

    /**
     * One resource's year: live bookings never overlap each other. About 5% of
     * slots also get a cancelled booking on top, which the overlap check must ignore.
     *
     * @param  list<int>  $projectIds
     */
    private function seedTimeline(int $resourceId, array $projectIds, int $plannerId): int
    {
        $cursor = CarbonImmutable::parse('2026-01-01 06:00:00', 'UTC');
        $end = CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC');
        $now = now()->toDateTimeString();
        $rows = [];
        $count = 0;

        $row = fn (CarbonImmutable $startsAt, CarbonImmutable $endsAt, BookingStatus $status): array => [
            'project_id' => $projectIds[array_rand($projectIds)],
            'resource_id' => $resourceId,
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $endsAt->toDateTimeString(),
            'status' => $status->value,
            'created_by' => $plannerId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        while ($cursor < $end) {
            $startsAt = $cursor;
            $endsAt = $startsAt->addHours(mt_rand(2, 10));
            $status = mt_rand(1, 100) <= 20 ? BookingStatus::TENTATIVE : BookingStatus::CONFIRMED;
            $rows[] = $row($startsAt, $endsAt, $status);

            if (mt_rand(1, 100) <= 5) {
                $rows[] = $row($startsAt->addHour(), $endsAt->addHour(), BookingStatus::CANCELLED);
            }

            // Back-to-back about a third of the time, otherwise a gap of up to three days.
            $cursor = $endsAt->addHours(mt_rand(1, 3) === 1 ? 0 : mt_rand(1, 72));

            if (count($rows) >= self::CHUNK_SIZE) {
                DB::table('bookings')->insert($rows);
                $count += count($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table('bookings')->insert($rows);
            $count += count($rows);
        }

        return $count;
    }
}

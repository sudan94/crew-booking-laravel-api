<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained();
            $table->foreignId('resource_id')->constrained();
            // DATETIME, not TIMESTAMP: stored as written (UTC), no session time zone conversion.
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->enum('status', ['tentative', 'confirmed', 'cancelled'])->default('tentative');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();

            // Equality column first, then the range columns. MySQL also uses this
            // index for the resource_id foreign key, so it creates no separate one.
            $table->index(['resource_id', 'starts_at', 'ends_at'], 'bookings_resource_time');
        });

        // The schema builder has no CHECK support. MySQL enforces CHECK since 8.0.16.
        DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_ends_after_starts CHECK (ends_at > starts_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};

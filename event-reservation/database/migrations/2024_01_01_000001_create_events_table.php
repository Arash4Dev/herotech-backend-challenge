<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Events table for storing event information with capacity control.
     *
     * Primary invariant: reserved_count <= capacity (enforced by CHECK constraint)
     *
     * IMPORTANT for Service Layer:
     * The atomic update pattern MUST be used for reservations:
     *   UPDATE events SET reserved_count = reserved_count + 1
     *   WHERE id=? AND status='PUBLISHED' AND reserved_count < capacity
     *
     * The CHECK constraint (chk_events_reserved) acts as a safety net but should
     * NEVER be triggered if the atomic update is implemented correctly.
     */
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedInteger('capacity');
            $table->unsignedInteger('reserved_count')->default(0);
            $table->string('status', 20)->default('PUBLISHED');
            $table->timestamps();

            // Index for filtered listing queries: WHERE status = ? ORDER BY starts_at
            $table->index(['status', 'starts_at'], 'idx_events_status_starts');
        });

        // CHECK constraints (MySQL 8.0+ enforces these)
        // Note: Laravel doesn't have native CHECK support, using raw SQL
        // Skip for SQLite (testing) as it doesn't support ALTER TABLE ADD CONSTRAINT
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE events ADD CONSTRAINT chk_events_capacity CHECK (capacity >= 1)');
            DB::statement('ALTER TABLE events ADD CONSTRAINT chk_events_dates CHECK (starts_at < ends_at)');
            DB::statement('ALTER TABLE events ADD CONSTRAINT chk_events_reserved CHECK (reserved_count <= capacity)');

            // Status enum enforcement at DB level (defense in depth)
            // Primary enforcement is via PHP Enum in domain layer
            DB::statement("ALTER TABLE events ADD CONSTRAINT chk_events_status CHECK (status IN ('PUBLISHED', 'CANCELED'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};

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
     * Reservations table with UNIQUE constraint on (event_id, user_id).
     * ADR-1: One reservation record per user/event - reactivation pattern for canceled reservations.
     */
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('status', 20)->default('CONFIRMED');
            $table->dateTime('canceled_at')->nullable();
            $table->timestamps();

            // UNIQUE constraint: One reservation per user per event (ADR-1)
            // This enforces "یک رزرو فعال" at database level
            $table->unique(['event_id', 'user_id'], 'reservations_event_user_unique');

            // Index for user's reservations query: WHERE user_id = ? AND status = ?
            $table->index(['user_id', 'status'], 'idx_reservations_user_status');

            // Index for consistency verification: WHERE event_id = ? AND status = 'CONFIRMED'
            $table->index(['event_id', 'status'], 'idx_reservations_event_status');
        });

        // Status enum enforcement at DB level (defense in depth)
        // Primary enforcement is via PHP Enum in domain layer
        // Note: CHECK constraints via ALTER TABLE not supported in SQLite
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT chk_reservations_status CHECK (status IN ('CONFIRMED', 'CANCELED'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};

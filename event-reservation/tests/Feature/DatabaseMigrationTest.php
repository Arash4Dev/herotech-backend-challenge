<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that events table has correct default values.
     */
    public function test_events_table_has_correct_defaults(): void
    {
        $event = Event::create([
            'title' => 'Test Event',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'capacity' => 10,
        ]);

        // Refresh from database to get default values
        $event->refresh();

        $this->assertEquals(0, $event->reserved_count);
        $this->assertEquals('PUBLISHED', $event->status->value);
    }

    /**
     * Test that reservations table has correct default values.
     */
    public function test_reservations_table_has_correct_defaults(): void
    {
        $user = User::factory()->create();
        $event = Event::create([
            'title' => 'Test Event',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'capacity' => 10,
        ]);

        $reservation = Reservation::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        // Refresh from database to get default values
        $reservation->refresh();

        $this->assertEquals('CONFIRMED', $reservation->status->value);
        $this->assertNull($reservation->canceled_at);
    }

    /**
     * Test unique constraint on (event_id, user_id).
     */
    public function test_unique_constraint_prevents_duplicate_reservations(): void
    {
        $user = User::factory()->create();
        $event = Event::create([
            'title' => 'Test Event',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'capacity' => 10,
        ]);

        // First reservation should succeed
        Reservation::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        // Second reservation for same user/event should fail
        $this->expectException(\Illuminate\Database\QueryException::class);

        Reservation::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);
    }

    /**
     * Test remaining_capacity accessor.
     */
    public function test_remaining_capacity_accessor(): void
    {
        $event = Event::create([
            'title' => 'Test Event',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'capacity' => 10,
            'reserved_count' => 3,
        ]);

        $this->assertEquals(7, $event->remaining_capacity);
    }

    /**
     * Test foreign key cascade on event deletion.
     */
    public function test_reservations_cascade_on_event_delete(): void
    {
        $user = User::factory()->create();
        $event = Event::create([
            'title' => 'Test Event',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'capacity' => 10,
        ]);

        Reservation::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
        ]);

        $this->assertEquals(1, Reservation::count());

        $event->delete();

        $this->assertEquals(0, Reservation::count());
    }
}

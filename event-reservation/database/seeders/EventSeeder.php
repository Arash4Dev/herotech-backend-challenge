<?php

namespace Database\Seeders;

use App\Enums\EventStatus;
use App\Models\Event;
use Illuminate\Database\Seeder;

class EventSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Creates sample events with various capacities for testing.
     */
    public function run(): void
    {
        // Small capacity event (for concurrency testing)
        Event::create([
            'title' => 'Small Workshop',
            'description' => 'A small workshop with limited seats',
            'starts_at' => now()->addDays(7),
            'ends_at' => now()->addDays(7)->addHours(2),
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Medium capacity event
        Event::create([
            'title' => 'Tech Conference',
            'description' => 'Annual technology conference',
            'starts_at' => now()->addDays(14),
            'ends_at' => now()->addDays(14)->addHours(8),
            'capacity' => 100,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Large capacity event
        Event::create([
            'title' => 'Music Festival',
            'description' => 'Summer music festival',
            'starts_at' => now()->addDays(30),
            'ends_at' => now()->addDays(30)->addHours(12),
            'capacity' => 1000,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);
    }
}

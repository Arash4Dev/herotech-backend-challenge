<?php

namespace Database\Factories;

use App\Enums\EventStatus;
use App\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Event>
 */
class EventFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<\Illuminate\Database\Eloquent\Model>
     */
    protected $model = Event::class;

    /**
     * Define the model's default state.
     *
     * CHECK constraints compatibility:
     * - capacity >= 1: ✓ numberBetween(10, 500)
     * - starts_at < ends_at: ✓ endsAt = startsAt + 1-8 hours
     * - reserved_count <= capacity: ✓ reserved_count = 0
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsAt = fake()->dateTimeBetween('+1 day', '+30 days');
        $endsAt = (clone $startsAt)->modify('+'.fake()->numberBetween(1, 8).' hours');

        return [
            'title' => fake()->sentence(3),
            'description' => fake()->optional()->paragraph(),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'capacity' => fake()->numberBetween(10, 500),
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ];
    }

    /**
     * Indicate that the event is canceled.
     */
    public function canceled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => EventStatus::CANCELED,
        ]);
    }

    /**
     * Set a specific capacity.
     */
    public function withCapacity(int $capacity): static
    {
        return $this->state(fn (array $attributes) => [
            'capacity' => $capacity,
        ]);
    }

    /**
     * Set the event as full (reserved_count = capacity).
     *
     * CHECK constraint safe: reserved_count == capacity (not >)
     */
    public function full(): static
    {
        return $this->state(fn (array $attributes) => [
            'reserved_count' => $attributes['capacity'],
        ]);
    }

    /**
     * Set a specific reserved count.
     */
    public function withReservedCount(int $count): static
    {
        return $this->state(fn (array $attributes) => [
            'reserved_count' => $count,
        ]);
    }
}

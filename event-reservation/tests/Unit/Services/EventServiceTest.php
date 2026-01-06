<?php

namespace Tests\Unit\Services;

use App\Enums\EventStatus;
use App\Exceptions\EventNotFoundException;
use App\Models\Event;
use App\Services\EventService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unit tests for EventService.
 *
 * @see Requirements 1.1-1.7
 */
class EventServiceTest extends TestCase
{
    use RefreshDatabase;

    private EventService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new EventService;
    }

    // ========================================
    // CREATE EVENT TESTS
    // ========================================

    /**
     * Test create event with valid data.
     */
    public function test_create_event_with_valid_data(): void
    {
        // Arrange
        $data = [
            'title' => 'Test Event',
            'description' => 'Test Description',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'capacity' => 100,
        ];

        // Act
        $event = $this->service->create($data);

        // Assert
        $this->assertInstanceOf(Event::class, $event);
        $this->assertEquals('Test Event', $event->title);
        $this->assertEquals('Test Description', $event->description);
        $this->assertEquals(100, $event->capacity);
        $this->assertEquals(0, $event->reserved_count);
        $this->assertEquals(EventStatus::PUBLISHED, $event->status);
    }

    /**
     * Test create event fails with capacity less than 1.
     */
    public function test_create_event_fails_with_zero_capacity(): void
    {
        // Arrange
        $data = [
            'title' => 'Test Event',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'capacity' => 0,
        ];

        // Act & Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Capacity must be at least 1');
        $this->service->create($data);
    }

    /**
     * Test create event fails when starts_at >= ends_at.
     */
    public function test_create_event_fails_when_start_after_end(): void
    {
        // Arrange
        $data = [
            'title' => 'Test Event',
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'ends_at' => now()->addDay()->toDateTimeString(),
            'capacity' => 10,
        ];

        // Act & Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Event start time must be before end time');
        $this->service->create($data);
    }

    /**
     * Test create event with null description.
     */
    public function test_create_event_with_null_description(): void
    {
        // Arrange
        $data = [
            'title' => 'Test Event',
            'starts_at' => now()->addDay()->toDateTimeString(),
            'ends_at' => now()->addDays(2)->toDateTimeString(),
            'capacity' => 10,
        ];

        // Act
        $event = $this->service->create($data);

        // Assert
        $this->assertNull($event->description);
    }

    // ========================================
    // FIND BY ID TESTS
    // ========================================

    /**
     * Test find event by ID.
     */
    public function test_find_by_id_returns_event(): void
    {
        // Arrange
        $event = Event::factory()->create();

        // Act
        $found = $this->service->findById($event->id);

        // Assert
        $this->assertEquals($event->id, $found->id);
    }

    /**
     * Test find by ID throws exception for non-existent event.
     */
    public function test_find_by_id_throws_not_found_for_missing_event(): void
    {
        // Act & Assert
        $this->expectException(EventNotFoundException::class);
        $this->service->findById(99999);
    }

    /**
     * Test find by ID or null returns null for missing event.
     */
    public function test_find_by_id_or_null_returns_null_for_missing_event(): void
    {
        // Act
        $result = $this->service->findByIdOrNull(99999);

        // Assert
        $this->assertNull($result);
    }

    // ========================================
    // LIST EVENTS TESTS
    // ========================================

    /**
     * Test list events returns paginated results.
     */
    public function test_list_events_returns_paginated_results(): void
    {
        // Arrange
        Event::factory()->count(20)->create(['status' => EventStatus::PUBLISHED]);

        // Act
        $result = $this->service->list([], 10);

        // Assert
        $this->assertEquals(10, $result->perPage());
        $this->assertEquals(20, $result->total());
    }

    /**
     * Test list events respects max per page limit.
     */
    public function test_list_events_respects_max_per_page(): void
    {
        // Arrange
        Event::factory()->count(150)->create(['status' => EventStatus::PUBLISHED]);

        // Act - Request 200 per page, should be capped at 100
        $result = $this->service->list([], 200);

        // Assert
        $this->assertEquals(100, $result->perPage());
    }

    /**
     * Test list events orders by starts_at.
     */
    public function test_list_events_orders_by_starts_at(): void
    {
        // Arrange
        $event1 = Event::factory()->create([
            'starts_at' => now()->addDays(3),
            'status' => EventStatus::PUBLISHED,
        ]);
        $event2 = Event::factory()->create([
            'starts_at' => now()->addDay(),
            'status' => EventStatus::PUBLISHED,
        ]);
        $event3 = Event::factory()->create([
            'starts_at' => now()->addDays(2),
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $result = $this->service->list();

        // Assert - Should be ordered by starts_at ascending
        $ids = $result->pluck('id')->toArray();
        $this->assertEquals([$event2->id, $event3->id, $event1->id], $ids);
    }

    // ========================================
    // INCREMENT/DECREMENT TESTS
    // ========================================

    /**
     * Test increment reserved count succeeds when capacity available.
     */
    public function test_increment_reserved_count_succeeds_with_capacity(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 5,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $result = $this->service->incrementReservedCount($event->id);

        // Assert
        $this->assertTrue($result);
        $event->refresh();
        $this->assertEquals(6, $event->reserved_count);
    }

    /**
     * Test increment reserved count fails when at capacity.
     */
    public function test_increment_reserved_count_fails_at_capacity(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 10,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $result = $this->service->incrementReservedCount($event->id);

        // Assert
        $this->assertFalse($result);
        $event->refresh();
        $this->assertEquals(10, $event->reserved_count);
    }

    /**
     * Test decrement reserved count succeeds when count > 0.
     */
    public function test_decrement_reserved_count_succeeds_when_positive(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 5,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $result = $this->service->decrementReservedCount($event->id);

        // Assert
        $this->assertTrue($result);
        $event->refresh();
        $this->assertEquals(4, $event->reserved_count);
    }

    /**
     * Test decrement reserved count fails when count is 0.
     */
    public function test_decrement_reserved_count_fails_when_zero(): void
    {
        // Arrange
        $event = Event::factory()->create([
            'capacity' => 10,
            'reserved_count' => 0,
            'status' => EventStatus::PUBLISHED,
        ]);

        // Act
        $result = $this->service->decrementReservedCount($event->id);

        // Assert
        $this->assertFalse($result);
        $event->refresh();
        $this->assertEquals(0, $event->reserved_count);
    }
}

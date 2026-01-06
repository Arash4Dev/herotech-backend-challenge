<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEventRequest;
use App\Http\Resources\EventCollection;
use App\Http\Resources\EventResource;
use App\Http\Traits\ApiResponse;
use App\Services\EventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Event API Controller.
 *
 * @see Requirements 1.1-1.7, 7.2
 */
class EventController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly EventService $eventService
    ) {}

    /**
     * List events with pagination.
     *
     * GET /api/v1/events
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', '15'), 100);

        $events = $this->eventService->list([], $perPage);

        return $this->successPaginated(new EventCollection($events));
    }

    /**
     * Create a new event.
     *
     * POST /api/v1/events
     */
    public function store(StoreEventRequest $request): JsonResponse
    {
        $event = $this->eventService->create($request->validated());

        return $this->success(
            new EventResource($event),
            [],
            201
        );
    }

    /**
     * Get event details.
     *
     * GET /api/v1/events/{id}
     */
    public function show(int $id): JsonResponse
    {
        $event = $this->eventService->findById($id);

        return $this->success(new EventResource($event));
    }
}

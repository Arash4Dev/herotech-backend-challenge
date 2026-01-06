<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationCollection;
use App\Http\Resources\ReservationResource;
use App\Http\Traits\ApiResponse;
use App\Services\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reservation API Controller.
 *
 * @see Requirements 2.1, 4.1-4.4, 5.1-5.4, 7.2
 */
class ReservationController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ReservationService $reservationService
    ) {}

    /**
     * Create a reservation for an event.
     *
     * POST /api/v1/events/{eventId}/reservations
     */
    public function store(Request $request, int $eventId): JsonResponse
    {
        $userId = $this->getUserId($request);

        $reservation = $this->reservationService->reserve($eventId, $userId);

        return $this->success(
            new ReservationResource($reservation->load('event')),
            [],
            201
        );
    }

    /**
     * List user's reservations.
     *
     * GET /api/v1/me/reservations
     */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->getUserId($request);
        $status = $request->query('status');
        $perPage = min((int) $request->query('per_page', '15'), 100);

        $reservations = $this->reservationService->getUserReservations(
            $userId,
            is_string($status) ? $status : null,
            $perPage
        );

        return $this->successPaginated(new ReservationCollection($reservations));
    }

    /**
     * Cancel a reservation.
     *
     * POST /api/v1/reservations/{id}/cancel
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $userId = $this->getUserId($request);

        $reservation = $this->reservationService->cancel($id, $userId);

        return $this->success(new ReservationResource($reservation->load('event')));
    }

    /**
     * Get user ID from request.
     *
     * Supports both Sanctum auth and test mode (AUTH_ENABLED=false).
     */
    private function getUserId(Request $request): int
    {
        // If authenticated via Sanctum
        if ($request->user()) {
            return $request->user()->id;
        }

        // Test mode: use X-Test-User-ID header
        $testUserId = $request->header('X-Test-User-ID');
        if ($testUserId !== null && config('auth.enabled') === false) {
            return (int) $testUserId;
        }

        // Fallback for testing - should not reach here in production
        return 1;
    }
}

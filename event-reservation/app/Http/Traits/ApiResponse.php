<?php

namespace App\Http\Traits;

use App\Enums\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * API Response Trait.
 *
 * Provides standardized JSON response format for all API endpoints.
 * All responses include request_id for traceability.
 *
 * @see Requirements 7.3, 7.4
 */
trait ApiResponse
{
    /**
     * Return a success response.
     *
     * @param  mixed  $data  Response data (Resource, Collection, or array)
     * @param  array<string, mixed>  $meta  Optional metadata (pagination, etc.)
     * @param  int  $statusCode  HTTP status code (default 200)
     */
    protected function success(
        mixed $data,
        array $meta = [],
        int $statusCode = 200
    ): JsonResponse {
        $requestId = $this->getRequestId();

        $response = [
            'success' => true,
            'data' => $data instanceof JsonResource
                ? $data->resolve(request())
                : $data,
            'request_id' => $requestId,
        ];

        if (! empty($meta)) {
            $response['meta'] = $meta;
        }

        return response()
            ->json($response, $statusCode)
            ->header('X-Request-ID', $requestId);
    }

    /**
     * Return a success response with pagination metadata.
     *
     * @param  ResourceCollection  $collection  Paginated collection
     * @param  int  $statusCode  HTTP status code (default 200)
     */
    protected function successPaginated(
        ResourceCollection $collection,
        int $statusCode = 200
    ): JsonResponse {
        $requestId = $this->getRequestId();
        $paginator = $collection->resource;

        $response = [
            'success' => true,
            'data' => $collection->resolve(request()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'request_id' => $requestId,
        ];

        return response()
            ->json($response, $statusCode)
            ->header('X-Request-ID', $requestId);
    }

    /**
     * Return an error response.
     *
     * @param  ErrorCode  $errorCode  Error code enum
     * @param  string|null  $message  Custom message (uses default if null)
     * @param  array<string, mixed>  $details  Additional error details
     */
    protected function error(
        ErrorCode $errorCode,
        ?string $message = null,
        array $details = []
    ): JsonResponse {
        $requestId = $this->getRequestId();

        $response = [
            'success' => false,
            'error' => [
                'code' => $errorCode->value,
                'message' => $message ?? $errorCode->defaultMessage(),
            ],
            'request_id' => $requestId,
        ];

        if (! empty($details)) {
            $response['error']['details'] = $details;
        }

        return response()
            ->json($response, $errorCode->httpStatus())
            ->header('X-Request-ID', $requestId);
    }

    /**
     * Get request ID from request attributes.
     */
    private function getRequestId(): string
    {
        return request()->attributes->get('request_id') ?? \Illuminate\Support\Str::uuid()->toString();
    }
}

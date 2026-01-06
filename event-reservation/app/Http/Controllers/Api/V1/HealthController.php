<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Health Check API Controller.
 *
 * @see Requirements 10.1-10.4
 */
class HealthController extends Controller
{
    use ApiResponse;

    /**
     * Health check endpoint.
     *
     * GET /api/v1/health
     */
    public function __invoke(): JsonResponse
    {
        $services = [
            'mysql' => $this->checkMysql(),
            'redis' => $this->checkRedis(),
        ];

        $allHealthy = ! in_array('down', $services, true);

        if ($allHealthy) {
            return $this->success([
                'status' => 'healthy',
                'services' => $services,
            ]);
        }

        return $this->error(
            ErrorCode::SERVICE_UNHEALTHY,
            'One or more services are down',
            ['services' => $services]
        );
    }

    /**
     * Check MySQL connectivity.
     */
    private function checkMysql(): string
    {
        try {
            DB::select('SELECT 1');

            return 'up';
        } catch (\Throwable) {
            return 'down';
        }
    }

    /**
     * Check Redis connectivity.
     */
    private function checkRedis(): string
    {
        try {
            /** @var \Illuminate\Redis\Connections\Connection $connection */
            $connection = Redis::connection();
            $connection->command('ping');

            return 'up';
        } catch (\Throwable) {
            return 'down';
        }
    }
}

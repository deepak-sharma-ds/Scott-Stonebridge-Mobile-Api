<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\Services\ThemeStatusServiceInterface;
use App\Http\Controllers\Base\BaseApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Theme Status Controller (v1)
 *
 * Exposes the seasonal theme toggle (winter snowfall/animations and header/tab styling)
 * to the mobile app. Public endpoint - works for guests and logged-in users.
 */
class ThemeStatusController extends BaseApiController
{
    public function __construct(
        protected ThemeStatusServiceInterface $themeStatusService
    ) {}

    /**
     * Get the winter theme status.
     *
     * GET /api/v1/theme/winter-status
     */
    public function winterStatus(): JsonResponse
    {
        try {
            return $this->success(
                'Winter theme status retrieved successfully',
                ['winter_theme' => $this->themeStatusService->isWinterThemeEnabled()]
            );
        } catch (\Throwable $e) {
            Log::error('Failed to fetch winter theme status', [
                'correlation_id' => $this->getCorrelationId(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->error(
                'Failed to fetch winter theme status',
                [],
                [],
                500
            );
        }
    }
}

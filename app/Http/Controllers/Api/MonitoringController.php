<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MonitoringService;
use Illuminate\Http\JsonResponse;

class MonitoringController extends Controller
{
    public function index(string $key, MonitoringService $service): JsonResponse
    {
        // Fails closed: with MONITORING_KEY unset the endpoint does not exist.
        $expected = (string) config('services.monitoring.key', '');
        if ($expected === '' || !hash_equals($expected, $key)) {
            abort(404);
        }

        // Never let a proxy or CDN serve a cached copy: a stale monitoring
        // response reads as a healthy project long after it stopped being one.
        return response()->json($service->report())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }
}

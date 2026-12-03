<?php
/**
 * Health check routes (bypass most middleware for load balancers / k8s / monitoring)
 *
 * BUGFIX-HEALTH-ROUTES-2026-06: Standard version-less health endpoints
 * registered first so they cannot be shadowed by application middleware
 * groups or catch-all 404 handlers.
 */

use Core\Router;

$router = app()->router;

// Simple liveness probe (FIX-X112: closure → HealthCheckController::basic — رفتار عیناً حفظ شده)
$router->get('/health', ['App\Controllers\Api\HealthCheckController', 'basic']);

// Liveness — is the process alive?
$router->get('/health/live', ['App\Controllers\Api\HealthCheckController', 'live']);

// Readiness — can the process serve traffic?
$router->get('/health/ready', ['App\Controllers\Api\HealthCheckController', 'ready']);

// API health alias
$router->get('/api/health', ['App\Controllers\Api\HealthCheckController', 'live']);

// Ping (legacy — FIX-X112: closure → HealthCheckController::ping)
$router->get('/ping', ['App\Controllers\Api\HealthCheckController', 'ping']);

// Distributed system health / metrics endpoints (version-less monitoring aliases)
$router->get('/health/distributed', ['App\\Controllers\\Api\\HealthCheckController', 'distributed']);
$router->get('/metrics/distributed', ['App\\Controllers\\Api\\HealthCheckController', 'metrics']);

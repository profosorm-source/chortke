<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap/app.php';

$analytics = app(\App\Services\Analytics\AnalyticsService::class);
$users = $analytics->getUserMetrics();
$tasks = $analytics->getTaskMetrics();
$fin   = $analytics->getTransactionMetrics();
$lot   = $analytics->getLotteryStats();
echo "users: total=" . ($users['total_users'] ?? '?') . " active=" . ($users['active_users'] ?? '?') . "\n";
echo "tasks: completed_total=" . ($tasks['completed_total'] ?? '?') . "\n";
echo "fin: deposits=" . ($fin['deposits']['count'] ?? '?') . " withdrawals=" . ($fin['withdrawals']['count'] ?? '?') . " payments=" . ($fin['payments']['count'] ?? '?') . "\n";
echo "lottery: completed_rounds=" . ($lot['completed_rounds'] ?? '?') . "\n";

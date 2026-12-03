<?php
declare(strict_types=1);
chdir('/home/z/my-project/repo-zip/extracted/chortke');
require 'cron.php';
$c = Core\Container::getInstance();
$svc = $c->make(\App\Services\User\UserLevelService::class);
$n = $svc->monthlyReset();
echo "reset_users={$n}" . PHP_EOL;

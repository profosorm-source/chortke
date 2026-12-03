<?php
declare(strict_types=1);
chdir('/home/z/my-project/repo-zip/extracted/chortke');
require 'cron.php'; // بوتِ همان کانتینرِ واقعی کرون
$c = Core\Container::getInstance();
$dec = $c->make(\App\Services\AntiFraud\RiskDecisionService::class);
var_export($dec->decide(3, ['action' => 'general']));
echo PHP_EOL;
$sq = $c->make(\App\Services\Score\ScoreQueryService::class);
echo "effective raw fraud score: " . $sq->getScore('user', 3, 'fraud') . PHP_EOL;

<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\LoggerInterface;

/**
 * لاگر جایگزین (Fallback) که هنگام در دسترس نبودنِ لاگر اصلی (مثلاً پیش از بوت کامل
 * کانتینر یا در شرایط خطا) استفاده می‌شود تا فراخوانی logger() هرگز باعث کرش اپ نشود.
 *
 * خروجی به error_log سیستم نوشته می‌شود (نه null) تا اطلاعات تشخیصی از دست نرود.
 */
final class FallbackLogger implements LoggerInterface
{
    public function emergency(string|\Stringable $message, array $context = []): void { $this->write('emergency', $message, $context); }
    public function alert(string|\Stringable $message, array $context = []): void { $this->write('alert', $message, $context); }
    public function critical(string|\Stringable $message, array $context = []): void { $this->write('critical', $message, $context); }
    public function error(string|\Stringable $message, array $context = []): void { $this->write('error', $message, $context); }
    public function warning(string|\Stringable $message, array $context = []): void { $this->write('warning', $message, $context); }
    public function notice(string|\Stringable $message, array $context = []): void { $this->write('notice', $message, $context); }
    public function info(string|\Stringable $message, array $context = []): void { $this->write('info', $message, $context); }
    public function debug(string|\Stringable $message, array $context = []): void { $this->write('debug', $message, $context); }
    public function log(mixed $level, string|\Stringable $message, array $context = []): void { $this->write(is_string($level) ? $level : str_value($level), $message, $context); }
    public function activity(string $action, string $description, ?int $userId = null, array $metadata = []): void { $this->write('info', "[activity] {$action}: {$description}", $metadata); }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string|\Stringable $message, array $context): void
    {
        // 🛡️ FIX-S31-40: همان پاکسازیِ «منبع واحد» (Core\Logger::redact) روی پیام و
        // context — قبلاً FallbackLogger بدون هیچ ماسکی مقادیر حساس را به
        // STDOUT/error_log می‌ریخت. اگر خود Core\Logger در دسترس نباشد (پیش از بوت
        // کامل کانتینر) بی‌صدا رد می‌شویم تا نقش fail-safe این کلاس حفظ شود.
        try {
            if (class_exists(\Core\Logger::class)) {
                $message = (string)\Core\Logger::redact((string)$message);
                $redactedContext = \Core\Logger::redact($context);
                if (is_array($redactedContext)) {
                    $context = $redactedContext;
                }
            }
        } catch (\Throwable) {
            // بی‌صدا — لاگر جایگزین هرگز نباید خودش منبع خطا شود
        }
        $ctx = $context !== [] ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        // دستور ایستای راند ۶۵ (②): timestamp جلالی + HH:MM:SS (ارقام لاتین برای grep دوستی)
        $ts = function_exists('jalali_date')
            ? jalali_date('Y/m/d H:i:s', time())
            : date('Y-m-d H:i:s');
        $line = "[fallback-logger][{$level}][{$ts}] " . (string)$message . $ctx;
        if (PHP_SAPI === 'cli') {
            echo $line . PHP_EOL;
            if (defined('STDOUT')) {
                @fflush(STDOUT);
            }
            return;
        }
        @error_log($line);
    }
}

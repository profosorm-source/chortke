<?php

namespace App\Utils\Sentry;

/**
 * 🔍 StackTraceAnalyzer - تحلیل‌گر پیشرفته Stack Trace
 * 
 * قابلیت‌ها:
 * - تحلیل کامل stack trace
 * - شناسایی vendor vs app code
 * - استخراج context (کدهای اطراف خط خطا)
 * - تشخیص framework-specific errors
 */
class StackTraceAnalyzer
{
    private string $appBasePath;
    /** @var list<string> */
    private array $vendorPaths = ['/vendor/', '/node_modules/'];
    
    public function __construct() {
        $this->appBasePath = realpath(dirname(__DIR__, 3)) . '/';
    }

    /**
     * 🎯 Analyze - تحلیل کامل stack trace
     */
    /** @return array<string, mixed> */
    public function analyze(\Throwable $exception): array
    {
        $frames = [];
        $trace = $exception->getTrace();
        
        // اضافه کردن frame اصلی (محل وقوع exception)
        array_unshift($trace, [
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'function' => '{main}',
            'class' => null,
            'type' => null,
            'args' => [],
        ]);

        foreach ((array)$trace as $index => $frame) {
            $analyzedFrame = $this->analyzeFrame($frame, $index);
            if ($analyzedFrame) {
                $frames[] = $analyzedFrame;
            }
        }

        return [
            'frames' => $frames,
            'frames_count' => count($frames),
            'app_frames_count' => count(array_filter($frames, fn(array $f) => (bool)($f['in_app'] ?? false))),
        ];
    }

    /**
     * 🔬 Analyze Frame - تحلیل یک frame
     */
    /**
     * @param array<string, mixed> $frame
     * @return array<string, mixed>|null
     */
    private function analyzeFrame(array $frame, int $index): ?array
    {
        $file = str_value($frame['file'] ?? '');
        $line = $frame['line'] ?? null;

        if ($file === '') {
            return null; // Internal functions بدون file
        }

        // مسیر نسبی
        $relativePath = $this->getRelativePath($file);
        
        // تشخیص app code vs vendor
        $inApp = !$this->isVendorCode($file);

        // خواندن context (خطوط اطراف) — FIX-S31-01: فقط ۳ خط، مسیرهای حساس مستثنا
        $context = $this->extractContext($file, $line === null ? null : int_value($line));

        return [
            // 🛡️ FIX-S31R3 (F1 — تصمیم کارفرما به رفع): کلید «file» مسیر نسبیِ
            // میزبان-ناوابسته است. سه مصرف‌کنندهٔ SentryErrorMonitor
            // (generateFingerprint / handleAlerting-metadata / getCulprit)
            // $frame['file'] می‌خوانند؛ نبودِ کلید ⇒ همیشه null ⇒
            //   ①) اثر انگشت به «کلاس+خط+پیام» فرو می‌ریخت (ایسوی متفاوت با
            //       پیام یکسان از فایل‌های متفاوت یکی می‌شد؛ ایسوی یکسان از
            //       خطهای متفاوت دو تا) ⇒ throttle/dedup وعده‌شدهٔ S31-25
            //       عملاً روی عنوان کار می‌کرد؛
            //   ②) sentry_issues.culprit همیشه NULL می‌ماند (پرس‌وجوی
            //       hotspot ایسوهای داغ از ستون خالی می‌خواند).
            // مقدار = همان مسیر نسبی (filename) تا بین میزبان‌های استقرار
            // پایدار بماند؛ abs_path کامل جدا حفظ شد. ویوی issue-details از
            // قبل زنجیرهٔ filename ?? file ?? abs_path را می‌خواند.
            'file' => $relativePath,
            'abs_path' => $file,
            'filename' => $relativePath,
            'line' => $line,
            'function' => $this->formatFunction($frame),
            'module' => $this->extractModule($file),
            'in_app' => $inApp,
            'context_line' => $context['line'] ?? null,
            'pre_context' => $context['pre'] ?? [],
            'post_context' => $context['post'] ?? [],
            // 🛡️ FIX-S31-01: آرگومان‌ها فقط به‌صورت «نوع/طول» خلاصه می‌شوند — هیچ
            // مقدار خام ذخیره نمی‌شود. آرگومان‌های موضعی (کلید عددی) پیش‌تر هیچ
            // پاکسازی کلید-محوری نداشتند و رمز/توکن/شماره کارت تا ۲۰۰ نویسنده اول
            // عیناً در sentry_events.stack_trace می‌رفت (خطوط ۱۸۸ دور R2 هم چون
            // sanitizeValue مقدار رشته‌ای را با mb_substr نگه می‌داشت). حالت
            // «string(12)» قابل گزارش ولی بی‌محتواست.
            'vars' => $this->summarizeVars(is_array($frame['args'] ?? null) ? $frame['args'] : []),
            'vars_redacted' => true,
        ];
    }

    /**
     * 📝 Extract Context - استخراج خطوط اطراف
     */
    /** @return array<string, mixed> */
    private function extractContext(string $file, ?int $line, int $contextLines = 3): array
    {
        if (!$line || !is_readable($file)) {
            return [];
        }

        // 🛡️ FIX-S31-01: فایل‌های پیکربندی/محیط — هیچ خط سورسی ذخیره نکن
        // (مقادیر راز config/.env نباید از مسیر خطا به sentry_events بریزد)
        $normalized = str_replace('\\', '/', $file);
        $sensitivePatterns = ['/config/', '/.env', '/settings', 'secret', 'credential', 'apikey', 'private'];
        foreach ($sensitivePatterns as $pat) {
            if (stripos($normalized, $pat) !== false) {
                return [];
            }
        }

        try {
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $lineIndex = $line - 1; // 0-indexed

            if (!isset($lines[$lineIndex])) {
                return [];
            }

            $start = max(0, $lineIndex - $contextLines);
            $end = min(count($lines) - 1, $lineIndex + $contextLines);

            return [
                'line' => $lines[$lineIndex],
                'pre' => array_slice($lines, $start, $lineIndex - $start),
                'post' => array_slice($lines, $lineIndex + 1, $end - $lineIndex),
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 🔧 Format Function
     */
    /** @param array<string, mixed> $frame */
    private function formatFunction(array $frame): string
    {
        $function = str_value($frame['function'] ?? '');
        
        if (isset($frame['class'])) {
            $type = str_value($frame['type'] ?? '::');
            return str_value($frame['class']) . $type . $function;
        }
        
        return $function;
    }

    /**
     * 📦 Extract Module
     */
    private function extractModule(string $file): ?string
    {
        // استخراج namespace/module از مسیر فایل
        $relativePath = $this->getRelativePath($file);
        
        if (preg_match('#^app/([^/]+)/#', $relativePath, $matches)) {
            return $matches[1];
        }
        
        if (preg_match('#^vendor/([^/]+)/([^/]+)/#', $relativePath, $matches)) {
            return $matches[1] . '/' . $matches[2];
        }
        
        return null;
    }

    /**
     * 🧹 Summarize Vars — FIX-S31-01
     * هر آرگومان فقط با «نوع/طول» معرفی می‌شود؛ محتوا هرگز ذخیره نمی‌شود.
     * @param array<int|string, mixed> $vars
     * @return array<int|string, string>
     */
    private function summarizeVars(array $vars): array
    {
        $summary = [];
        foreach ($vars as $key => $value) {
            $summary[$key] = $this->summarizeValue($value, 0);
        }
        return $summary;
    }

    private function summarizeValue(mixed $value, int $depth): string
    {
        if ($depth > 2) {
            return '[deep]';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'bool(' . ($value ? 'true' : 'false') . ')';
        }
        if (is_int($value) || is_float($value)) {
            // عدد خودش راز نیست؛ اما برای یکسان‌سازی «نوع» را نگه می‌داریم نه مقدار را.
            return is_int($value) ? 'int' : 'float';
        }
        if (is_string($value)) {
            return 'string(' . strlen($value) . ')';
        }
        if (is_array($value)) {
            return 'array(' . count($value) . ')';
        }
        if (is_object($value)) {
            return 'object(' . get_class($value) . ')';
        }
        return gettype($value);
    }

    /**
     * 🏠 Get Relative Path
     */
    private function getRelativePath(string $file): string
    {
        if (str_starts_with($file, $this->appBasePath)) {
            return substr($file, strlen($this->appBasePath));
        }
        return $file;
    }

    /**
     * 📦 Is Vendor Code
     */
    private function isVendorCode(string $file): bool
    {
        foreach ($this->vendorPaths as $vendorPath) {
            if (str_contains($file, $vendorPath)) {
                return true;
            }
        }
        return false;
    }
}

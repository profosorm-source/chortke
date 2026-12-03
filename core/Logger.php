<?php

declare(strict_types=1);

namespace Core;

use App\Contracts\LoggerInterface;
use App\Services\LogService;

/**
 * Logger — Facade/Wrapper (PSR-3 Compatible)
 *
 * این کلاس فقط یک wrapper ساده است که همه کال‌ها را به LogService می‌فرستد
 * هیچ منطقی اینجا نیست - فقط delegate کردن
 * (استثنای شناخته‌شده: پاکسازی مقادیر حساس 🛡️ FIX-S31-40 — منطق در
 * Logger::redact/redactSensitiveValues متمرکز شده تا منبع واحد پروژه باشد)
 *
 * استفاده:
 *   - در سرویس‌ها: DI injection
 *   - در کنترلرها: DI injection
 *   - متدهای اضافی: system(), activity(), audit(), security(), performance()
 */
class Logger implements LoggerInterface
{
    private LogService $logService;
    private ?int $userId = null;
    /** @var array<string, mixed> */
    private array $defaultContext = [];

    /**
     * 🛡️ FIX-S31-40 (گسترش FIX-S15-1 — CWE-532): تطبیق کلید حساس از «فهرست دقیق»
     * به «توکن‌سازی» ارتقا یافت. قبلاً refreshToken / x-api-key / passwd و
     * نام‌های هم‌شکل دیگر پوشش داده نمی‌شدند؛ اکنون کلید ابتدا camelCase شکسته و
     * روی جداکننده‌های غیرالفبایی‌رقمی توکن می‌شود (x-api-key ⇒ [x, api, key])
     * و توکن‌ها با فهرست‌های زیر مقایسه می‌شوند — «تساوی» یا «پیشوند»، نه
     * زیررشتهٔ خام؛ در نتیجه false positiveهایی مثل company/keyword (که شامل
     * pan/key اند) مثل قبل رخ نمی‌دهد و نام کلید در خروجی حفظ می‌شود.
     */

    /** توکن‌هایی که فقط با «تساوی کامل» حساس‌اند (pan ≠ company، auth ≠ author). */
    private const SENSITIVE_TOKENS_EXACT = [
        'pass', 'passwd', 'pwd', 'passcode', 'passphrase',
        'auth', 'authorization', 'credential', 'credentials',
        'cookie', 'session', 'csrf', 'otp', 'pin', 'pincode',
        'pan', 'card', 'cvv', 'cvc', 'ssn', 'iban', 'sheba',
        'refresh', 'bearer',
    ];

    /** توکن‌هایی که به‌صورت «پیشوند توکن» (startsWith) حساس‌اند. */
    private const SENSITIVE_TOKENS_PREFIX = [
        'password', 'secret', 'token', 'apikey',
    ];

    /**
     * 🛡️ FIX-R31R2 (رانش تست S15 — همان فلسفهٔ KEY_TOKEN_QUALIFIERS): پسوندِ
     * فراداده‌ای پس از پیشوند حساس یعنی مقدار «نام/شناسه/نوع» است نه خودِ راز —
     * token_name/secret_id/password_id/apikey_label ماسک نمی‌شوند (قلم
     * فراداده)، ولی token/token_value/refresh_token همچنان ماسک می‌شوند.
     * تست سنجش: S15UserControllerSecurityTest (کلید token_name نباید ماسک شود).
     */
    private const SENSITIVE_PREFIX_BENIGN_SUFFIXES = [
        'name', 'id', 'type', 'label', 'count', 'length', 'field', 'title', 'column', 'index',
    ];

    /**
     * توکن «key/keys» فقط وقتی حساس است که تنها توکنِ کلید باشد یا توکنِ پیش از
     * آن یکی از این کیفای‌کننده‌ها باشد — primary_key و keyword ماسک نمی‌شوند
     * ولی api_key / private_key / access_key / public_key بله.
     */
    private const KEY_TOKEN_QUALIFIERS = [
        'api', 'public', 'private', 'secret', 'access',
        'signature', 'hmac', 'auth', 'session', 'license',
    ];

    /** عبارت‌های چند-توکنی حساس (مثل account_number ⇒ «account number»). */
    private const SENSITIVE_TOKEN_PHRASES = [
        'account number', 'account no',
    ];

    public function __construct(LogService $logService) {
    $this->logService = $logService;
}

    /**
     * تنظیم User ID برای لاگ‌های بعدی
     */
    public function setUserId(?int $userId): self
    {
        $this->userId = $userId;
        return $this;
    }


    /** @param array<string, mixed> $context */
    public function withContext(array $context): self
    {
        $this->defaultContext = array_merge($this->defaultContext, $context);
        return $this;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function enrich(array $context): array
    {
        $traceContext = function_exists('get_trace_context') ? get_trace_context() : [
            'trace_id' => $_SERVER['HTTP_X_TRACE_ID'] ?? ($_SERVER['REQUEST_ID'] ?? null),
            'span_id' => $_SERVER['HTTP_X_SPAN_ID'] ?? null,
            'parent_span_id' => $_SERVER['HTTP_X_PARENT_SPAN_ID'] ?? null,
        ];

        $enriched = array_merge(
            [
                'request_id' => $_SERVER['REQUEST_ID'] ?? ($_SERVER['HTTP_X_REQUEST_ID'] ?? null),
                'trace_id' => $traceContext['trace_id'] ?? null,
                'span_id' => $traceContext['span_id'] ?? null,
                'parent_span_id' => $traceContext['parent_span_id'] ?? null,
            ],
            $this->defaultContext,
            $context
        );

        // FIX-S4-2: آخرین خط دفاعی در سطح facade — شناسه‌های همبستگی (چه از هدر کاربر
        // آمده باشند و چه از context فراخواننده مثل meta صف) پیش از رسیدن به sink لاگ
        // به الگوی canonical محدود می‌شوند؛ مقدار طولانی/چندخطی/غیرمجاز → null
        // (ضد تزریق لاگ، ضد سیل‌آب حجمی، حفظ UTF-8 معتبر برای json_encode).
        foreach (['request_id', 'trace_id', 'span_id', 'parent_span_id'] as $correlationKey) {
            $correlationValue = $enriched[$correlationKey] ?? null;
            if ($correlationValue === null) {
                continue;
            }
            if (is_string($correlationValue)) {
                $correlationValue = trim($correlationValue);
                if ($correlationValue !== '' && preg_match('/^[\w.\-:]{1,128}$/', $correlationValue) === 1) {
                    continue; // معتبر — دست‌نخورده
                }
            }
            $enriched[$correlationKey] = null;
        }

        return self::redactSensitiveValues($enriched);
    }

    /**
     * FIX-S15-1 (CWE-532) + 🛡️ FIX-S31-40: آخرین خط دفاعی در سطح facade — هیچ
     * مقداری از کلیدهای حساس (در هر عمق از context) به sink لاگ نمی‌رسد. مقادیر
     * اسکالر به [redacted] و مقادیر غیراسکالر به [redacted:<type>] تبدیل می‌شوند؛
     * نام کلیدها حفظ می‌شود. کلیدهای غیرحساس بازگشتی پیمایش می‌شوند و مقادیر
     * رشته‌ایِ غیرحساس هم از الگوهای key=value/JSON عبور می‌کنند (بند b یافته)
     * تا SQL/کوئری‌استرینگِ حاوی رمز داخل context هم پاک شود.
     *
     * 🛡️ FIX-S31-40: متد «static» شد تا از FallbackLogger و شنونده‌های حسابرسی
     * (منبع واحد پاکسازی — Logger::redact) بدون نمونه‌سازی قابل استفاده باشد.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function redactSensitiveValues(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && self::isSensitiveLogKey($key)) {
                $redacted[$key] = '[redacted' . (is_scalar($value) || $value === null ? '' : ':' . strtolower(gettype($value))) . ']';
                continue;
            }
            if (is_array($value)) {
                $redacted[$key] = self::redactSensitiveValues($value);
            } elseif (is_string($value)) {
                $redacted[$key] = self::maskStringSecrets($value);
            } else {
                $redacted[$key] = $value;
            }
        }
        return $redacted;
    }

    /**
     * 🛡️ FIX-S31-40: منبع واحد پاکسازی برای کل پروژه (Logger + FallbackLogger +
     * شنونده‌های حسابرسی). ورودی آرایه ⇒ پاکسازی کلیدمحورِ بازگشتی؛ ورودی رشته ⇒
     * ماسک الگو-محور (key=value / "key": "..." / key: value / Bearer).
     * بقیه انواع دست‌نخورده برمی‌گردند.
     */
    public static function redact(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::maskStringSecrets($value);
        }
        if (is_array($value)) {
            return self::redactSensitiveValues($value);
        }
        return $value;
    }

    /**
     * 🛡️ FIX-S31-40 (بند b): ماسک الگو-محور مقادیرِ داخل «رشتهٔ پیام» — ساده و
     * عمداً محافظه‌کارانه؛ کلید تشخیص‌داده‌شده حساس باشد فقط «مقدار» با ***
     * جایگزین می‌شود. الگوها:
     *   ۱) هدر Bearer/JWT خام
     *   ۲) JSON با نقل‌قول:   "password": "abc"  ⇒  "password": "***"
     *   ۳) کوئری‌استرینگ/CLI:  password=abc        ⇒  password=***
     *   ۴) فرمت ساده:         password: abc       ⇒  password: ***
     * تشخیص حساس بودن کلید از همان isSensitiveLogKey (توکن‌سازی مشترک) است.
     */
    private static function maskStringSecrets(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        // ۱) توکن Bearer خام در متن (هدر Authorization یا URL)
        $text = preg_replace('/(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i', '$1***', $text) ?? $text;

        // ۲) JSON با نقل‌قول:  "password": "abc"  ⇒  "password": "***"
        // (کلاس کاراکتر عمداً ساده: فقط نقل‌قول و خط جدید حذف می‌شوند)
        $text = preg_replace_callback(
            '/"([^"\n]{1,128})"(\s*:\s*)"([^"\n]*)"/',
            static fn (array $m): string => self::isSensitiveLogKey($m[1])
                ? '"' . $m[1] . '"' . $m[2] . '"***"'
                : $m[0],
            $text
        ) ?? $text;

        // ۳) key=value (کوئری‌استرینگ، argv، SQL ساده) — نقل‌قول‌ها هم بخشی از مقدارند
        // تا عبارت‌هایی مثل  password = 'secret'  (رایج در پیام استثناهای PDO) ماسک شوند
        // 🛡️ FIX-S31-40 (تکمیل، بازبینی T31-RV): «?» هم به پیشوندهای مجاز اضافه شد —
        // اولین پارامتر کوئری‌استرینگ (مثل ?token=abc در URL لاگ‌شده) قبلاً از ماسک
        // می‌گذشت چون ? در کلاس کاراکتر پیشوند نبود (فقط & و فاصله و مشابهان).
        $text = preg_replace_callback(
            '/(^|[\s&;,\'"{\[(?])([A-Za-z][A-Za-z0-9_\-.]{0,127})\s*=\s*([^\s&,;]+)/',
            static fn (array $m): string => self::isSensitiveLogKey($m[2])
                ? $m[1] . $m[2] . '=***'
                : $m[0],
            $text
        ) ?? $text;

        // ۴) key: value (لاگ‌های متنی/آرایهٔ بدون نقل‌قول) — با lookbehind به‌جای مصرفِ
        // پیشوند تا زنجیره‌های «error: token: abc» هم پوشیده شوند؛ مقدار (tempered)
        // قبل از شروعِ «identifier:» بعدی متوقف می‌شود تا کلیدِ زوج بعدی قورت داده نشود.
        // مقادیرِ «Bearer» و «***» دست نمی‌خورند تا خروجی مرحلهٔ ۱ دوباره ماسک نشود.
        $text = preg_replace_callback(
            '/(?<![\w.\-])([A-Za-z][A-Za-z0-9_\-.]{0,127})\s*:\s*(((?![A-Za-z][A-Za-z0-9_\-.]{0,127}\s*:)[^\s,;:}\]])+)/',
            static fn (array $m): string => (self::isSensitiveLogKey($m[1])
                    && $m[2] !== '***'
                    && strcasecmp($m[2], 'bearer') !== 0)
                ? $m[1] . ': ***'
                : $m[0],
            $text
        ) ?? $text;

        return $text;
    }

    /**
     * 🛡️ FIX-S31-40: تطبیق کلید حساس با توکن‌سازی — ابتدا camelCase شکسته می‌شود
     * (refreshToken ⇒ refresh_token) سپس روی جداکننده‌های غیرالفبایی‌رقمی تقسیم
     * می‌شود (x-api-key ⇒ [x, api, key]). توکن‌ها با فهرست‌های exact/prefix و
     * قاعدهٔ ویژهٔ «key» و عبارت‌های چند-توکنی مقایسه می‌شوند — زیررشتهٔ خام
     * نیست، پس company (شامل pan) و keyword (شامل key) ماسک نمی‌شوند.
     */
    private static function isSensitiveLogKey(string $key): bool
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            return false;
        }

        // camelCase ⇒ snake_case؛ سپس حروف کوچک
        $normalized = strtolower((string)preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $trimmed));

        // توکن‌سازی روی هر کاراکتر غیرالفبایی‌رقمی
        $tokens = preg_split('/[^a-z0-9]+/', $normalized) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $t): bool => $t !== ''));
        if ($tokens === []) {
            return false;
        }

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            // تساوی کامل توکن (pan، auth، ...) — نه پیشوند
            if (in_array($token, self::SENSITIVE_TOKENS_EXACT, true)) {
                return true;
            }

            // پیشوند توکن (password…، token…، secret…، apikey…)
            foreach (self::SENSITIVE_TOKENS_PREFIX as $prefix) {
                if (str_starts_with($token, $prefix)) {
                    // 🛡️ FIX-R31R2: پسوند فراداده‌ای (token_name و امثالش) فراداده است
                    // نه خودِ راز — این تطبیق رد می‌شود تا ادامهٔ توکن‌ها بررسی شود.
                    // دو شکل ممکن است: توکنِ «بعدیِ» جداشده (token _ name) یا پسوندِ
                    // چسبیده درون همان توکن (token_name بعد از camelCase-split).
                    if ($token === $prefix) {
                        $next = $tokens[$i + 1] ?? '';
                        if ($next !== '' && in_array($next, self::SENSITIVE_PREFIX_BENIGN_SUFFIXES, true)) {
                            continue;
                        }
                    } else {
                        $rest = ltrim(substr($token, strlen($prefix)), '_-');
                        if ($rest !== '' && in_array($rest, self::SENSITIVE_PREFIX_BENIGN_SUFFIXES, true)) {
                            continue;
                        }
                    }
                    return true;
                }
            }

            // «key/keys»: تنها توکن کلید، یا پیش از آن کیفای‌کنندهٔ حساس باشد
            if (($token === 'key' || $token === 'keys')
                && ($count === 1 || in_array($tokens[$i - 1] ?? '', self::KEY_TOKEN_QUALIFIERS, true))) {
                return true;
            }
        }

        // عبارت‌های چند-توکنی مثل «account number»
        $joined = ' ' . implode(' ', $tokens) . ' ';
        foreach (self::SENSITIVE_TOKEN_PHRASES as $phrase) {
            if (str_contains($joined, ' ' . $phrase . ' ')) {
                return true;
            }
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PSR-3 METHODS
    // ─────────────────────────────────────────────────────────────────────────

    public function emergency(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('emergency', $message, $this->enrich($context));
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('alert', $message, $this->enrich($context));
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('critical', $message, $this->enrich($context));
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('error', $message, $this->enrich($context));
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('warning', $message, $this->enrich($context));
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('notice', $message, $this->enrich($context));
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('info', $message, $this->enrich($context));
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
        $this->logService->logSystem('debug', $message, $this->enrich($context));
    }

    /**
     * FIX-C71 (یافتهٔ ۷۱): امضا با Psr\Log\LoggerInterface سازگار شد
     * (mixed $level + Stringable) — قبلاً امضای باریک‌تر ارث‌بری از
     * قرارداد PSR-3 را می‌شکست. سطح نامعتبر طبق PSR-3 استثنای مشخص می‌دهد.
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $levelString = is_string($level) ? $level : str_value($level);
        if (!in_array(strtolower($levelString), ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
            throw new \Psr\Log\InvalidArgumentException("Unknown log level: {$levelString}");
        }
        $this->logService->logSystem(strtolower($levelString), (string)$message, $this->enrich($context));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // EXTENDED METHODS (غیر PSR-3 ولی مفید)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * لاگ سیستمی
     */
    /** @param array<string, mixed> $context */
    public function system(string $level, string $message, array $context = []): void
    {
        $this->logService->logSystem($level, $message, $this->enrich($context));
    }

    /**
     * لاگ فعالیت کاربر
     */
    public function activity(string $action, string $description, ?int $userId = null, array $metadata = []): void
    {
        $this->logService->logActivity($action, $description, $userId ?? $this->userId, $this->enrich($metadata));
    }

     /**
     * لاگ امنیتی
     */
    /** @param array<string, mixed> $context */
    public function security(string $level, string $message, array $context = []): void
    {
        $rawType = $context['type'] ?? 'security';
        $type = is_string($rawType) && preg_match('/^[a-z][a-z0-9_.-]{0,63}$/', $rawType) === 1
            ? $rawType
            : 'security';

        $this->logService->logSecurity($type, $message, $level, $this->enrich($context));
    }

    /**
     * لاگ Performance
     */
    /** @param array<string, mixed> $context */
    public function performance(string $metric, float $value, array $context = []): void
    {
        $this->logService->logPerformance($metric, $value, $this->enrich($context));
    }

    /**
 * لاگ Exception
 */
/** @param array<string, mixed> $context */
public function exception(\Throwable $e, string $message = '', array $context = []): void
{
    $context['exception'] = get_class($e);
    // 🛡️ FIX-S31-40 (بند c): پیام استثنا ممکن است SQL/پارامتر واقعی داشته باشد —
    // با ماسک الگو-محور (key=value / "key": "..." / Bearer) پاک می‌شود.
    $context['exception_message'] = self::maskStringSecrets($e->getMessage());
    $context['file'] = $e->getFile();
    $context['line'] = $e->getLine();

    // M25 Fix: ثبت ردپا (Trace) خطاها حتی در پروداکشن جهت دیباگ اصولی حوادث در اولین فرصت
    // اما در حالت عملیاتی طول کمتری (مثلاً ۲۵۰۰ کاراکتر) را ذخیره می‌کنیم تا دیتابیس سنگین نشود
    $isDebug = (bool) config('app.debug', false);
    $traceLimit = $isDebug ? 8000 : 2500;
    // 🛡️ FIX-S31-40 (بند c): trace نیز از همان ماسک رشته‌ای عبور می‌کند
    $context['trace'] = self::maskStringSecrets(mb_substr($e->getTraceAsString(), 0, $traceLimit));

    // 🛡️ FIX-S31-40 (بند c): خودِ پیام نهایی هم ماسک می‌شود (enrich فقط context را می‌پوشاند)
    $this->error(self::maskStringSecrets($message !== '' ? $message : $e->getMessage()), $context);
}
}


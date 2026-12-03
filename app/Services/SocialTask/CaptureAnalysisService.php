<?php

declare(strict_types=1);

namespace App\Services\SocialTask;

/**
 * CaptureAnalysisService — تحلیل آماری سمت‌سرورِ ویژگی‌های فریم‌های دوربین.
 *
 * 🛡️ FIX-F21-01 (بازبینی بخش ۲۱ — گزینهٔ C ترکیبی، تصمیم مالک):
 * پیش از این فیکس، camera_score و frame_count فقط اعدادِ ادعاییِ کلاینت
 * بودند (فقط clamp می‌شدند) و هیچ محاسبهٔ مستقلِ سمت‌سرور روی محتوای capture
 * انجام نمی‌شد. این سرویس هستهٔ رفعِ ریشه‌ای است:
 *
 *  - کلاینت (وب/موبایل) به‌جای «امتیاز»، ویژگی‌های استخراج‌شدهٔ محلی از
 *    فریم‌ها را می‌فرستد: زمان‌بندی نمونه‌برداری + روشنایی میانگین + انحراف
 *    معیار روشنایی (نویز سنسور) + ابعاد نمونه. هیچ تصویر خامی منتقل یا
 *    ذخیره نمی‌شود (قرارداد محصول: عکس هرگز ذخیره یا ارسال نمی‌شود).
 *  - سرور (CPU-only، بدون GPU و بدون ML) قوانین آماری قطعی را اجرا می‌کند و
 *    «حکم» (pass/weak/fail) و «امتیاز سرور» را تولید می‌کند. امتیازِ ادعایی
 *    کلاینت دیگر هیچ نقشی در امتیازدهی ندارد (فقط در server_analysis برای
 *    ممیزی نگه داشته می‌شود).
 *
 * مدل تهدید (خوداظهاری → مدرک آماری):
 *  - آپلود تصویر ثابت: spread روشنایی ≈ صفر + نویز سنسور ≈ صفر → fail
 *  - لنز پوشانده/سیاهی کامل: میانگین روشنایی < آستانه → fail
 *  - حلقهٔ ویدیویی/تکرار فریم: همهٔ دلتای زمانی/روشنایی متوالی یکسان → fail
 *  - ربات با فواصل دقیقاً مساوی: CV بازه‌ها < 0.05 → جریمه
 *  - فریم کمتر از حداقل / زمان‌بندی ناسازگار → fail
 *  جعل این ویژگی‌ها از سمت کلاینت همچنان «ممکن اما فعلاً پرهزینه» است؛ به‌همین
 *  دلیل contribution دوربین با سقف config محدود می‌ماند و attestation
 *  (اختیاری) و fraud-guard روی همین داده‌ها سنجاق می‌شوند. جمعِ لایه‌ها =
 *  شعاع انفجار محدود، حتی اگر یک لایه دور زده شود.
 */
final class CaptureAnalysisService
{
    /** حداقل تعداد فریم معتبر برای تحلیل (وب‌کلاینتِ مرجع ۴ نمونه می‌فرستد) */
    public const MIN_FRAMES = 3;
    /** حداکثر فریم قابل پذیرش در یک ارسال (سقف سربار) */
    public const MAX_FRAMES = 12;

    /** آستانه‌های قطعی — هر تغییر = تغییر قرارداد تست‌های Pkg21 */
    private const MIN_WINDOW_MS = 300;
    private const MAX_WINDOW_MS = 30000;
    private const LENS_COVERED_MEAN_LUM = 8.0;   // میانگین روشنایی کمتر از این = لنز پوشانده/سیاه
    private const SCENE_FLAT_SPREAD = 2.0;       // بیشینه-کمینه روشنایی زیر این = صحنهٔ ثابت (تصویر)
    private const SENSOR_NOISE_PRESENT = 0.75;   // میانگین std فریم‌ها بالای این = نویز سنسور واقعی
    private const SENSOR_NOISE_ABSENT = 0.5;     // std موجود ولی زیر این = بی‌نویز (تصویر رندرشده)
    private const TIMING_NATURAL_CV = 0.08;      // ضریب تغییرات بازه‌ها بالای این = زمان‌بندی انسانی
    private const TIMING_ROBOTIC_CV = 0.05;      // زیر این = فواصل دقیقاً مساوی (ربات/اسکریپت)
    private const DUPLICATE_LUM_EPS = 0.05;      // هم‌ارزی روشنایی دو فریم متوالی
    private const DUPLICATE_T_EPS_MS = 2;        // هم‌ارزی دلتای زمانی دو جفت متوالی

    // 🛡️ FIX-F21-01-R2 (تصمیم D1 مالک): آستانه‌های تطبیق نمونهٔ تصادفی (spot).
    // تصویر آپلودی فقط «بررسی» می‌شود — هرگز ذخیره نمی‌شود (بدون دیسک، بدون DB)؛
    // فقط آمار عددی آن (server_lum/server_std) برای ممیزی ثبت می‌گردد.
    public const SPOT_DOWNSCALE_W   = 32;     // پهنای تحلیل داخلی — کافی برای آمار
    public const SPOT_MIN_DIM       = 16;     // تصویر خردتر از این = نامعتبر
    public const SPOT_MAX_DIM       = 2048;   // سقف منطقی ابعاد ورودی
    public const SPOT_LUM_TOLERANCE = 16.0;   // حداکثر اختلاف روشنایی میانگین (0..255)
    public const SPOT_STD_MIN_RATIO = 0.2;    // کف std سرور نسبت به std ادعایی (کوچک‌شدن با downscale)
    public const SPOT_STD_MAX_RATIO = 2.0;    // سقف std سرور نسبت به std ادعایی
    public const SPOT_STD_ABS_SLACK = 8.0;    // تلورانس مطلق برای صحنه‌های تخت (std≈0)

    /**
     * @param array<int, mixed> $frames
     * @return array<string, mixed>
     */
    public function analyze(array $frames): array
    {
        // ─── اعتبارسنجی ساختاری — نقض آن خطای payload است نه حکم منفی ───
        $validation = $this->validateStructure($frames);
        if (!$validation['ok']) {
            return [
                'score'     => 0,
                'verdict'   => 'fail',
                'findings'  => $validation['errors'],
                'features'  => ['frame_count' => count($frames)],
                'error_code' => 'malformed_frames',
            ];
        }

        $clean = $validation['frames'];
        $findings = [];
        $score = 0;
        $count = count($clean);
        $receivedCount = $validation['received_count']; // پیش از برش — برای audit trail

        $times = array_column($clean, 't');
        $lums  = array_map(static fn (array $f): float => $f['lum'], $clean);
        $stds  = array_values(array_filter(
            array_map(static fn (array $f): ?float => $f['std'] ?? null, $clean),
            static fn ($s) => $s !== null
        ));

        $spread   = max($lums) - min($lums);
        $meanLum  = array_sum($lums) / $count;
        $meanStd  = $stds === [] ? null : array_sum($stds) / count($stds);
        $windowMs = (int) ($times[$count - 1] - $times[0]);

        // ─── ۱) شمارش فریم ───
        if ($count < self::MIN_FRAMES) {
            return [
                'score'      => 0,
                'verdict'    => 'fail',
                'findings'   => ['too_few_frames'],
                'features'   => $this->features($count, $windowMs, $spread, $meanStd),
                'error_code' => 'too_few_frames',
            ];
        }
        if ($count <= self::MAX_FRAMES) { // FIX-PSTAN: شاخهٔ too_few_frames بالاتر $count>=MIN_FRAMES را تضمین کرده
            $score += 30;
            $findings[] = 'frame_count_ok';
        }
        if ($receivedCount > self::MAX_FRAMES) {
            // بیش از سقف: فقط MAX_FRAMES اول تحلیل می‌شود (سربار) — سرریز
            // در findings ثبت و به‌عنوان الگوی مشکوک جریمه + سقفِ weak می‌گیرد
            // (نقش قرارداد جریان = هرگز pass پاک نمی‌گیرد).
            $findings[] = 'excess_frames_truncated';
            $score = max(0, $score - 10);
            $excess = true;
        } else {
            $excess = false;
        }

        // ─── ۲) زمان‌بندی: صعودی بودن + پنجرهٔ منطقی ───
        $strictlyIncreasing = true;
        for ($i = 1; $i < $count; $i++) {
            if ($times[$i] <= $times[$i - 1]) { $strictlyIncreasing = false; break; }
        }
        if (!$strictlyIncreasing) {
            return [
                'score'      => 0,
                'verdict'    => 'fail',
                'findings'   => ['timestamps_not_increasing'],
                'features'   => $this->features($count, $windowMs, $spread, $meanStd),
                'error_code' => 'timestamps_not_increasing',
            ];
        }
        if ($windowMs < self::MIN_WINDOW_MS || $windowMs > self::MAX_WINDOW_MS) {
            return [
                'score'      => 0,
                'verdict'    => 'fail',
                'findings'   => ['capture_window_implausible'],
                'features'   => $this->features($count, $windowMs, $spread, $meanStd),
                'error_code' => 'capture_window_implausible',
            ];
        }
        $score += 10;

        // ─── ۳) طبیعی بودن فواصل نمونه‌برداری (CV بازه‌های متوالی) ───
        $intervals = [];
        for ($i = 1; $i < $count; $i++) {
            $intervals[] = (float) ($times[$i] - $times[$i - 1]);
        }
        $cv = $this->coefficientOfVariation($intervals);
        if ($cv !== null && $cv >= self::TIMING_NATURAL_CV) {
            $score += 15;
            $findings[] = 'timing_natural';
        } elseif ($cv !== null && $cv < self::TIMING_ROBOTIC_CV && count($intervals) >= 3) {
            // جریمهٔ سنگین: فواصل دقیقاً مساوی = حلقهٔ setInterval اسکریپتی؛
            // حتی با تنوع صحنه/نویز، pass پاک نمی‌گیرد (سقفِ عملاً weak).
            $score = max(0, $score - 20);
            $findings[] = 'interval_uniform_suspicious';
        }

        // ─── ۴) تنوع صحنه (حرکت/تغییر نور واقعی) ───
        if ($spread >= 3.0) {
            $score += 15;
            $findings[] = 'frame_variation_detected';
        } elseif ($spread < self::SCENE_FLAT_SPREAD) {
            $score = max(0, $score - 15);
            $findings[] = 'scene_flat';
        }

        // ─── ۵) نویز سنسور (نمونهٔ تصویر ثابت نویز ندارد) ───
        if ($meanStd !== null) {
            if ($meanStd >= self::SENSOR_NOISE_PRESENT) {
                $score += 15;
                $findings[] = 'sensor_noise_present';
            } elseif ($meanStd < self::SENSOR_NOISE_ABSENT) {
                $score = max(0, $score - 10);
                $findings[] = 'no_sensor_noise';
            }
        }

        // ─── ۶) طول پنجرهٔ ضبط ───
        if ($windowMs >= 1000) {
            $score += 10;
        }

        // ─── ۷) احکام سختِ fail (مستقل از امتیاز) ───
        $hardFail = [];

        if ($meanLum < self::LENS_COVERED_MEAN_LUM) {
            $hardFail[] = 'lens_covered_or_black';
        }

        // حلقهٔ تکراری: «همهٔ» جفت‌های متوالی هم دلتای زمانی و هم دلتای
        // روشنایی یکسان داشته باشند → عملاً یک تصویر تکرار شده است.
        if ($count >= 4) {
            $allDuplicates = true;
            for ($i = 2; $i < $count; $i++) {
                $dtPrev = (float) ($times[$i - 1] - $times[$i - 2]);
                $dtCur  = (float) ($times[$i] - $times[$i - 1]);
                $dlPrev = abs($lums[$i - 1] - $lums[$i - 2]);
                $dlCur  = abs($lums[$i] - $lums[$i - 1]);
                if (abs($dtCur - $dtPrev) > self::DUPLICATE_T_EPS_MS
                    || $dlPrev > self::DUPLICATE_LUM_EPS || $dlCur > self::DUPLICATE_LUM_EPS) {
                    $allDuplicates = false;
                    break;
                }
            }
            if ($allDuplicates) {
                $hardFail[] = 'duplicate_frames_replay';
            }
        }

        // احکام سخت (لنز پوشانده/حلقهٔ تکراری) بدون نمرهٔ جزئی — capture مردود
        // هیچ اعتباری نگه نمی‌دارد؛ score و verdict همیشه هم‌خوان‌اند.
        $score = $hardFail !== [] ? 0 : max(0, min(100, $score));
        $verdict = $hardFail !== [] ? 'fail' : ($score >= 70 ? 'pass' : ($score >= 40 ? 'weak' : 'fail'));
        if ($excess && $verdict === 'pass') {
            $verdict = 'weak'; // نقش قرارداد جریان: سرریز فریم = بدون pass
        }

        $features = $this->features($count, $windowMs, $spread, $meanStd);
        $features['cv_intervals'] = $cv;
        $features['mean_lum'] = round($meanLum, 3);

        return [
            'score'      => $score,
            'verdict'    => $verdict,
            'findings'   => array_values(array_unique(array_merge($findings, $hardFail))),
            'features'   => $features,
            'error_code' => $verdict === 'fail' ? ($hardFail[0] ?? 'low_capture_score') : null,
        ];
    }

    /**
     * اعتبارسنجی ساختاری payload فریم‌ها.
     * قرارداد هر فریم: {"t": int(ms ≥0), "lum": 0..255, "std": ≥0 اختیاری, "w"/"h": int اختیاری}
     *
     * @param array<int, mixed> $frames
     * @return array{ok: bool, errors: list<string>, frames: list<array<string, float|int>>, received_count: int}
     */
    private function validateStructure(array $frames): array
    {
        $errors = [];
        $clean = [];
        $receivedCount = count($frames);
        if ($receivedCount > self::MAX_FRAMES * 3) {
            $errors[] = 'too_many_frames';
        }
        foreach (array_slice($frames, 0, self::MAX_FRAMES) as $i => $frame) {
            if (!is_array($frame)) {
                $errors[] = "frame_{$i}_not_object";
                continue;
            }
            $t = $frame['t'] ?? null;
            $lum = $frame['lum'] ?? null;
            if (!is_int($t) && !is_float($t) && !is_string($t)) { $errors[] = "frame_{$i}_t_missing"; continue; }
            if (!is_numeric($lum)) { $errors[] = "frame_{$i}_lum_missing"; continue; }
            $t = (int) round((float) $t);
            $lum = (float) $lum;
            if ($t < 0) { $errors[] = "frame_{$i}_t_negative"; continue; }
            if ($lum < 0 || $lum > 255) { $errors[] = "frame_{$i}_lum_out_of_range"; continue; }
            $row = ['t' => $t, 'lum' => $lum];
            if (isset($frame['std']) && is_numeric($frame['std'])) {
                $std = (float) $frame['std'];
                if ($std >= 0) { $row['std'] = min($std, 255.0); }
            }
            if (isset($frame['w']) && is_numeric($frame['w'])) { $row['w'] = (int) $frame['w']; }
            if (isset($frame['h']) && is_numeric($frame['h'])) { $row['h'] = (int) $frame['h']; }
            $clean[] = $row;
        }
        if ($clean === [] && $errors === []) {
            $errors[] = 'frames_empty';
        }
        return ['ok' => $errors === [] && $clean !== [], 'errors' => $errors, 'frames' => $clean, 'received_count' => $receivedCount];
    }

    /** @param list<float> $values */
    private function coefficientOfVariation(array $values): ?float
    {
        $n = count($values);
        if ($n < 2) {
            return null;
        }
        $mean = array_sum($values) / $n;
        if ($mean <= 0.0) {
            return null;
        }
        $variance = array_sum(array_map(
            static fn (float $v): float => ($v - $mean) ** 2,
            $values
        )) / $n;
        return sqrt($variance) / $mean;
    }

    /** @return array<string, float|int|null> */
    private function features(int $count, int $windowMs, float $spread, ?float $meanStd): array
    {
        return [
            'frame_count' => $count,
            'window_ms'   => $windowMs,
            'lum_spread'  => round($spread, 3),
            'mean_std'    => $meanStd === null ? null : round($meanStd, 3),
        ];
    }

    /**
     * 🛡️ FIX-F21-01-R2 (تصمیم D1 مالک): بررسی نمونهٔ تصادفی فریم (spot-check).
     *
     * تصویر JPEG کم‌حجم (حداکثر ~۳۲۰ پیکسل طبق قرارداد) که کلاینت برای
     * ایندکس درخواستی می‌فرستد، «فقط در حافظه» دیکد و با ویژگی‌های اعلامیِ
     * همان فریم (lum/std) تطبیق داده می‌شود — این حلقهٔ اتصال «ویژگی به
     * پیکسل واقعی» است و تولید اسکریپتی ویژگی‌ها (T5) را به‌شدت سخت می‌کند.
     *
     * تضمین‌های حریم خصوصی (قرارداد محصول، تصمیم D1):
     *  - هیچ‌گونه دیسک‌نویسی/DB-نویسی برای تصویر: ورودی و خروجی فقط در حافظه.
     *  - خروجی صرفاً آمار عددی (server_lum/server_std/ابعاد) + نتیجهٔ تطبیق.
     *  - فراخوان (CameraVerificationService) فقط این آرایهٔ عددی را در
     *    server_analysis ثبت می‌کند و بایت‌های تصویر را دور می‌ریزد.
     *
     * نتیجهٔ ممکن: match | mismatch | unreadable | unverifiable
     *  - match      → +۱۰ امتیاز سرور و حفظ مسیر pass
     *  - mismatch   → سقف weak (هیچ‌گاه fail سخت — کاربر صادقِ بدشانس به
     *                 بررسی دستی می‌رود، نه رد قطعی)
     *  - unreadable → سقف weak (بایت خراب/فرمت غیر JPEG یا ابعاد نامعقول)
     *  - unverifiable → فریم اعلامیِ همان ایندکس موجود نیست (بالا دسته‌بندی
     *                   «missing» می‌شود و سقف weak می‌گیرد)
     *
     * @param array<string, float|int>|null $claimedFrame فریم همان ایندکس از payload
     * @return array<string, float|int|string|null>
     */
    public function analyzeSpotImage(string $bin, ?array $claimedFrame): array
    {
        $out = [
            'result'      => 'unreadable',
            'server_lum'  => null,
            'server_std'  => null,
            'width'       => null,
            'height'      => null,
            'bytes'       => strlen($bin),
        ];

        if ($bin === '' || strlen($bin) < 64) {
            return $out;
        }

        // 🛡️ FIX-BOMB-PRECHECK (چرخهٔ اصلاحی 2026-10-28 — رفع یافتهٔ 17-RV):
        // پیش‌چک ابعاد «پیش از decode» — getimagesizefromstring فقط هدر JPEG
        // را می‌خواند (ارزان؛ هیچ پیکسلی دیکد نمی‌شود)؛ decode کاملِ GD
        // (imagecreatefromstring — تا ۴ مگاپیکسل حافظه برای 2048×2048) فقط
        // برای تصاویرِ در-bounds اجرا می‌شود. بمبِ فشرده‌سازیِ JPEG (فایلِ
        // کم‌بایت با ابعاد غول‌آسا) بدون باز شدن رد می‌شود — همان الگوی
        // UploadService::checkImageIterations (FIX-R36-W3) روی رشتهٔ باینری.
        if (!function_exists('getimagesizefromstring')) {
            $out['result'] = 'unverifiable'; // محیط بدون هدرخوان = قابل بررسی نیست، نه رد
            return $out;
        }
        $info = @getimagesizefromstring($bin);
        if ($info === false) {
            return $out; // هدر نامعتبر — بدون decode رد
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < 1 || $h < 1) {
            return $out; // ابعاد ناموجود — بدون decode رد (FIX-PSTAN: تفکیک گاردها؛ آفست‌های 0/1 روی خروجی getimagesize همیشه حاضرند)
        }
        $out['width'] = $w;
        $out['height'] = $h;
        if ($w < self::SPOT_MIN_DIM || $h < self::SPOT_MIN_DIM || $w > self::SPOT_MAX_DIM || $h > self::SPOT_MAX_DIM) {
            return $out; // خارج از bounds قرارداد — بدون decode رد (بمب/خُرد)
        }

        // GD فقط برای دیکد درون‌حافظه‌ای — هیچ مسیر ذخیره‌سازی وجود ندارد
        if (!function_exists('imagecreatefromstring')) {
            $out['result'] = 'unverifiable'; // محیط بدون GD = نمونه قابل بررسی نیست، نه رد
            return $out;
        }
        $img = @imagecreatefromstring($bin);
        if ($img === false) {
            return $out;
        }
        // ابعادِ هدر معیارِ قراردادند؛ این فقط پین سازگاری است (هدر سالم == دیکد).
        if (imagesx($img) !== $w || imagesy($img) !== $h) {
            imagedestroy($img);
            return $out;
        }

        // کوچک‌سازی برای تحلیل آماری (میانگین/پراکندگی روشنایی محفوظ می‌ماند)
        $targetW = self::SPOT_DOWNSCALE_W;
        $targetH = max(1, (int) round($targetW * $h / $w));
        $small = imagescale($img, $targetW, $targetH);
        imagedestroy($img);
        if ($small === false) {
            return $out;
        }

        $sw = imagesx($small);
        $sh = imagesy($small);
        $sum = 0;
        $sumSq = 0;
        $n = 0;
        for ($y = 0; $y < $sh; $y++) {
            for ($x = 0; $x < $sw; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $l = 0.299 * $r + 0.587 * $g + 0.114 * $b;
                $sum += $l;
                $sumSq += $l * $l;
                $n++;
            }
        }
        imagedestroy($small);
        // FIX-PSTAN: گارد n===0 مرده بود — targetW/targetH با max(1,…) ≥۱ پیکسل تضمین
        // می‌کنند و حلقه روی هر پیکسل n را افزایش می‌دهد.

        $mean = $sum / $n;
        $variance = max(0.0, $sumSq / $n - $mean * $mean);
        $std = sqrt($variance);
        $out['server_lum'] = round($mean, 2);
        $out['server_std'] = round($std, 2);

        if ($claimedFrame === null || !is_numeric($claimedFrame['lum'] ?? null)) {
            $out['result'] = 'unverifiable';
            return $out;
        }

        $claimedLum = (float) $claimedFrame['lum'];
        $claimedStd = is_numeric($claimedFrame['std'] ?? null) ? (float) $claimedFrame['std'] : null;

        $lumOk = abs($mean - $claimedLum) <= self::SPOT_LUM_TOLERANCE;
        if ($claimedStd === null) {
            $stdOk = true; // قرارداد std اختیاری است — فقط روشنایی مقایسه می‌شود
        } else {
            $lowBound = self::SPOT_STD_MIN_RATIO * $claimedStd - self::SPOT_STD_ABS_SLACK;
            $highBound = self::SPOT_STD_MAX_RATIO * $claimedStd + self::SPOT_STD_ABS_SLACK;
            $stdOk = ($std >= max(0.0, $lowBound)) && ($std <= $highBound);
        }

        $out['result'] = ($lumOk && $stdOk) ? 'match' : 'mismatch';
        return $out;
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ads;
use App\Models\SeoExecution;
use App\Models\SeoLandingProofTest;
use App\Contracts\LoggerInterface;

/**
 * 🛡️ FIX-SEO-23-01 (فاز ۲ — اثبات فرود سئو با توکن یک‌بارمصرف).
 *
 * فاز ۱ مسیر کلیک را اثبات کرد (مهر سرور در لحظهٔ ریدایرکت). فاز ۲ «رسیدن به
 * سایت هدف» را با کانال بازگشتیِ اختیاریِ هر آگهی اثبات می‌کند:
 *
 *   ① حالت سه‌گانه روی آگهی (ads.seo_landing_proof_mode):
 *      off      — بدون کانال فرود؛ همان اقتصاد فاز ۱ (مهر کلیک = پلهٔ بالا)
 *      pixel    — تصویر ردیاب روی صفحهٔ فرود تبلیغ‌دهنده (اثبات مرورگری)
 *      postback — فراخوانی سرور-به-سرور امضاشده (اثبات سروری، قوی‌تر)
 *   ② پلهٔ پاداش (مشخصهٔ مصوب): بدون‌اثبات ← کلیک‌اثبات‌شده ← فرود‌اثبات‌شده
 *      سقف‌ها از تنظیمات: seo_unverified / seo_click_proven /
 *      seo_landing_proven (پیش‌فرض ۶۰ / ۸۵ / ۱۰۰ درصدِ بازهٔ پاداش آگهی)
 *   ③ پست‌بک جایگزین پیکسل برای سایت‌هایی که تصویر ردیاب نمی‌توانند بگذارند
 *   ④ وعدهٔ صادقانه: تقلب را «گران» می‌کنیم نه «صفر» — هیچ رد سختی اضافه
 *      نمی‌شود؛ فقط پاداش پله‌ای + شواهد ممیزی. جعل پلهٔ فرود نیازمند
 *      بارگذاری واقعی صفحه یا دسترسی به راز سرور تبلیغ‌دهنده است.
 *
 * توکن فرود = همان nonce مسیر go (click_token) که در لحظهٔ ریدایرکت به آدرس
 * هدف به‌صورت پارامتر ckp الصاق می‌شود؛ یک‌بارمصرف است و پس از اولین تأیید
 * پاک می‌شود (مدل SeoExecution::verifyLandingProof).
 */
final class SeoLandingProofService
{
    /** نام پارامتر توکن فرود در آدرس هدف (کوتاه، URL-safe). */
    public const URL_PARAM = 'ckp';

    /** پنجرهٔ پذیرش timestamp پست‌بک (ثانیه، دو-طرفه) — ساعت سرورها دقیق نیست. */
    public const POSTBACK_TS_WINDOW_SECONDS = 900;

    /**
     * 🛡️ FIX-T23H-03 (بچ T23H): حداقل فاصلهٔ مجاز «مهر کلیک → رسیدن پیکسل»
     * (ثانیه). مسیر واقعی مرورگر = ریدایرکت + DNS/TLS به سایت تبلیغ‌دهنده +
     * دریافت/پارس HTML + درخواست تصویر از سرور ما؛ در عمل ≥ ۱ ثانیه زمان
     * می‌برد. بازپخش اسکریپتیِ فوریِ توکن (بدون بارگذاری صفحه) زیر این
     * پنجره می‌ماند و رد می‌شود؛ اسکریپتی که عمداً می‌خوابد، هزینهٔ تاخیر +
     * ردپای لاگ را می‌پذیرد (هدف: گران‌کردن تقلب، نه صفرکردنش — وعدهٔ ④).
     */
    public const PIXEL_MIN_INTERVAL_SECONDS = 1;

    /**
     * 🛡️ FIX-T23H-02: الگوی UA غیرمرورگری — کتابخانه‌های HTTP و ابزارهای
     * خودکار. مرورگرهای واقعی (شامل WebView های اندروید/iOS) هرگز این
     * توکن‌ها را نمی‌فرستند. مرزِ \b از خطای کاذب روی نام‌های درشت‌تر می‌گیرد.
     */
    private const NON_BROWSER_UA_PATTERN =
        '/\b(curl|wget|python|libwww|perl|java|okhttp|guzzle|httpclient|go-http|node-fetch|axios|scrapy|selenium|puppeteer|playwright|headlesschrome|phantomjs|bot|crawler|spider)\b/i';

    public function __construct(
        private readonly SeoExecution $executions,
        private readonly SeoLandingProofTest $tests,
        private readonly Ads $ads,
        private readonly \Core\Database $db,
        private readonly LoggerInterface $logger
    ) {
    }

    // ─────────────────────────────────────────────
    // حالت آگهی
    // ─────────────────────────────────────────────

    /** حالت اثبات فرودِ معتبرِ آگهی (نرمال‌شده؛ ناشناخته = off). */
    public static function normalizeMode(mixed $mode): string
    {
        $m = is_string($mode) ? strtolower(trim($mode)) : '';
        return in_array($m, ['off', 'pixel', 'postback'], true) ? $m : 'off';
    }

    /**
     * 🛡️ FIX-SEO3-03 (تصمیم ۳): نقشهٔ نشان سه‌حالتهٔ اثبات (cls/icon/text) —
     * منبع واحد برای رندر اولیهٔ ویوی execute، اندپوینت proof-status و هر
     * مصرف‌کنندهٔ آینده؛ قبلاً فقط داخل ویو به‌صورت inline بود و برای poll
     * باید در JS هم تکرار می‌شد (ریسک واگرایی متن نشان).
     *
     * @return array{cls: string, icon: string, text: string}
     */
    public static function badgeFor(string $state, string $mode): array
    {
        $map = [
            'none'    => ['cls' => 'st-danger',  'icon' => 'gpp_bad',   'text' => 'بدون اثبات — سقف پاداش ۶۰٪'],
            'click'   => ['cls' => 'st-warn',    'icon' => 'ads_click', 'text' => 'کلیک اثبات‌شده' . (self::normalizeMode($mode) === 'off' ? ' (نهایی)' : ' — سقف ۸۵٪')],
            'landing' => ['cls' => 'st-success', 'icon' => 'verified',  'text' => 'فرود اثبات‌شده — سقف کامل پاداش'],
        ];
        return $map[$state] ?? ['cls' => 'muted-sm', 'icon' => 'help', 'text' => ''];
    }

    /** @param \stdClass $ad ردیف آگهی (Ads::find) */
    public function modeForAd(\stdClass $ad): string
    {
        return self::normalizeMode($ad->seo_landing_proof_mode ?? null);
    }

    /** آیا این آگهی کانال فرود فعال دارد؟ @param \stdClass $ad ردیف آگهی */
    public function isEnabledForAd(\stdClass $ad): bool
    {
        return $this->modeForAd($ad) !== 'off';
    }

    // ─────────────────────────────────────────────
    // ① الصاق توکن فرود به آدرس هدف (مسیر go)
    // ─────────────────────────────────────────────

    /**
     * الصاق پارامتر ckp به آدرس هدف — فقط وقتی آگهی کانال فعال دارد.
     * پارامترهای موجود حفظ می‌شوند؛ مقدار قبلی ckp (نامحتمل) بازنویسی می‌شود.
     *
     * @param \stdClass $ad ردیف آگهی (Ads::find)
     */
    public function appendTokenToTargetUrl(string $targetUrl, \stdClass $ad, string $clickToken): string
    {
        if (!$this->isEnabledForAd($ad) || $clickToken === '' || $targetUrl === '') {
            return $targetUrl;
        }
        // strip مقدار قبلی همان پارامتر (اگر تبلیغ‌دهنده لینک قدیمی داده باشد)
        $targetUrl = (string)(preg_replace('/[?&]' . self::URL_PARAM . '=[^&]*/i', '', $targetUrl) ?? $targetUrl);
        $sep = str_contains($targetUrl, '?') ? '&' : '?';
        return $targetUrl . $sep . self::URL_PARAM . '=' . rawurlencode($clickToken);
    }

    // ─────────────────────────────────────────────
    // ② کانال پیکسل (عمومی، بدون لاگین — تصویر 1×1)
    // ─────────────────────────────────────────────

    /**
     * رسیدن پیکسل: ابتدا اجراهای واقعی (توکن فعال + کلیک مهرشده)، سپس
     * ردیف‌های تست تبلیغ‌دهنده. خروجی برای پاسخ 1×1 (هر خطا هم GIF می‌دهد —
     * پیکسل هرگز نباید خطای قابل‌مشاهده برای کاربر نهایی تبلیغ‌دهنده تولید کند).
     *
     * 🛡️ FIX-T23-02 (بخش ۲۳ — پیکسل فقط با گیت حالت + Referer هم‌مقصد):
     * توکن فرود (ckp) ذاتاً برای اجراکنندهٔ تسک قابل‌مشاهده است (در href مسیر
     * go و سپس در آدرس صفحهٔ فرود). پیش‌تر هر فراخوانی پیکسل با توکنِ معتبر
     * پذیرفته می‌شد — بدون توجه به حالت آگهی و بدون هیچ شاهدی که تصویر از
     * صفحهٔ فرود بارگذاری شده باشد؛ اجراکننده می‌توانست بدون باز کردن سایت
     * تبلیغ‌دهنده، پیکسل را مستقیم صدا بزند و به پلهٔ ۱۰۰٪ پاداش برسد (حتی
     * برای آگهی‌های off/postback).
     *
     * قرارداد جدید (قرینهٔ گیتِ حالت پست‌بک):
     *   ۱) حالت آگهی باید دقیقاً 'pixel' باشد (off/postback ⇒ not_enabled).
     *   ۲) Referer درخواست باید با هاست صفحهٔ فرودِ همان آگهی (site_url)
     *      هم‌مقصد باشد (نرمال‌شده با حذف www) — مرورگرها برای تصاویر
     *      بین‌سایتی دست‌کم origin می‌فرستند؛ curl بدون Referer رد می‌شود.
     *   ۳) ردیف تست تبلیغ‌دهنده: همان گیت حالت + صرفاً حضور Referer (میزبان
     *      هرچه باشد — تست از هر صفحه‌ای قابل انجام است).
     *
     * 🛡️ FIX-T23H (بچ T23H — گزینهٔ ۲ کارفرما؛ گران‌کردنِ آگاهانهٔ جعل):
     * جعل آگاهانهٔ Referer (هدرِ قابل‌جعل کلاینت) با سه گیت جدید بر اساسِ
     * شواهد «لحظهٔ کلیک» (ستون‌های click_ip/click_user_agent مهرشده در
     * consumeClickToken) گران‌تر شد — پیکسل معتبر حالا باید هر چهار شرط را
     * همزمان پاس کند:
     *   ۱) گیت مرورگری: UA خالی/غیرمرورگری (curl/اسکریپت) ⇒ non_browser_client
     *   ۲) گیت تطبیق کلاینت: UA پیکسل = UA لحظهٔ کلیک (نرمال‌شده؛ کلیکِ بدون
     *      UA ⇒ اثبات‌ناپذیر؛ ردیف legacy با UA ثبت‌نشده ⇒ fail-open + لاگ)
     *   ۳) گیت زمانی: فاصلهٔ مهر کلیک → پیکسل ≥ PIXEL_MIN_INTERVAL_SECONDS
     *      (بازپخش فوری اسکریپتی) ⇒ too_fast
     *   ۴) سیگنال ناهنجاری IP: click_ip ≠ IP پیکسل ⇒ فقط لاگ (موبایل/NAT واقعی
     *      IP عوض می‌کند — رد نمی‌کنیم؛ ردپای ممیزی می‌ماند)
     * متقلب حالا باید همزمان: Referer هم‌مقصد + UA یکسان با لحظهٔ کلیک + تاخیر
     * ≥ آستانه را جعل/تحمل کند و ردپایش در لاگ‌های pixel_* بماند — و همچنان
     * پست‌بک (HMAC) کانال رمزنگارانه قوی است.
     * هیچ رد سختی روی خودِ تسک اضافه نمی‌شود (وعدهٔ ④): ردِ پیکسل فقط یعنی
     * ماندن در پلهٔ کلیک (۸۵٪) — همان وضعیتی که بدون کانال فرود بود.
     *
     * @param string|null $referer هدر Referer خام درخواست (اختیاری — از کنترلر)
     * @param string|null $userAgent هدر User-Agent خام درخواست (اختیاری — از کنترلر؛ 🛡️ FIX-T23H)
     * @return array{status: string, execution_id: int|null, channel: string, detail: string|null}
     */
    public function handlePixel(string $token, string $ip, ?string $referer = null, ?string $userAgent = null): array
    {
        $execution = $this->executions->findByClickToken($token);

        if ($execution !== null) {
            $ad = $this->ads->find($execution['ad_id']);
            if ($ad === null || $this->modeForAd($ad) !== 'pixel') {
                $this->logger->warning('seo_landing_proof.pixel_mode_mismatch', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
                return ['status' => 'not_enabled', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'این آگهی پیکسل فعال ندارد'];
            }
            if (!$this->pixelRefererMatchesAd($ad, $referer)) {
                $this->logger->warning('seo_landing_proof.pixel_non_browser', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
                return ['status' => 'not_browser_request', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'پیکسل باید از صفحهٔ فرود همین آگهی بارگذاری شود'];
            }

            // 🛡️ FIX-T23H-02: گیت مرورگری — مرورگر واقعی همیشه UA می‌فرستد؛
            // کتابخانه‌های HTTP/ابزار خودکار (curl و هم‌خانواده) این‌جا بسته می‌شوند.
            if ($this->looksLikeNonBrowserClient($userAgent)) {
                $this->logger->warning('seo_landing_proof.pixel_non_browser_client', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
                return ['status' => 'non_browser_client', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'درخواست پیکسل باید از مرورگر واقعی باشد'];
            }

            // 🛡️ FIX-T23H-02: گیت تطبیق کلاینت — UA پیکسل باید (نرمال‌شده) همان
            // UA لحظهٔ مهر کلیک باشد. سه حالت ستون click_user_agent:
            //   رشتهٔ واقعی → مقایسه؛ ناهم‌خوان ⇒ client_mismatch (جعل/تعویض کلاینت)
            //   '' (کلیک بدون UA) → اثبات فرودِ پیکسل ممکن نیست (کلیک اسکریپتی)
            //   NULL (ردیف legacy قبل از T23H) → fail-open + لاگ ناهنجاری
            $storedUa = isset($execution['click_user_agent']) && is_string($execution['click_user_agent'])
                ? $execution['click_user_agent']
                : null;
            if ($storedUa === null) {
                $this->logger->warning('seo_landing_proof.pixel_client_unknown_legacy', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
            } elseif ($storedUa === '') {
                $this->logger->warning('seo_landing_proof.pixel_click_without_client', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
                return ['status' => 'client_mismatch', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'مرورگرِ لحظهٔ کلیک ثبت نشده — اثبات فرود ممکن نیست'];
            } elseif (!$this->userAgentMatches($storedUa, (string)$userAgent)) {
                $this->logger->warning('seo_landing_proof.pixel_client_mismatch', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'ip'           => $ip,
                ]);
                return ['status' => 'client_mismatch', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'مرورگر درخواست‌کنندهٔ پیکسل با مرورگرِ لحظهٔ کلیک نمی‌خواند'];
            }

            // 🛡️ FIX-T23H-03: گیت زمانی — فاصلهٔ مهر کلیک تا پیکسل.
            if (is_string($execution['click_counted_at'] ?? null) && $execution['click_counted_at'] !== null) {
                $elapsed = time() - (int)strtotime($execution['click_counted_at']);
                if ($elapsed >= 0 && $elapsed < self::PIXEL_MIN_INTERVAL_SECONDS) {
                    $this->logger->warning('seo_landing_proof.pixel_too_fast', [
                        'execution_id' => $execution['id'],
                        'ad_id'        => $execution['ad_id'],
                        'elapsed'      => $elapsed,
                        'ip'           => $ip,
                    ]);
                    return ['status' => 'too_fast', 'execution_id' => $execution['id'], 'channel' => 'pixel', 'detail' => 'فاصلهٔ کلیک تا فرود غیرمرورگری است'];
                }
            }

            // 🛡️ FIX-T23H-04: سیگنال ناهنجاری IP — فقط لاگ (موبایل/NAT واقعی
            // IP عوض می‌کند؛ ردِ صلب کاربران صادق را می‌شکند). ردپای ممیزی برای
            // الگوی مزرعه (توکن‌های متعدد از یک IP) باقی می‌ماند.
            $clickIp = isset($execution['click_ip']) && is_string($execution['click_ip']) ? $execution['click_ip'] : null;
            if ($clickIp !== null && $clickIp !== '' && $clickIp !== $ip) {
                $this->logger->warning('seo_landing_proof.pixel_ip_mismatch', [
                    'execution_id' => $execution['id'],
                    'ad_id'        => $execution['ad_id'],
                    'click_ip'     => $clickIp,
                    'pixel_ip'     => $ip,
                ]);
            }

            return $this->receiveProof('pixel', $token, $execution['id'], $execution, $ip);
        }

        // ردیف تست تبلیغ‌دهنده؟ همان گیت‌ها — حالت آگهی pixel + حضور Referer
        $testRow = $this->tests->findByToken($token);
        if ($testRow !== null) {
            $ad = $this->ads->find($testRow['ad_id']);
            if ($ad === null || $this->modeForAd($ad) !== 'pixel') {
                $this->logger->warning('seo_landing_proof.pixel_mode_mismatch', [
                    'ad_id' => $testRow['ad_id'],
                    'ip'    => $ip,
                    'test'  => true,
                ]);
                return ['status' => 'not_enabled', 'execution_id' => null, 'channel' => 'pixel', 'detail' => 'این آگهی پیکسل فعال ندارد'];
            }
            if (trim((string)$referer) === '') {
                $this->logger->warning('seo_landing_proof.pixel_non_browser', [
                    'ad_id' => $testRow['ad_id'],
                    'ip'    => $ip,
                    'test'  => true,
                ]);
                return ['status' => 'not_browser_request', 'execution_id' => null, 'channel' => 'pixel', 'detail' => 'پیکسل باید از داخل صفحهٔ شما بارگذاری شود'];
            }
            // 🛡️ FIX-T23H-02: گیت مرورگری برای تست هم — دکمهٔ تست در پنل
            // تبلیغ‌دهنده از مرورگر خودش اجرا می‌شود؛ curl/اسکریپت رد می‌شود.
            if ($this->looksLikeNonBrowserClient($userAgent)) {
                $this->logger->warning('seo_landing_proof.pixel_non_browser_client', [
                    'ad_id' => $testRow['ad_id'],
                    'ip'    => $ip,
                    'test'  => true,
                ]);
                return ['status' => 'non_browser_client', 'execution_id' => null, 'channel' => 'pixel', 'detail' => 'درخواست پیکسل باید از مرورگر واقعی باشد'];
            }
            $this->tests->markReceived($token, 'pixel', $ip);
            return ['status' => 'test_received', 'execution_id' => null, 'channel' => 'pixel', 'detail' => null];
        }

        return ['status' => 'unknown_token', 'execution_id' => null, 'channel' => 'pixel', 'detail' => null];
    }

    /**
     * 🛡️ FIX-T23-02: آیا Referer درخواستِ پیکسل با هاست صفحهٔ فرودِ همین آگهی
     * هم‌مقصد است؟ (نرمال‌سازی: lowercase + حذف www) — مرورگر با سیاست پیش‌فرض
     * (strict-origin-when-cross-origin) دست‌کم origin می‌فرستد؛ صفحه‌های با
     * سیاست no-referrer پیکسل را تأیید نمی‌کنند (fail-closed به پلهٔ کلیک —
     * چنین تبلیغ‌دهنده‌ای باید پست‌بک را انتخاب کند).
     */
    private function pixelRefererMatchesAd(\stdClass $ad, ?string $referer): bool
    {
        $landingHost = self::normalizeHost((string)($ad->site_url ?? $ad->target_url ?? $ad->link ?? ''));
        $refererHost = self::normalizeHost((string)($referer ?? ''));
        return $landingHost !== '' && $refererHost !== '' && $refererHost === $landingHost;
    }

    /**
     * 🛡️ FIX-T23H-02: آیا UA درخواست، غیرمرورگری است؟ (خالی/فاصله یا حاوی
     * توکن کتابخانهٔ HTTP/ابزار خودکار). مرورگرهای واقعی — حتی WebViewهای
     * اندروید/iOS — همیشه UA مرورگری می‌فرستند و هرگز این توکن‌ها را ندارند.
     */
    private function looksLikeNonBrowserClient(?string $userAgent): bool
    {
        $ua = trim((string)$userAgent);
        if ($ua === '') {
            return true;
        }
        return (bool)preg_match(self::NON_BROWSER_UA_PATTERN, $ua);
    }

    /**
     * 🛡️ FIX-T23H-02: تطبیق نرمال‌شدهٔ UA پیکسل با UA لحظهٔ کلیک —
     * lowercase + فشرده‌سازی فاصله‌ها (تفاوت‌های بی‌اهمیت ناشی از پروکسی/نسخه
     * نباید کاربر صادق را بپذارد). مقایسهٔ اکیداً برابری؛ نه contains
     * (contains = جعل آسان با UA کوتاه‌تر).
     */
    private function userAgentMatches(string $storedUa, string $incomingUa): bool
    {
        $normalize = static function (string $ua): string {
            return (string)preg_replace('/\s+/', ' ', strtolower(trim($ua)));
        };
        $stored = $normalize($storedUa);
        $incoming = $normalize($incomingUa);
        return $stored !== '' && $stored === $incoming;
    }

    /** هاست نرمال‌شدهٔ یک URL (lowercase + بدون www) — رشتهٔ خالی = بی‌هاست/نامعتبر */
    private static function normalizeHost(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return '';
        }
        $stripped = preg_replace('/^www\./', '', $host);
        return is_string($stripped) ? $stripped : $host;
    }

    // ─────────────────────────────────────────────
    // ③ کانال پست‌بک (عمومی، امضاشده — جایگزین پیکسل)
    // ─────────────────────────────────────────────

    /**
     * رسیدن پست‌بک سرور تبلیغ‌دهنده:
     *   token + ts + sig  با  sig = HMAC-SHA256(secret, "{token}|{ts}")
     * راز (ads.seo_postback_secret) هرگز از سرور تبلیغ‌دهنده خارج نمی‌شود —
     * کاربرِ اجراکننده حتی با دیدن توکن در آدرس، نمی‌تواند پست‌بک معتبر بسازد.
     *
     * @return array{status: string, execution_id: int|null, channel: string, detail: string|null}
     */
    public function handlePostback(string $token, string $ts, string $sig, string $ip): array
    {
        if ($token === '' || $ts === '' || $sig === '') {
            return ['status' => 'invalid_params', 'execution_id' => null, 'channel' => 'postback', 'detail' => 'token/ts/sig الزامی است'];
        }
        // پنجرهٔ زمانی — ضد replay پیام‌های قدیمی
        $tsVal = is_numeric($ts) ? (int)$ts : 0;
        if ($tsVal <= 0 || abs(time() - $tsVal) > self::POSTBACK_TS_WINDOW_SECONDS) {
            $this->logger->warning('seo_landing_proof.postback_stale_ts', ['ip' => $ip]);
            return ['status' => 'stale_timestamp', 'execution_id' => null, 'channel' => 'postback', 'detail' => 'timestamp خارج از پنجرهٔ پذیرش'];
        }

        // اجرای واقعی؟ راز از آگهیِ همان اجرا خوانده می‌شود
        $execution = $this->executions->findByClickToken($token);
        if ($execution !== null) {
            $ad = $this->ads->find($execution['ad_id']);
            if ($ad === null || $this->modeForAd($ad) !== 'postback' || empty($ad->seo_postback_secret)) {
                return ['status' => 'not_enabled', 'execution_id' => $execution['id'], 'channel' => 'postback', 'detail' => 'این آگهی پست‌بک فعال ندارد'];
            }
            if (!hash_equals($this->computePostbackSignature(str_value($ad->seo_postback_secret), $token, $ts), strtolower($sig))) {
                $this->logger->warning('seo_landing_proof.postback_bad_signature', ['execution_id' => $execution['id'], 'ip' => $ip]);
                return ['status' => 'bad_signature', 'execution_id' => $execution['id'], 'channel' => 'postback', 'detail' => 'امضا معتبر نیست'];
            }
            return $this->receiveProof('postback', $token, $execution['id'], $execution, $ip);
        }

        // ردیف تست تبلیغ‌دهنده؟
        $testRow = $this->tests->findByToken($token);
        if ($testRow !== null) {
            $ad = $this->ads->find($testRow['ad_id']);
            if ($ad === null || $this->modeForAd($ad) !== 'postback' || empty($ad->seo_postback_secret)) {
                return ['status' => 'not_enabled', 'execution_id' => null, 'channel' => 'postback', 'detail' => 'این آگهی پست‌بک فعال ندارد'];
            }
            if (!hash_equals($this->computePostbackSignature(str_value($ad->seo_postback_secret), $token, $ts), strtolower($sig))) {
                return ['status' => 'bad_signature', 'execution_id' => null, 'channel' => 'postback', 'detail' => 'امضا معتبر نیست'];
            }
            $this->tests->markReceived($token, 'postback', $ip);
            return ['status' => 'test_received', 'execution_id' => null, 'channel' => 'postback', 'detail' => null];
        }

        return ['status' => 'unknown_token', 'execution_id' => null, 'channel' => 'postback', 'detail' => 'توکن شناخته نشد'];
    }

    /** امضای مشترک پست‌بک — مستندِ تبلیغ‌دهنده و تست‌ها از همین استفاده می‌کنند. */
    public static function computePostbackSignature(string $secret, string $token, string $ts): string
    {
        return hash_hmac('sha256', $token . '|' . $ts, $secret);
    }

    // ─────────────────────────────────────────────
    // هستهٔ دریافت (مشترک پیکسل/پست‌بک)
    // ─────────────────────────────────────────────

    /**
     * @param array{id: int, ad_id: int, user_id: int, status: string, click_counted_at: ?string, click_token_expires_at: ?string, landing_verified_at: ?string} $execution
     * @return array{status: string, execution_id: int|null, channel: string, detail: string|null}
     */
    private function receiveProof(string $channel, string $token, int $executionId, array $execution, string $ip): array
    {
        // 🛡️ FIX-T23-02: شاخهٔ تست/توکن‌ناشناخته به handlePixel منتقل شد (هر دو
        // کانال حالا ردیف تست را خودشان و با گیت حالت آگهی مدیریت می‌کنند) —
        // این متد فقط اجرای واقعیِ موجود را پردازش می‌کند.

        // گاردهای وضعیت — پاسخ‌های صادقانه برای هر حالت (idempotent برای تکرارها)
        if ($execution['click_counted_at'] === null) {
            return ['status' => 'click_not_stamped', 'execution_id' => $executionId, 'channel' => $channel, 'detail' => null];
        }
        if ($execution['landing_verified_at'] !== null) {
            return ['status' => 'already_verified', 'execution_id' => $executionId, 'channel' => $channel, 'detail' => null];
        }
        if ($execution['click_token_expires_at'] !== null && strtotime($execution['click_token_expires_at']) <= time()) {
            return ['status' => 'token_expired', 'execution_id' => $executionId, 'channel' => $channel, 'detail' => null];
        }

        $ok = $executionId !== null && $this->executions->verifyLandingProof($executionId, $token, $channel);
        if (!$ok) {
            // رقابت/تکرار هم‌زمان — دوباره بخوان
            $fresh = $this->executions->findByClickToken($token);
            $already = $fresh === null || $fresh['landing_verified_at'] !== null;
            return ['status' => $already ? 'already_verified' : 'rejected', 'execution_id' => $executionId, 'channel' => $channel, 'detail' => null];
        }
        $this->logger->info('seo_landing_proof.verified', [
            'execution_id' => $executionId,
            'channel'      => $channel,
            'ip'           => $ip,
        ]);
        return ['status' => 'verified', 'execution_id' => $executionId, 'channel' => $channel, 'detail' => null];
    }

    // ─────────────────────────────────────────────
    // دکمهٔ تست یکپارچگی (تبلیغ‌دهنده — مالکیت‌دار)
    // ─────────────────────────────────────────────

    /**
     * شروع تست: توکن موقت برای آگهیِ مالک + مستندات کد آماده.
     *
     * @return array{ok: bool, error?: string, token?: string, pixel_url?: string, postback_url?: string, expires_at?: string}
     */
    public function startIntegrationTest(int $adId, int $userId): array
    {
        $ad = $this->ads->find($adId);
        if ($ad === null || (int)$ad->user_id !== $userId) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد'];
        }
        if ($ad->type !== 'seo') {
            return ['ok' => false, 'error' => 'اثبات فرود فقط برای آگهی‌های سئو فعال است'];
        }
        $mode = $this->modeForAd($ad);
        if ($mode === 'off') {
            return ['ok' => false, 'error' => 'ابتدا حالت اثبات فرود (پیکسل یا پست‌بک) را برای این آگهی فعال کنید'];
        }
        $this->tests->purgeExpired();
        $issued = $this->tests->issue($adId);
        return [
            'ok'           => true,
            'token'        => $issued['token'],
            'pixel_url'    => url('/seo/px/' . $issued['token']),
            'postback_url' => url('/api/v1/seo/postback'),
            'expires_at'   => $issued['expires_at'],
        ];
    }

    /**
     * وضعیت تست (poll پنل تبلیغ‌دهنده).
     *
     * @return array{ok: bool, error?: string, status?: string, channel?: string|null, received_at?: string|null}
     */
    public function integrationTestStatus(int $adId, int $userId, string $token): array
    {
        $ad = $this->ads->find($adId);
        if ($ad === null || (int)$ad->user_id !== $userId) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد'];
        }
        $row = $this->tests->findByToken($token);
        if ($row === null || $row['ad_id'] !== $adId) {
            return ['ok' => false, 'error' => 'تستی با این کد یافت نشد'];
        }
        $status = $this->tests->statusFor($token);
        return [
            'ok'          => true,
            'status'      => $status['received'] ? 'received' : ($status['expired'] ? 'expired' : 'pending'),
            'channel'     => $status['channel'],
            'received_at' => $status['received_at'],
        ];
    }

    /**
     * چرخش راز پست‌بک (اگر لو رفته یا برای احتیاط). فقط مالک آگهی.
     *
     * @return array{ok: bool, error?: string, secret?: string}
     */
    public function regeneratePostbackSecret(int $adId, int $userId): array
    {
        $ad = $this->ads->find($adId);
        if ($ad === null || (int)$ad->user_id !== $userId) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد'];
        }
        if ($ad->type !== 'seo') {
            return ['ok' => false, 'error' => 'راز پست‌بک فقط برای آگهی‌های سئو معنا دارد'];
        }
        $secret = bin2hex(random_bytes(32));
        $stmt = $this->db->prepare("UPDATE ads SET seo_postback_secret = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$secret, $adId]);
        $this->logger->info('seo_landing_proof.postback_secret_regenerated', ['ad_id' => $adId, 'user_id' => $userId]);
        return ['ok' => true, 'secret' => $secret];
    }

    /** راز پست‌بک برای نمایش به مالک (فقط خودش می‌بیند). */
    public function postbackSecretFor(int $adId, int $userId): ?string
    {
        $ad = $this->ads->find($adId);
        if ($ad === null || (int)$ad->user_id !== $userId || empty($ad->seo_postback_secret)) {
            return null;
        }
        return str_value($ad->seo_postback_secret);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Settings;

use Core\Exceptions\ApplicationException;

/**
 * SecretBox — پاکت رمزنگاریِ مقادیر secret در system_settings [X371 — راند ۹۳]
 * ─────────────────────────────────────────────────────────────────────────────
 * تا راند ۹۲ کلیدهای نوع secret (offsite_s3_secret_key، offsite_ftp_pass،
 * toncenter_api_key و …) plaintext در DB می‌ماندند و فقط در UI ماسک می‌شدند —
 * یعنی هر خوانندهٔ DB/backup/audit-log ارزش واقعی را داشت. این کلاس «مُهر
 * و موم» ارزش‌ها را به‌عنوان پاکت خود-توصیف بر عهده می‌گیرد:
 *
 *   CHBSEC2|keyv=<int>|ts=<ISO8601-UTC>|<base64( salt[16] + iv[16] + ciphertext + hmac[32] )>
 *
 * پاکت جاری CHBSEC2 است (🛡️ S27C-F12): ساختار encrypt-then-MAC — پاکت CBC
 * بدون MAC (CHBSEC1) در برابر دستکاریِ ciphertext انعطاف‌پذیر (malleable) بود؛
 * CHBSEC2 کل هدر (keyv/ts) + ciphertext را با HMAC-SHA256 می‌پوشاند و هر
 * دستکاری با mac_mismatch fail-closed می‌شود. بدنهٔ ciphertext عیناً
 * aes-256-cbc با مشتق PBKDF2-HMAC-SHA256 (-iter 10000) است.
 * passphrase = bin2hex(hash('sha256', APP_KEY, true)) — همان خانوادهٔ مشتق
 * پاکت بکاپ (CHBKEAP1 در BackupService) تا مدل چرخش کلید یکسان بماند.
 *
 * پاکت‌های CHBSEC1 موجود (بدون MAC، فرمت Salted__ اُپن‌اس‌اس‌ال) در مسیرِ
 * خواندن تا بازنویسی بعدی‌شان خوانا می‌مانند (مهاجرت نرم — S27C-F12).
 *
 * تصمیم‌های مستند:
 *  - رمزنگاری (write) fail-closed است: APP_KEY خالی/openssl ناموفق → ApplicationException
 *    (هرگز plaintext در DB نمی‌ماند).
 *  - بازگشایی (read) هرگز throw نمی‌کند: پاکت خراب/کلید ناسازگار/MAC نامطابق → لاگ critical
 *    + null. چرا null (نه استثنا)؟ مسیر خواندنِ تنظیمات در «هر» رندر صفحه و هر
 *    کرون اجرا می‌شود؛ پاکت شکسته نباید کل پلتفرم را پایین بکشد — null یعنی
 *    «قابلیتِ وابسته به این secret خاموش است» و لاگ critical عملیات را برای
 *    اپراتور آشکار می‌کند. برگرداندن خودِ پاکت به‌جای null عمداً ممنوع است
 *    (مصرف‌کننده ممکن است آن را به‌عنوان مقدار استفاده کند — همان باگ افشای
 *    ciphertext است).
 *  - ارزشِ فاقد پیشوند پاکت → plaintext میراثی؛ بدون تغییر پاس می‌شود
 *    (مهاجرت نرم: با نخستین بازنویسی از مسیر SettingsManager پاکت می‌شود).
 */
final class SecretBox
{
    /** پیشوند پاکت جاری (encrypt-then-MAC) — تشخیص self-describing */
    public const PREFIX = 'CHBSEC2';

    /** پیشوند پاکت میراثی (CBC بدون MAC) — فقط خواندنی [S27C-F12] */
    public const LEGACY_PREFIX = 'CHBSEC1';

    private const CIPHER   = 'aes-256-cbc';
    private const KDF_ITER = 10000;
    private const SALT_LEN = 16;  // پاکت CHBSEC2 — فرمت Salted__ اُپن‌اس‌اس‌ال نبودِ MAC را جبران می‌کند
    private const IV_LEN   = 16;  // CBC
    private const KEY_LEN  = 32;  // aes-256
    private const MAC_LEN  = 32;  // HMAC-SHA256
    /** حداقل بدنهٔ CHBSEC2: salt + iv + یک بلاک CBC + mac */
    private const BODY_MIN  = 16 + 16 + 16 + 32;
    /** حداقل بدنهٔ legacy CHBSEC1: «Salted__» (8) + salt (8) + یک بلاک CBC (16) */
    private const LEGACY_BODY_MIN = 8 + 8 + 16;

    /** کلاس فقط-ایستا؛ نمونه‌سازی معنا ندارد */
    private function __construct()
    {
    }

    /**
     * رمزنگاری مقدار plaintext به پاکت CHBSEC2 (encrypt-then-MAC؛ fail-closed).
     *
     * @throws ApplicationException وقتی APP_KEY خالی است یا openssl شکست خورد
     */
    public static function encrypt(string $plain): string
    {
        $passphrase = self::passphraseOrFail(); // fail-closed: APP_KEY خالی → استثنا
        $salt = random_bytes(self::SALT_LEN);
        // یک ران PBKDF2-HMAC-SHA256: encKey(32) || iv(16) || macKey(32)
        $derived = hash_pbkdf2('sha256', $passphrase, $salt, self::KDF_ITER, self::KEY_LEN + self::IV_LEN + self::MAC_LEN, true);
        $encKey  = substr($derived, 0, self::KEY_LEN);
        $iv      = substr($derived, self::KEY_LEN, self::IV_LEN);
        $macKey  = substr($derived, self::KEY_LEN + self::IV_LEN, self::MAC_LEN);
        $cipher = openssl_encrypt($plain, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            self::logCritical('encrypt_failed', []);
            throw new ApplicationException('رمزنگاری مقدار secret ناموفق بود (openssl).', 500);
        }
        $header = self::PREFIX
            . '|keyv=' . self::currentKeyVersion()
            . '|ts=' . gmdate('Y-m-d\TH:i:s\Z')
            . '|';
        // 🛡️ S27C-F12: encrypt-then-MAC — HMAC هدر (keyv/ts) + ciphertext را می‌پوشاند
        $mac = hash_hmac('sha256', $header . $cipher, $macKey, true);
        return $header . base64_encode($salt . $iv . $cipher . $mac);
    }

    /**
     * بازگشایی مقدار ذخیره‌شده (هرگز throw نمی‌کند — تصمیم مستند در PHPDoc کلاس).
     *
     *  - null / '' → همان برمی‌گردد (خالی یعنی «پاک‌شده»، نه خراب)
     *  - فاقد پیشوند پاکت → plaintext میراثی؛ پاس‌ترو (مهاجرت نرم)
     *  - هدر بدشکل / بدنهٔ خراب / MAC نامطابق / رمزگشایی ناموفق → لاگ critical + null
     *  - keyv ناشناخته (≠ نسخهٔ جاری؛ نقشهٔ legacy آینده مثل BACKUP_LEGACY_KEYS
     *    همین‌جا اضافه می‌شود) → لاگ critical + null — fail-closed: هرگز
     *    plaintext نادرست/ناخوانا به‌عنوان مقدار واقعی برگردانده نمی‌شود.
     */
    public static function decrypt(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return $stored;
        }
        if (!self::isEncrypted($stored)) {
            return $stored; // passthrough میراثی
        }
        return str_starts_with($stored, self::PREFIX . '|')
            ? self::decryptV2($stored)
            : self::decryptLegacyV1($stored);
    }

    /** آیا این مقدار پاکت SecretBox است؟ (CHBSEC2 جاری یا CHBSEC1 میراثی — self-describing) */
    public static function isEncrypted(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        return str_starts_with($value, self::PREFIX . '|')
            || str_starts_with($value, self::LEGACY_PREFIX . '|');
    }

    // ─────────────────────────────────────────────────────────────
    // پاکت جاری CHBSEC2 (encrypt-then-MAC) [S27C-F12]
    // ─────────────────────────────────────────────────────────────

    private static function decryptV2(string $stored): ?string
    {
        $parts = explode('|', $stored, 4);
        if (count($parts) !== 4) {
            self::logCritical('malformed_header', ['reason' => 'segment_count']);
            return null;
        }
        [$magic, $keyvField, $tsField, $body] = $parts;
        if (
            $magic !== self::PREFIX
            || preg_match('/^keyv=(\d+)$/', $keyvField) !== 1
            || preg_match('/^ts=\S+$/', $tsField) !== 1
        ) {
            self::logCritical('malformed_header', ['reason' => 'fields']);
            return null;
        }

        $keyVersion = (int)substr($keyvField, 5);
        if ($keyVersion !== self::currentKeyVersion()) {
            // fail-closed — نسخهٔ ناشناخته باید با اپراتور حل شود (لاگ critical)،
            // نه با حدسِ زدن کلید اشتباه (پیش از سنجش MAC تا گزارش درست بماند)
            self::logCritical('unknown_key_version', ['keyv' => $keyVersion]);
            return null;
        }

        $raw = base64_decode($body, true);
        if ($raw === false || strlen($raw) < self::BODY_MIN) {
            self::logCritical('malformed_body', ['keyv' => $keyVersion]);
            return null;
        }

        $salt   = substr($raw, 0, self::SALT_LEN);
        $iv     = substr($raw, self::SALT_LEN, self::IV_LEN);
        $mac    = substr($raw, -self::MAC_LEN);
        $cipher = substr($raw, self::SALT_LEN + self::IV_LEN, -self::MAC_LEN);

        // 🛡️ S27C-F12: پیش از هر رمزگشایی، MAC هدر+ciphertext سنجیده می‌شود —
        // دستکاری هر جزو پاکت (ts/ciphertext/mac) → mac_mismatch → null
        $header = $magic . '|' . $keyvField . '|' . $tsField . '|';
        try {
            [$encKey, , $macKey] = self::deriveKeyMaterial($salt);
        } catch (ApplicationException) {
            // قرارداد read-path: بازگشایی هرگز throw نمی‌کند — حتی وقتی APP_KEY غایب است
            return null;
        }
        if (!hash_equals($mac, hash_hmac('sha256', $header . $cipher, $macKey, true))) {
            self::logCritical('mac_mismatch', ['keyv' => $keyVersion]);
            return null;
        }

        $plain = openssl_decrypt($cipher, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            // کلید APP_KEY عوض شده / payload دست‌کاری‌شده → مقدار برای این نصب ناخواناست
            self::logCritical('decrypt_failed', ['keyv' => $keyVersion]);
            return null;
        }
        return $plain;
    }

    // ─────────────────────────────────────────────────────────────
    // پاکت میراثی CHBSEC1 (فرمت Salted__ اُپن‌اس‌اس‌ال، بدون MAC)
    // ─────────────────────────────────────────────────────────────

    private static function decryptLegacyV1(string $stored): ?string
    {
        $parts = explode('|', $stored, 4);
        if (count($parts) !== 4) {
            self::logCritical('malformed_header', ['reason' => 'segment_count']);
            return null;
        }
        [$magic, $keyvField, $tsField, $body] = $parts;
        if (
            $magic !== self::LEGACY_PREFIX
            || preg_match('/^keyv=(\d+)$/', $keyvField) !== 1
            || preg_match('/^ts=\S+$/', $tsField) !== 1
        ) {
            self::logCritical('malformed_header', ['reason' => 'fields']);
            return null;
        }

        $keyVersion = (int)substr($keyvField, 5);
        if ($keyVersion !== self::currentKeyVersion()) {
            self::logCritical('unknown_key_version', ['keyv' => $keyVersion]);
            return null;
        }

        $raw = base64_decode($body, true);
        if ($raw === false || strlen($raw) < self::LEGACY_BODY_MIN || !str_starts_with($raw, 'Salted__')) {
            self::logCritical('malformed_body', ['keyv' => $keyVersion]);
            return null;
        }

        $salt = substr($raw, 8, 8);
        $ciphertext = substr($raw, 8 + 8);
        try {
            [$encKey, $iv] = self::deriveKeyMaterial($salt, self::KEY_LEN + self::IV_LEN);
        } catch (ApplicationException) {
            // قرارداد read-path: بازگشایی هرگز throw نمی‌کند — حتی وقتی APP_KEY غایب است
            return null;
        }
        $plain = openssl_decrypt($ciphertext, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            self::logCritical('decrypt_failed', ['keyv' => $keyVersion]);
            return null;
        }
        return $plain;
    }

    // ─────────────────────────────────────────────────────────────
    // کمک‌کارهای خصوصی
    // ─────────────────────────────────────────────────────────────

    /**
     * مشتق کلید از passphrase + salt — یک ران PBKDF2-HMAC-SHA256.
     * طول خروجی: $len (پیش‌فرض encKey||iv||macKey پاکت CHBSEC2).
     *
     * @return array{0: string, 1: string, 2: string} [encKey, iv, macKey]
     * @throws ApplicationException وقتی APP_KEY خالی است (fail-closed در زمان نوشتن)
     */
    private static function deriveKeyMaterial(string $salt, int $len = self::KEY_LEN + self::IV_LEN + self::MAC_LEN): array
    {
        $derived = hash_pbkdf2('sha256', self::passphraseOrFail(), $salt, self::KDF_ITER, $len, true);
        return [
            substr($derived, 0, self::KEY_LEN),
            substr($derived, self::KEY_LEN, self::IV_LEN),
            substr($derived, self::KEY_LEN + self::IV_LEN),
        ];
    }

    /**
     * مشتق passphrase از APP_KEY — همان خانوادهٔ CHBKEAP1 (BackupService).
     * APP_KEY خالی → ApplicationException (fail-closed در زمان نوشتن).
     */
    private static function passphraseOrFail(): string
    {
        $appKey = trim(str_value(config('app.key', '')));
        if ($appKey === '') {
            self::logCritical('missing_app_key', []);
            throw new ApplicationException('APP_KEY خالی است — رمزنگاری مقادیر secret ممکن نیست (fail-closed).', 500);
        }
        return bin2hex(hash('sha256', $appKey, true));
    }

    /** نسخهٔ جاری کلید رمزنگاری (config app.encryption_key_version؛ گارد ≥1) */
    private static function currentKeyVersion(): int
    {
        $v = int_value(config('app.encryption_key_version', 1));
        return $v >= 1 ? $v : 1;
    }

    /** لاگ critical با لاگر خانه — بهترین‌تلاش؛ شکستِ لاگ هرگز مسیر اصلی را نمی‌شکند */
    /**
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, mixed> $context
     */
    private static function logCritical(string $reason, array $context): void
    {
        try {
            $logger = app(\App\Contracts\LoggerInterface::class);
            if ($logger !== null) {
                $logger->critical('settings.secret_box.' . $reason, $context);
            }
        } catch (\Throwable) {
            // logger در دسترس نیست — ساکت می‌گذریم (read-path نباید بشکند)
        }
    }
}

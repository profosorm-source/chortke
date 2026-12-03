<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database;
use Core\Model;

/**
 * UserVerification Model — encapsulates access to the `user_verifications`
 * table.
 */
class UserVerification extends Model
{
    protected static string $table = 'user_verifications';

    protected array $fillable = [
        'user_id', 'type', 'token', 'code',
        'expires_at', 'verified_at', 'created_at',
    ];

    protected bool $timestamps = false;

    /**
     * Find a non-expired verification row by its hashed token.
     */
    public function findByToken(string $hashedToken): ?\stdClass
    {
        $row = $this->db->fetch(
            "SELECT *
               FROM `" . static::$table . "`
              WHERE token = ?
                AND expires_at > NOW()
              LIMIT 1",
            [$hashedToken]
        );
        return $row ?: null;
    }

    /**
     * Find a non-expired OTP code.
     */
    public function findValidCode(int $userId, string $code, string $type = 'email'): ?\stdClass
    {
        $row = $this->db->fetch(
            "SELECT *
               FROM `" . static::$table . "`
              WHERE user_id    = ?
                AND type       = ?
                AND code       = ?
                AND expires_at > NOW()
              LIMIT 1",
            [$userId, $type, $code]
        );
        return $row ?: null;
    }

    /**
     * 🛡️ FIX-T29-21 (دور ۵ سند): کدِ فعالِ (منقضی‌نشده) آخرین ردیفِ همین
     * کاربر را برمی‌گرداند — منبع حقیقتِ «کدی که در ایمیل چاپ می‌شود».
     * ردیف‌های markVerified (code='') نادیده گرفته می‌شوند. خدمت‌دهندهٔ
     * sendVerificationEmail است؛ findValidCode (با code پارامتری) برای مسیرِ
     * «اعتبارسنجی ورودی کاربر» می‌ماند و تغییری نمی‌کند.
     */
    public function findActiveCode(int $userId, string $type = 'email'): ?string
    {
        $row = $this->db->fetch(
            "SELECT code
               FROM `" . static::$table . "`
              WHERE user_id    = ?
                AND type       = ?
                AND code      <> ''
                AND expires_at > NOW()
              ORDER BY id DESC
              LIMIT 1",
            [$userId, $type]
        );
        if ($row === null || !isset($row->code) || !is_scalar($row->code)) {
            return null;
        }
        $code = (string)$row->code;
        return $code !== '' ? $code : null;
    }

    /**
     * Insert or refresh a verification row.
     * SECURITY-FIX: Token is hashed before storage to match findByToken().
     */
    public function upsertOtp(
        int $userId,
        string $token,
        string $code,
        string $expiresAt,
        string $type = 'email'
    ): bool {
        $hashedToken = hash_hmac('sha256', $token, secure_key());

        // FIX-X58: سیاست «فقط یک کد فعال» — قبل از صدور کد جدید، همهٔ OTPهای
        // تأییدنشده و منقضی‌نشدهٔ قبلی همین کاربر بی‌اعتبار می‌شوند؛ در غیر این
        // صورت کد قدیمی (مثلاً لو رفته) پس از resend همچنان کاربر را تأیید می‌کرد.
        // ON DUPLICATE KEY در کوئری زیر در عمل هرگز فعال نمی‌شود چون جدول
        // کلید یکتای (user_id, type) ندارد — این کوئری صرفاً دفاع در برابر آینده است.
        $this->db->query(
            "UPDATE `" . static::$table . "`
                SET code        = '',
                    expires_at  = NOW()
              WHERE user_id = ?
                AND type    = ?
                AND verified_at IS NULL
                AND code <> ''",
            [$userId, $type]
        );

        $stmt = $this->db->query(
            "INSERT INTO `" . static::$table . "`
                 (user_id, type, token, code, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                 token      = VALUES(token),
                 code       = VALUES(code),
                 expires_at = VALUES(expires_at)",
            [$userId, $type, $hashedToken, $code, $expiresAt]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * FIX-X45: OTP/توکن پس از تأیید موفق تک‌مصرف می‌شود —
     * مهر verified_at + خالی‌کردن code + انقضای expires_at تا کد قابل استفادهٔ مجدد نباشد.
     */
    public function markVerified(int $id): bool
    {
        $stmt = $this->db->query(
            "UPDATE `" . static::$table . "`
                SET verified_at = NOW(),
                    code        = '',
                    expires_at  = NOW()
              WHERE id = ?
                AND verified_at IS NULL",
            [$id]
        );
        return $stmt->rowCount() > 0;
    }
}

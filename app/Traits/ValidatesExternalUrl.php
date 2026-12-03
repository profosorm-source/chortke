<?php

declare(strict_types=1);

namespace App\Traits;

/**
 * ValidatesExternalUrl — SSRF Mitigation Trait
 *
 * از این trait در هر Adapter یا Service که به URL خارجی HTTP call می‌کند
 * استفاده کنید تا از Server-Side Request Forgery (SSRF) جلوگیری شود.
 *
 * ── استفاده ──────────────────────────────────────────────────────────
 *   class MyAdapter {
 *       use ValidatesExternalUrl;
 *
 *       public function call(string $url): array {
 *           if (!$this->isExternalUrlSafe($url)) {
 *               throw new \RuntimeException('URL blocked: SSRF protection');
 *           }
 *           // ادامه HTTP call
 *       }
 *   }
 * ──────────────────────────────────────────────────────────────────────
 */
trait ValidatesExternalUrl
{
    /**
     * بررسی ایمن بودن URL برای HTTP call خارجی
     *
     * چه چیزهایی block می‌شوند:
     *   - localhost, 127.0.0.1, ::1, 0.0.0.0
     *   - IP های private (192.168.x.x, 10.x.x.x, 172.16-31.x.x)
     *   - IP های reserved و loopback
     *   - URL هایی که resolve نمی‌شوند
     *   - scheme های غیر http/https
     *   - اگر $allowedHosts غیرخالی باشد: دامنه‌ای که در allowlist نیست
     *
     * ترتیب الزامی است: اول SSRF (IP خصوصی/رزرو)، بعد allowlist.
     * allowlist خالی یعنی فقط کنترل SSRF (سازگاری عقب‌رو).
     *
     * @param list<string> $allowedHosts
     */
    protected function isExternalUrlSafe(string $url, array $allowedHosts = []): bool
    {
        if (empty($url)) {
            return false;
        }

        $parts = parse_url($url);

        // scheme باید http یا https باشد
        if (!$parts || !isset($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = $parts['host'];

        // Defensive check قبل از DNS resolution
        $forbiddenHosts = ['localhost', '127.0.0.1', '::1', '0.0.0.0', '[::]', '[::1]'];
        if (in_array(strtolower((string)$host), $forbiddenHosts, true)) {
            return false;
        }

        // حذف bracket های IPv6
        $cleanHost = trim($host, '[]');

        // بررسی مستقیم IPv4/IPv6 بدون نیاز به DNS
        if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            $isPublic = (bool) filter_var(
                $cleanHost,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            return $isPublic && $this->hostIsAllowed($host, $allowedHosts);
        }

        // 🛡️ DNS Rebinding & Multi-IP Resolution Protection (Issue #11 Fix):
        // Resolve ALL A and AAAA records for the host and reject if ANY IP is private/reserved
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($cleanHost, DNS_A + DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $r) {
                    if (!empty($r['ip'])) $ips[] = $r['ip'];
                    if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
                }
            }
        }

        // Fallback to gethostbynamel
        if (empty($ips)) {
            $hostIps = @gethostbynamel($cleanHost);
            if (is_array($hostIps)) {
                $ips = $hostIps;
            } else {
                $singleIp = gethostbyname($cleanHost);
                if ($singleIp && $singleIp !== $cleanHost) {
                    $ips[] = $singleIp;
                }
            }
        }

        if (empty($ips)) {
            return false;
        }

        foreach ($ips as $ip) {
            $cleanIp = trim((string)$ip, '[]');
            $isValidPublic = filter_var(
                $cleanIp,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if (!$isValidPublic) {
                return false; // Reject if ANY resolved IP is in private/reserved range (SSRF / DNS Rebinding)
            }
            // 🛡️ FIX-S10-15: بازه‌هایی که فیلترهای PHP نمی‌پوشانند — 6to4/NAT64
            // می‌توانند IP خصوصی را کپسوله کنند؛ site-local منسوخ ولی ممنوع.
            if (self::ipInBlockedTranslationRange($cleanIp)) {
                return false;
            }
        }

        return $this->hostIsAllowed($host, $allowedHosts);
    }

    /**
     * 🛡️ FIX-S10-15: بازه‌های ترجمه/جاافتادهٔ IPv6 که FILTER_FLAG_*_RANGE
     * نمی‌پوشاند (هم‌قرارداد با BLOCKED_IPV6_RANGES در VerificationService).
     */
    private static function ipInBlockedTranslationRange(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false || strlen($binary) !== 16) {
            return false; // IPv4 یا نامعتبر — مسیر دیگر
        }

        $checks = [
            ['2002::', 16],    // 6to4
            ['64:ff9b::', 96], // NAT64 well-known prefix
            ['fec0::', 10],    // site-local (deprecated)
        ];
        foreach ($checks as [$range, $bits]) {
            $rangeBinary = @inet_pton($range);
            if ($rangeBinary === false || strlen($rangeBinary) !== 16) {
                continue;
            }
            // مقایسهٔ بیت‌دقیق پیشوند (پشتیبانی از maskهای غیر مضربِ ۸ مثل /10)
            $fullBytes = intdiv($bits, 8);
            $remBits   = $bits % 8;
            if ($fullBytes > 0 && substr($binary, 0, $fullBytes) !== substr($rangeBinary, 0, $fullBytes)) {
                continue;
            }
            if ($remBits > 0) {
                $mask = (0xFF << (8 - $remBits)) & 0xFF;
                if ((ord($binary[$fullBytes]) & $mask) !== (ord($rangeBinary[$fullBytes]) & $mask)) {
                    continue;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Optional hostname allowlist applied AFTER SSRF checks.
     * Comparison is exact and case-insensitive (no wildcards).
     *
     * @param list<string> $allowedHosts
     */
    protected function hostIsAllowed(string $host, array $allowedHosts): bool
    {
        if ($allowedHosts === []) {
            return true;
        }

        $normalizedHost = strtolower(trim($host, '[]'));
        foreach ($allowedHosts as $allowed) {
            if (!is_string($allowed)) {
                continue;
            }
            $normalizedAllowed = strtolower(trim($allowed));
            if ($normalizedAllowed !== '' && $normalizedAllowed === $normalizedHost) {
                return true;
            }
        }

        return false;
    }

    /**
     * بررسی و throw در صورت unsafe بودن URL
     * برای استفاده در جایی که exception مناسب‌تر از bool است
     */
    protected function assertExternalUrlSafe(string $url, string $context = 'HTTP call'): void
    {
        if (!$this->isExternalUrlSafe($url)) {
            throw new \RuntimeException(
                "SSRF Protection: URL blocked for {$context}: " . parse_url($url, PHP_URL_HOST)
            );
        }
    }

    /**
     * FIX-M2M11 (گزارش ماژول ۲، M11): پین IPهای تأییدشده برای همان اتصال —
     * بین «اعتبارسنجی URL» و «اتصال cURL» فاصلهٔ زمانی DNS rebinding باقی بود
     * (cURL دوباره resolve می‌کرد). این helper خروجی CURLOPT_RESOLVE می‌سازد تا
     * cURL به IPهای عمومیِ همان لحظهٔ اعتبارسنجی قفل شود؛ Host/SNI اصلی حفظ
     * می‌شود (فقط resolution پین است، نه تغییر Host header).
     *
     * @return list<string> like ["host:port:ip", ...] — خالی یعنی پین ممکن نشد
     */
    protected function externalUrlResolveOption(string $url): array
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (!is_string($host) || $host === '') {
            return [];
        }
        $port = is_array($parts) ? ($parts['port'] ?? null) : null;
        $port = is_int($port) && $port > 0 ? $port : (strtolower((string)($parts['scheme'] ?? '')) === 'https' ? 443 : 80);
        $cleanHost = trim($host, '[]');

        // IP مستقیم — پین لازم نیست
        if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            return [];
        }

        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($cleanHost, DNS_A + DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $r) {
                    if (!empty($r['ip'])) $ips[] = $r['ip'];
                    if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
                }
            }
        }
        if (empty($ips)) {
            $hostIps = @gethostbynamel($cleanHost);
            if (is_array($hostIps)) {
                $ips = $hostIps;
            }
        }
        if (empty($ips)) {
            return [];
        }

        $resolve = [];
        foreach ($ips as $ip) {
            $ip = trim((string)$ip, '[]');
            $isPublic = (bool)filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if (!$isPublic) {
                return []; // هر IP غیرعمومی = بی‌اعتماد؛ بدون پین (فراخواننده باید قبلاً isExternalUrlSafe را بسته باشد)
            }
            $resolve[] = $cleanHost . ':' . $port . ':' . $ip;
        }
        return $resolve;
    }
}

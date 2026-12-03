<?php

namespace App\Utils\Sentry;

/**
 * 🎨 ContextEnricher - غنی‌سازی Context با اطلاعات محیطی
 * 
 * اطلاعات جمع‌آوری شده:
 * - Device (نوع دستگاه، مدل)
 * - Browser (نام، نسخه)
 * - OS (سیستم‌عامل، نسخه)
 * - Runtime (PHP version, extensions)
 * - App (memory, load)
 */
class ContextEnricher
{
    /**
     * 🎯 Enrich - غنی‌سازی کامل
     */
    /** @return array<string, mixed> */
    public function enrich(): array
    {
        return [
            'device' => $this->getDeviceContext(),
            'browser' => $this->getBrowserContext(),
            'os' => $this->getOSContext(),
            'runtime' => $this->getRuntimeContext(),
            'app' => $this->getAppContext(),
        ];
    }

    /**
     * 📱 Get Device Context
     */
    /** @return array<string, mixed> */
    private function getDeviceContext(): array
    {
        $userAgent = get_user_agent();

        // 🛡️ FIX-S31-45: نام کلید صادقانه شد — هدر sec-ch-viewport-width فقط «عرض
        // viewport» است نه رزولوشن صفحه (screen resolution واقعی با هدر client hint
        // دیگری می‌آید). کلید قدیمی screen_resolution برای سازگاری مصرف‌کننده‌های
        // فعلی حفظ شد و همان مقدار viewport را حمل می‌کند.
        $viewportWidth = app()->request->header('sec-ch-viewport-width');

        return [
            'name' => $this->detectDevice($userAgent),
            'family' => $this->detectDeviceFamily($userAgent),
            'model' => $this->detectDeviceModel($userAgent),
            'brand' => $this->detectBrand($userAgent),
            'viewport_width' => $viewportWidth,
            // کلید قدیمی (compat) — مقدار = عرض viewport، نه رزولوشن صفحه
            'screen_resolution' => $viewportWidth,
        ];
    }

    /**
     * 🌐 Get Browser Context
     */
    /** @return array<string, mixed> */
    private function getBrowserContext(): array
    {
        $userAgent = get_user_agent();
        
        return [
            'name' => $this->detectBrowser($userAgent),
            'version' => $this->detectBrowserVersion($userAgent),
        ];
    }

    /**
     * 💻 Get OS Context
     */
    /** @return array<string, mixed> */
    private function getOSContext(): array
    {
        $userAgent = get_user_agent();
        
        return [
            'name' => $this->detectOS($userAgent),
            'version' => $this->detectOSVersion($userAgent),
            'kernel_version' => php_uname('r'),
        ];
    }

    /**
     * ⚙️ Get Runtime Context
     */
    /** @return array<string, mixed> */
    private function getRuntimeContext(): array
    {
        return [
            'name' => 'php',
            'version' => PHP_VERSION,
            'sapi' => php_sapi_name(),
        ];
    }

    /**
     * 📦 Get App Context
     */
    /** @return array<string, mixed> */
    private function getAppContext(): array
    {
        return [
            'memory_usage' => memory_get_usage(true),
            'peak_memory' => memory_get_peak_usage(true),
            'memory_limit' => ini_get('memory_limit'),
            'execution_time' => microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)),
        ];
    }

    /**
     * 🔍 Detect Device
     */
    private function detectDevice(string $ua): string
    {
        // 🛡️ FIX-S31-45: شاخهٔ Tablet قبلاً غیرقابل‌دسترس بود — چون شاخهٔ Mobile
        // (الگوی iPad/Android را شامل می‌شد) زودتر چک می‌شد. اکنون tablet اول چک
        // می‌شود: iPad/Tablet صریح، یا Android بدون توکن Mobile (الگوی رایج تبلت‌های Android).
        if (preg_match('/iPad|Tablet/i', $ua)) {
            return 'Tablet';
        }
        if (preg_match('/Android/i', $ua) && !preg_match('/Mobile/i', $ua)) {
            return 'Tablet';
        }
        if (preg_match('/Mobile|Android|iPhone|iPod/i', $ua)) {
            return 'Mobile';
        }
        return 'Desktop';
    }

    /**
     * 📱 Detect Device Family
     */
    private function detectDeviceFamily(string $ua): ?string
    {
        if (preg_match('/iPhone/i', $ua)) return 'iPhone';
        if (preg_match('/iPad/i', $ua)) return 'iPad';
        if (preg_match('/Android/i', $ua)) return 'Android';
        if (preg_match('/Windows Phone/i', $ua)) return 'Windows Phone';
        
        return null;
    }

    /**
     * 🏷️ Detect Device Model
     */
    private function detectDeviceModel(string $ua): ?string
    {
        // iPhone
        if (preg_match('/iPhone OS (\d+_\d+)/', $ua, $matches)) {
            return 'iPhone (iOS ' . str_replace('_', '.', $matches[1]) . ')';
        }
        
        // Android
        if (preg_match('/Android.*?;\s*([^)]+)\s*\)/', $ua, $matches)) {
            return trim($matches[1]);
        }
        
        return null;
    }

    /**
     * 🏢 Detect Brand
     */
    private function detectBrand(string $ua): ?string
    {
        $brands = [
            '/Apple/i' => 'Apple',
            '/Samsung/i' => 'Samsung',
            '/Huawei/i' => 'Huawei',
            '/Xiaomi/i' => 'Xiaomi',
            '/Nokia/i' => 'Nokia',
            '/LG/i' => 'LG',
            '/Sony/i' => 'Sony',
        ];
        
        foreach ((array)$brands as $pattern => $brand) {
            if (preg_match($pattern, $ua)) {
                return $brand;
            }
        }
        
        return null;
    }

    /**
     * 🌐 Detect Browser
     */
    private function detectBrowser(string $ua): string
    {
        // 🛡️ FIX-S31-45: ترتیب بازشناسی اصلاح شد — UAهای Edge/Opera/Samsung همگی
        // شامل توکن «Chrome/» هستند؛ چک‌های قبلی (Chrome قبل از Opera) آن‌ها را
        // Chrome تشخیص می‌داد. همچنین Edge جدید توکن «Edg/» می‌فرستد (نه «Edge»)
        // و Edge iOS/Android به‌ترتیب «EdgiOS/» و «EdgA/» — همه پوشش داده شدند.
        // مرورگرهای متمایز همیشه قبل از Chrome/Safari چک می‌شوند.
        if (preg_match('/Edg(e|a|ios)?\//i', $ua)) return 'Edge';
        if (preg_match('/Opera|OPR\//i', $ua)) return 'Opera';
        if (preg_match('/SamsungBrowser\//i', $ua)) return 'Samsung Internet';
        if (preg_match('/Firefox/i', $ua)) return 'Firefox';
        if (preg_match('/Chrome|CriOS\//i', $ua)) return 'Chrome';
        if (preg_match('/Safari/i', $ua)) return 'Safari';
        if (preg_match('/MSIE|Trident/i', $ua)) return 'Internet Explorer';
        
        return 'Unknown';
    }

    /**
     * 🔢 Detect Browser Version
     */
    private function detectBrowserVersion(string $ua): ?string
    {
        // 🛡️ FIX-S31-45: هم‌تراز با detectBrowser — الگوهای Edg/OPR/SamsungBrowser/CriOS
        // اضافه و مرتب شدند (قبلاً نسخهٔ Edge جدید «Edg/» و Samsung تشخیص داده نمی‌شد و
        // UAهای Opera/Edge نسخهٔ Chrome شمرده می‌شد).
        $patterns = [
            '/Edg(?:e|a|ios)?\/(\d+\.\d+)/i' => 'Edge',
            '/OPR\/(\d+\.\d+)/' => 'Opera',
            '/SamsungBrowser\/(\d+\.\d+)/' => 'Samsung Internet',
            '/Firefox\/(\d+\.\d+)/' => 'Firefox',
            '/(?:Chrome|CriOS)\/(\d+\.\d+)/' => 'Chrome',
            '/Version\/(\d+\.\d+).*Safari/' => 'Safari',
        ];
        
        foreach ((array)$patterns as $pattern => $browser) {
            if (preg_match($pattern, $ua, $matches)) {
                return $matches[1];
            }
        }
        
        return null;
    }

    /**
     * 💻 Detect OS
     */
    private function detectOS(string $ua): string
    {
        // 🛡️ FIX-S31-45: ترتیب چک‌ها اصلاح شد — UAهای Android شامل «Linux» هستند و
        // UAهای iPad/iPhone شامل «Mac OS X»؛ چک قبلی آن‌ها را Linux/macOS
        // تشخیص می‌داد. اکنون Android و iOS (iPhone/iPad/iPod) قبل از Linux/macOS چک می‌شوند.
        if (preg_match('/Android/i', $ua)) return 'Android';
        if (preg_match('/iOS|iPhone|iPad|iPod/i', $ua)) return 'iOS';
        if (preg_match('/Windows/i', $ua)) return 'Windows';
        if (preg_match('/Mac OS X|MacOS/i', $ua)) return 'macOS';
        if (preg_match('/Linux/i', $ua)) return 'Linux';
        
        return 'Unknown';
    }

    /**
     * 🔢 Detect OS Version
     */
    private function detectOSVersion(string $ua): ?string
    {
        // Windows
        if (preg_match('/Windows NT (\d+\.\d+)/', $ua, $matches)) {
            $versions = [
                '10.0' => '10',
                '6.3' => '8.1',
                '6.2' => '8',
                '6.1' => '7',
            ];
            return $versions[$matches[1]] ?? $matches[1];
        }
        
        // macOS
        if (preg_match('/Mac OS X (\d+[._]\d+([._]\d+)?)/', $ua, $matches)) {
            return str_replace('_', '.', $matches[1]);
        }
        
        // iOS
        if (preg_match('/OS (\d+_\d+(_\d+)?)/', $ua, $matches)) {
            return str_replace('_', '.', $matches[1]);
        }
        
        // Android
        if (preg_match('/Android (\d+\.\d+)/', $ua, $matches)) {
            return $matches[1];
        }
        
        return null;
    }

    /**
     * 🌍 Get Geolocation (if available)
     */
    /** @return array<string, mixed>|null */
    public function getGeolocation(): ?array
    {
        // اگر CloudFlare یا load balancer داری
        $country = app()->request->header('cf-ipcountry');
        $city = app()->request->header('cf-ipcity');
        
        if ($country || $city) {
            return array_filter([
                'country' => $country,
                'city' => $city,
            ]);
        }
        
        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * AbstractSearchGateway — پایه‌ی مشترک تمام Gatewayهای جستجو روی جداول live.
 *
 * منطق تکراری که پیش از این در سه Gateway کپی شده بود را متمرکز می‌کند:
 *   - تشخیص و استفاده‌ی FULLTEXT با fallback به LIKE (مسیر امن)
 *   - introspection اسکیما از طریق SchemaInspector (با cache سراسری)
 *   - escape امن ورودی برای LIKE
 *   - مرتب‌سازی امن (whitelist ستون‌ها)
 *
 * این مسیر «live/fallback» است؛ مسیر اصلی و Scale‌پذیر، خواندن از
 * SearchProjectionRepository است. Gatewayها وقتی projection آماده نباشد یا
 * feature-flag خاموش باشد، از این مسیر استفاده می‌کنند (dual-read).
 */
abstract class AbstractSearchGateway
{
    protected Database $db;
    protected LoggerInterface $logger;
    protected SchemaInspector $schema;
    public function __construct(
        Database $db,
        LoggerInterface $logger,
        SchemaInspector $schema
    ) {        $this->db = $db;
        $this->logger = $logger;
        $this->schema = $schema;

    }

    /**
     * ساخت شرط WHERE جستجو: ترجیح FULLTEXT، در غیر این صورت LIKE امن.
     *
     * @param array<int,string> $columns ستون‌های قابل‌جستجو (بدون alias)
     * @param array<string,mixed> $params  (by-ref) پارامترهای bind
     * @return string بخش WHERE یا رشته‌ی خالی
     */
    protected function buildSearchWhere(string $table, string $alias, array $columns, string $q, array &$params): string
    {
        $q = trim($q);
        $columns = $this->schema->filterExistingColumns($table, $columns);
        if ($q === '' || empty($columns)) {
            return '';
        }

        // 🛡️ FIX-M10-M9: نرمال‌سازی ارقام فارسی/عربی در عبارتِ جستجو — کدهای
        // عددی (کد ملی و مشابه) با صفحه‌کلید فارسی هم پیدا می‌شوند.
        $q = \App\Support\NationalCode::normalizeDigits($q);

        // مسیر سریع: FULLTEXT BOOLEAN MODE (در صورت وجود ایندکس دقیق)
        if ($this->schema->hasFullTextIndex($table, $columns)) {
            $boolean = $this->toBooleanQuery($q);
            if ($boolean !== '') {
                $params['ft_term'] = $boolean;
                $qualified = implode(', ', array_map(
                    static fn(string $column): string => "{$alias}.{$column}",
                    $columns
                ));
                return "MATCH({$qualified}) AGAINST(:ft_term IN BOOLEAN MODE)";
            }
        }

        // مسیر fallback: LIKE امن (با ESCAPE)
        $conditions = [];
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 100));
        foreach ($columns as $index => $column) {
            $param = "q_{$index}";
            $conditions[] = "{$alias}.{$column} LIKE :{$param} ESCAPE '\\\\'";
            $params[$param] = '%' . $escaped . '%';
        }

        return '(' . implode(' OR ', $conditions) . ')';
    }

    /**
     * تبدیل عبارت کاربر به کوئری امن BOOLEAN MODE.
     *
     * 🛡️ H-01/L-01 (بخش ۳۲): واژه‌های کوتاه‌تر از innodb_ft_min_token_size (۳)
     * و stopwordهای پیش‌فرض InnoDB هرگز ایندکس نمی‌شوند — به‌عنوان واژهٔ الزامی
     * (+) نتیجهٔ همیشه-خالی می‌سازند و حذف می‌شوند. توکن شبیه ایمیل به‌صورت
     * عبارت نقل‌قولی می‌رود تا @ و نقطه حفظ شود و جستجوی ایمیل ممکن بماند.
     */
    protected function toBooleanQuery(string $q): string
    {
        $q = mb_substr($q, 0, 100);
        $words = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return '';
        }

        $parts = [];
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            // حذف کاراکترهای کنترلی BOOLEAN MODE برای جلوگیری از خطای syntax/سوءاستفاده
            // (این‌بار @ حذف نمی‌شود تا توکن ایمیل قابل تشخیص بماند)
            $clean = preg_replace('/[+\-><\(\)~*\"]+/u', '', $word);
            if (!is_string($clean) || $clean === '') {
                continue;
            }
            // L-01: توکن شبیه ایمیل → عبارت نقل‌قولی؛ @ و نقطه حفظ می‌شوند
            if (preg_match('/^[^\s@"]+@[^\s@"]+\.[^\s@"]+$/u', $clean) === 1) {
                $parts[] = '+"' . $clean . '"';
                continue;
            }
            // غیر-ایمیل: @ هم مثل قبل حذف می‌شود (کاراکتر عملگری BOOLEAN MODE)
            $clean = str_replace('@', '', $clean);
            if ($clean === '') {
                continue;
            }
            // H-01: واژهٔ کوتاه/stopword ایندکس نمی‌شود — با + الزامی نتیجه خالی می‌سازد
            if (mb_strlen($clean) < self::FT_MIN_TOKEN_SIZE) {
                continue;
            }
            if (in_array(mb_strtolower($clean, 'UTF-8'), self::INNODB_DEFAULT_STOPWORDS, true)) {
                continue;
            }
            $parts[] = '+' . $clean . '*';
        }

        return implode(' ', $parts);
    }

    /** 🛡️ H-01: حداقل طول توکن برای ایندکس شدن در InnoDB FULLTEXT (پیش‌فرض سرور: ۳). */
    protected const FT_MIN_TOKEN_SIZE = 3;

    /**
     * 🛡️ H-01: stopwordهای پیش‌فرض InnoDB (INNODB_FT_DEFAULT_STOPWORD — ۳۶ واژه)؛
     * سرور این پروژه فهرست سفارشی ندارد (innodb_ft_server_stopword_table = NULL).
     *
     * @var list<string>
     */
    protected const INNODB_DEFAULT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en',
        'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
        'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where',
        'who', 'will', 'with', 'www',
    ];

    /**
     * 🧹 Task 4-a-2 (dead-code): safeOrderBy() حذف شد — صفر فراخوان در app/ و
     * tests/ راستی‌آزمایی شد (AdminSearchGateway خودش کپی private دارد و به
     * این پایه extends نشده است؛ S24 pin هم روی فایل AdminSearchGateway است).
     */

    protected function tableExists(string $table): bool
    {
        return $this->schema->tableExists($table);
    }

    /**
     * @return list<string>
     */
    protected function getExistingColumns(string $table): array
    {
        return $this->schema->getColumns($table);
    }
}
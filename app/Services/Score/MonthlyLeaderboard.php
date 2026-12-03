<?php

declare(strict_types=1);

namespace App\Services\Score;

/**
 * MonthlyLeaderboard — جدول امتیاز ماهانهٔ کاربران از لجر score_events (X373، راند ۹۳)
 *
 * منبع حقیقت: لجر append-only «score_events» (راند ۹۱) — نه پروجکشن user_scores
 * و نه Redis. امتیاز ماهانهٔ هر کاربر = SUM(delta) برای دامنه‌های XP
 * (LIKE 'xp\_%' — پیشوند ScoreDomain::PREFIX_XP) در پنجرهٔ ماه.
 *
 * پنجرهٔ ماه بر اساس منطقهٔ زمانی اپ محاسبه می‌شود: bootstrap/app.php با
 * config('app.timezone') (پیش‌فرض Asia/Tehran) date_default_timezone_set می‌کند؛
 * بنابراین «اول ماه» یعنی اولِ ماهِ تقویمِ تهران، هم‌راستا با کرون‌های اپ
 * (الگوی X366 برای «صدرنشین ماه قبل» رفرال).
 *
 * طراحی static-callable: صفحهٔ /level (LevelController خارج از مالکیت این راند)
 * دادهٔ جدول را مستقیماً از ویو می‌خواند (الگوی مجاز خانه — views/layouts/user.php
 * از app(Service) در ویو استفاده می‌کند). هر متد پارامتر اختیاری Database دارد
 * تا تست‌ها بتوانند DB صریح تزریق کنند.
 */
final class MonthlyLeaderboard
{
    /** سقف امن برای جلوگیری از LIMIT های عجیب */
    private const MAX_LIMIT = 100;

    /**
     * صدرنشینان ماه (پیش‌فرض: ماه جاری).
     *
     * @param \DateTimeImmutable|null $month هر لحظهٔ دلخواهِ داخلِ ماه هدف (null = اکنون)
     * @param \Core\Database|null $db تزریق صریح برای تست‌ها
     * @return list<array{user_id: int, name: string, total: float, rank: int}>
     */
    public static function top(int $limit = 10, ?\DateTimeImmutable $month = null, ?\Core\Database $db = null): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        [$start, $end] = self::monthWindow($month);

        return self::topRows(self::resolveDb($db), $limit, $start, $end);
    }

    /**
     * رتبهٔ کاربر در ماه هدف (۱-محور، با همان ترتیب قطعیِ top()).
     * null = هیچ رویداد XP در این ماه برای او ثبت نشده است.
     */
    public static function rankFor(int $userId, ?\DateTimeImmutable $month = null, ?\Core\Database $db = null): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        [$start, $end] = self::monthWindow($month);

        $stmt = self::resolveDb($db)->prepare("
            SELECT ranked.rk
            FROM (
                SELECT se.entity_id,
                       RANK() OVER (ORDER BY SUM(se.delta) DESC, se.entity_id ASC) AS rk
                FROM score_events se
                WHERE se.entity_type = 'user'
                  AND se.domain LIKE 'xp\\_%'
                  AND se.created_at >= ? AND se.created_at < ?
                GROUP BY se.entity_id
            ) ranked
            WHERE ranked.entity_id = ?
            LIMIT 1
        ");
        $stmt->execute([$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $userId]);
        $rk = $stmt->fetchColumn();

        return $rk !== false && $rk !== null ? (int)$rk : null;
    }

    /**
     * صدرنشینِ ماهِ گذشته — پنجرهٔ ‎[اول ماه قبل، اول ماه جاری)‎
     * (آینهٔ مفهوم X366 در سمت رفرال، اما روی لجر XP).
     *
     * @return array{user_id: int, name: string, total: float, rank: int}|null
     */
    public static function championOfPreviousMonth(?\Core\Database $db = null): ?array
    {
        [$start, $end] = self::monthWindow(new \DateTimeImmutable('first day of last month'));
        $rows = self::topRows(self::resolveDb($db), 1, $start, $end);

        return $rows[0] ?? null;
    }

    // ─────────────────────────────────────────────────────────────
    // Helpers — یک‌منبعه
    // ─────────────────────────────────────────────────────────────

    /**
     * کوئری مشترک top() و championOfPreviousMonth().
     *
     * تای‌بریک قطعی (آینهٔ getTopMonthlyReferrer): total DESC، سپس entity_id ASC
     * تا رتبه‌ها بین فراخوانی‌ها و بین top()/rankFor() پایدار بمانند.
     *
     * @return list<array{user_id: int, name: string, total: float, rank: int}>
     */
    private static function topRows(\Core\Database $db, int $limit, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $stmt = $db->prepare("
            SELECT se.entity_id AS user_id,
                   COALESCE(NULLIF(u.full_name, ''), u.username) AS name,
                   SUM(se.delta) AS total
            FROM score_events se
            JOIN users u ON u.id = se.entity_id
            WHERE se.entity_type = 'user'
              AND se.domain LIKE 'xp\\_%'
              AND se.created_at >= ? AND se.created_at < ?
            GROUP BY se.entity_id, u.id, u.username, u.full_name
            ORDER BY total DESC, se.entity_id ASC
            LIMIT ?
        ");
        $stmt->bindValue(1, $start->format('Y-m-d H:i:s'));
        $stmt->bindValue(2, $end->format('Y-m-d H:i:s'));
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        $rank = 0;
        /** @var \stdClass $r */
        foreach (($stmt->fetchAll(\PDO::FETCH_OBJ) ?: []) as $r) {
            $rows[] = [
                'user_id' => (int)$r->user_id,
                'name'    => (string)($r->name ?? ''),
                'total'   => (float)$r->total,
                'rank'    => ++$rank,
            ];
        }
        return $rows;
    }

    /**
     * پنجرهٔ ماه هدف به‌صورت ‎[اول ماه ۰۰:۰۰، اول ماه بعد ۰۰:۰۰)‎
     * در منطقهٔ زمانی جاری پروسه (= منطقهٔ اپ؛ سند بالای کلاس).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function monthWindow(?\DateTimeImmutable $month): array
    {
        $m = ($month ?? new \DateTimeImmutable('now'));
        $start = $m->setDate((int)$m->format('Y'), (int)$m->format('n'), 1)->setTime(0, 0, 0);
        // «first day of next month» — بدون gotcha سرریز ‎±1 month‎ (درس X366)
        $end = $start->modify('first day of next month')->setTime(0, 0, 0);

        return [$start, $end];
    }

    /** حل DB: تزریق صریح در اولویت؛ وگرنه از کانتینر (singleton خانه) */
    private static function resolveDb(?\Core\Database $db): \Core\Database
    {
        if ($db instanceof \Core\Database) {
            return $db;
        }
        return \Core\Container::getInstance()->make(\Core\Database::class);
    }
}

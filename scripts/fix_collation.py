#!/usr/bin/env python3
"""
fix_collation.py — یکسان‌سازی کامل collation پایگاه‌داده چرتکه به utf8mb4_unicode_ci
ریشهٔ خطای 1267 (Illegal mix of collations) در مایگریشن‌ها/کوئری‌های JOIN.

روش ریشه‌ای:
  ۱) SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci پیش از هر کوئری (سشن)
  ۲) تبدیل پیش‌فرض دیتابیس
  ۳) CONVERT TO روی هر جدول (ستون‌ها + ایندکس‌ها)
  ۴) گزارش ناهمخوان‌های باقی‌مانده
"""
import sys
import pymysql
from pymysql.constants import CLIENT

HOST, PORT, USER, DB = "127.0.0.1", 3306, "root", "chortk"
TARGET = "utf8mb4_unicode_ci"
CHARSET = "utf8mb4"

SET_NAMES = f"SET NAMES {CHARSET} COLLATE {TARGET}"


def connect():
    return pymysql.connect(
        host=HOST, port=PORT, user=USER, database=DB,
        charset=CHARSET, collation=TARGET,
        client_flag=CLIENT.MULTI_STATEMENTS, autocommit=True,
    )


def q(cur, sql, args=None):
    cur.execute(SET_NAMES)
    cur.execute(sql, args or ())


def main():
    conn = connect()
    cur = conn.cursor()

    q(cur, f"ALTER DATABASE `{DB}` CHARACTER SET {CHARSET} COLLATE {TARGET}")
    print(f"[1/4] database default → {TARGET}")

    q(cur, "SHOW TABLES")
    tables = [r[0] for r in cur.fetchall()]
    print(f"[2/4] converting {len(tables)} tables ...")

    # views را نمی‌شود CONVERT کرد — جدا می‌شماریم
    skipped, converted, failed = [], 0, []
    for t in tables:
        try:
            q(cur, "SELECT TABLE_TYPE FROM information_schema.TABLES "
                   "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s", (DB, t))
            ttype = cur.fetchone()
            if ttype and ttype[0] != 'BASE TABLE':
                skipped.append((t, ttype[0]))
                continue
            q(cur, f"ALTER TABLE `{t}` CONVERT TO CHARACTER SET {CHARSET} COLLATE {TARGET}")
            converted += 1
        except Exception as e:  # noqa: BLE001
            failed.append((t, str(e)[:160]))

    print(f"      converted={converted} skipped(views)={len(skipped)} failed={len(failed)}")
    for t, e in failed:
        print(f"      FAIL {t}: {e}")

    # [3/4] بررسی ستون‌های ناهمخوان
    q(cur, "SELECT TABLE_NAME, COLUMN_NAME, COLLATION_NAME FROM information_schema.COLUMNS "
           "WHERE TABLE_SCHEMA=%s AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> %s", (DB, TARGET))
    bad = cur.fetchall()
    print(f"[3/4] columns with non-{TARGET}: {len(bad)}")
    for t, c, coll in bad[:20]:
        print(f"      {t}.{c} → {coll}")

    # [4/4] پروسیجر/فانکشن/تریگر/ویو — فقط شمارش (تعریف‌شان معمولاً مشکل‌ساز نیستند)
    print(f"[4/4] done. views={len(skipped)}")

    conn.close()
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())

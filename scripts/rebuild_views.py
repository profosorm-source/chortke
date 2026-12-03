#!/usr/bin/env python3
"""rebuild_views.py — بازسازی ویوها با collation_connection درست (utf8mb4_unicode_ci)
ریشه: literalهای داخل ویو collation سشنِ لحظهٔ ساخت را به‌ارث می‌برند؛ ویوهای قدیمی
با utf8mb4_general_ci ساخته شده‌اند → خطای 1267 در JOIN/UNION.
"""
import pymysql
from pymysql.constants import CLIENT

HOST, PORT, USER, DB = "127.0.0.1", 3306, "root", "chortk"
TARGET = "utf8mb4_unicode_ci"

conn = pymysql.connect(host=HOST, port=PORT, user=USER, database=DB,
                       charset="utf8mb4", collation=TARGET,
                       client_flag=CLIENT.MULTI_STATEMENTS, autocommit=True)
cur = conn.cursor()
cur.execute(f"SET NAMES utf8mb4 COLLATE {TARGET}")

cur.execute("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA=%s", (DB,))
views = [r[0] for r in cur.fetchall()]
print(f"views: {views}")

import re
for v in views:
    cur.execute("SHOW CREATE VIEW `%s`" % v)
    row = cur.fetchone()
    body = row[1]
    # حذف DEFINER و افزودن CREATE OR REPLACE — بازسازی با سشنِ unicode_ci
    body = re.sub(r"CREATE ALGORITHM=([^ ]+) DEFINER=`[^`]+`@`[^`]+`",
                  r"CREATE OR REPLACE ALGORITHM=\1", body)
    try:
        cur.execute("DROP VIEW IF EXISTS `%s`" % v)
        cur.execute(f"SET NAMES utf8mb4 COLLATE {TARGET}")
        cur.execute(body)
        print(f"  rebuilt {v} ✓")
    except Exception as e:  # noqa: BLE001
        print(f"  FAIL {v}: {str(e)[:200]}")

# راستی‌آزمایی نهایی
cur.execute(f"SET NAMES utf8mb4 COLLATE {TARGET}")
cur.execute("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS "
            "WHERE TABLE_SCHEMA=%s AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> %s",
            (DB, TARGET))
rest = cur.fetchall()
print(f"remaining non-{TARGET} columns: {len(rest)}")
for t, c in rest:
    print(f"  {t}.{c}")
conn.close()

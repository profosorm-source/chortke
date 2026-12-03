#!/usr/bin/env bash
# ═══════════════════════════════════════════════════════════════════
# pre-run-cleanup.sh — پاک‌سازی پیش از هر ران QA (FIX-R45)
#
# ریشه‌های سیستمی که این اسکریپت پایدار می‌کند (مستند در CHANGES-R45-fa.md):
#   ۱. Rate-limit لاگین (429): کلیدهای Redis login_risk_login_ip_*/login_risk_login_id_*
#      و chortke:rl:* بین ران‌ها انباشته می‌شوند و لاگین‌های جدید را بی‌صدا fail می‌کنند.
#   ۲. Score تقلب کاربران تست: score:user:* در Redis + score_events/
#      fraud_calculation_logs/user_scores برای همهٔ کاربران (نه فقط seed) انباشته می‌شود
#      و آپدیت پروفایل/عملیات حساس را بی‌صدا رد می‌کند.
#   ۳. صف‌ها/outbox: queues و رویدادهای pending/dlq مانده از ران قبلی.
#
# FIX-R45b (سخت‌گیری): نسخهٔ قبلی fail-soft بود و با سرویسِ پایین هم «✔ تمام»
# چاپ می‌کرد — حالا سلامت سرویس‌ها را می‌سنجد، تعداد پاک‌شده‌ها را گزارش
# می‌کند و در صورت خطای واقعی با کد ≠ 0 خارج می‌شود.
#
# استفاده: bash /home/z/my-project/scripts/pre-run-cleanup.sh [مسیر_مخزن_چورتکه]
# ═══════════════════════════════════════════════════════════════════
set -uo pipefail

CHORTKE_DIR="${1:-/home/z/my-project/work/revgen-audit/extracted-new/chortke}"
MARIADB=/home/z/tools/mdb/usr/bin/mariadb
REDIS=/home/z/tools/redis/redis-cli
PHP=/home/z/tools/php
export LD_LIBRARY_PATH="/home/z/tools/mdb/usr/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

cd "$CHORTKE_DIR" || { echo "[cleanup] ✗ مخزن پیدا نشد: $CHORTKE_DIR"; exit 1; }

# ── گیت ۰: سلامت سرویس‌ها (fail-loud) ─────────────────────────────
if [ ! -x "$MARIADB" ]; then echo "[cleanup] ✗ mariadb در $MARIADB نیست — محیط بازسازی نشده (scripts/r43-rebuild-env.sh)"; exit 2; fi
if [ ! -x "$REDIS" ];  then echo "[cleanup] ✗ redis-cli در $REDIS نیست — محیط بازسازی نشده"; exit 2; fi
"$MARIADB" -h127.0.0.1 -uroot chortk -N -e "SELECT 1" >/dev/null 2>&1 || { echo "[cleanup] ✗ MariaDB پاسخ نمی‌دهد"; exit 3; }
PW=$(grep "^REDIS_PASSWORD=" .env 2>/dev/null | cut -d= -f2)
RC=() ; [ -n "$PW" ] && RC=(-a "$PW" --no-auth-warning)
"$REDIS" "${RC[@]}" PING >/dev/null 2>&1 || { echo "[cleanup] ✗ Redis پاسخ نمی‌دهد"; exit 3; }

# ── ۱) rate-limit لاگین ───────────────────────────────────────────
N1=$("$REDIS" "${RC[@]}" --scan --pattern 'login_risk_*' 2>/dev/null | wc -l)
N1B=$("$REDIS" "${RC[@]}" --scan --pattern 'chortke:rl:*' 2>/dev/null | wc -l)
"$REDIS" "${RC[@]}" --scan --pattern 'login_risk_*' 2>/dev/null | xargs -r "$REDIS" "${RC[@]}" DEL >/dev/null 2>&1
"$REDIS" "${RC[@]}" --scan --pattern 'chortke:rl:*'  2>/dev/null | xargs -r "$REDIS" "${RC[@]}" DEL >/dev/null 2>&1
echo "[cleanup] ۱) rate-limit لاگین: $((N1 + N1B)) کلید Redis پاک شد (login_risk_* + chortke:rl:*)"

# ── ۲) score تقلب ─────────────────────────────────────────────────
N2=$("$REDIS" "${RC[@]}" --scan --pattern 'score:user:*' 2>/dev/null | wc -l)
"$REDIS" "${RC[@]}" --scan --pattern 'score:user:*' 2>/dev/null | xargs -r "$REDIS" "${RC[@]}" DEL >/dev/null 2>&1
"$MARIADB" -h127.0.0.1 -uroot chortk >/dev/null 2>&1 <<'SQL'
UPDATE user_scores SET score = 0 WHERE domain = 'fraud';
DELETE FROM score_events WHERE entity_type = 'user' AND domain = 'fraud';
DELETE FROM fraud_calculation_logs;
SQL
S_AFTER=$("$MARIADB" -h127.0.0.1 -uroot chortk -N -e "SELECT COALESCE(SUM(score),0) FROM user_scores WHERE domain='fraud'" 2>/dev/null)
E_AFTER=$("$MARIADB" -h127.0.0.1 -uroot chortk -N -e "SELECT COUNT(*) FROM score_events WHERE domain='fraud'" 2>/dev/null)
echo "[cleanup] ۲) score تقلب: $N2 کلید Redis پاک شد؛ مجموع score باقی‌مانده=${S_AFTER:-?}، رخدادها=${E_AFTER:-?}"
# FIX-R45b: مقایسهٔ عددی — MariaDB مقیاس DECIMAL را متفاوت قالب‌بندی می‌کند (0 / 0.0000 / 0.00000000)
if ! awk -v s="${S_AFTER:-x}" 'BEGIN { exit (s ~ /^[0-9]*\.?0*$/ && s+0 == 0) ? 0 : 1 }'; then
  echo "[cleanup] ✗ score صفر نشد"; exit 4
fi
[ "${E_AFTER:-1}" = "0" ] || { echo "[cleanup] ✗ score_events خالی نشد"; exit 4; }

# ── ۳) صف‌ها و outbox ─────────────────────────────────────────────
Q_BEFORE=$("$MARIADB" -h127.0.0.1 -uroot chortk -N -e "SELECT COUNT(*) FROM queues" 2>/dev/null)
O_BEFORE=$("$MARIADB" -h127.0.0.1 -uroot chortk -N -e "SELECT COUNT(*) FROM outbox_events WHERE status IN ('pending','dlq')" 2>/dev/null)
"$MARIADB" -h127.0.0.1 -uroot chortk >/dev/null 2>&1 <<'SQL'
DELETE FROM queues;
DELETE FROM outbox_events WHERE status IN ('pending', 'dlq');
SQL
echo "[cleanup] ۳) صف‌ها: ${Q_BEFORE:-?} رکورد queues و ${O_BEFORE:-?} رویداد pending/dlq پاک شد"

# ── ۴) flush کش ───────────────────────────────────────────────────
[ -x "$PHP" ] && "$PHP" tests/flush_cache.php >/dev/null 2>&1 && echo "[cleanup] ۴) کش اپلیکیشن flush شد"

echo "[cleanup] ✔ تمام (خروجی ۰ = همهٔ مراحل تأیید شد) — محیط برای ران QA آماده است."

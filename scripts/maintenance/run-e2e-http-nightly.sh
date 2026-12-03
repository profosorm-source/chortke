#!/bin/bash
# ═══════════════════════════════════════════════════════════════════════════
# run-e2e-http-nightly.sh — Chortke Phase-3 maintenance program
# (درس فاز ۳ — مصوب کارفرما: تست E2E واقعی HTTP خارج از سوئیت پیش‌فرض است؛
#  اجرای دوره‌ای RuntimeHttpBehaviorTest تا باگ‌های «فقط-واقعی» همیشه صید شوند)
#
# What it does:
#   1. Boots the runtime stack if down (MariaDB/Redis/harness 8090/workers)
#   2. Runs tests/E2E/RuntimeHttpBehaviorTest.php against the real HTTP harness
#   3. Writes a timestamped log + appends a JSON line to e2e-http-history.jsonl
#   4. Exit code 0 = green; non-zero = failures (suitable for cron/alerting)
# ═══════════════════════════════════════════════════════════════════════════

# 🛡️ FIX-CH39: set -Eeuo pipefail — شکست هر گام (readiness/flush/phpunit) دیگر
# بی‌صدا ادامه نمی‌یابد؛ مسیرها portable: root از محل اسکریپت، binaryها از env/PATH.
set -Eeuo pipefail
APP_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
PHP_BIN=${PHP_BIN:-$(command -v php || echo /tmp/phpbin/php)}
LOG_DIR="$APP_DIR/storage/logs"
STAMP=$(date +%Y-%m-%d_%H-%M-%S)
RUN_LOG="$LOG_DIR/e2e-http-nightly-$STAMP.log"
HISTORY="$LOG_DIR/e2e-http-history.jsonl"

mkdir -p "$LOG_DIR"

echo "[e2e-nightly] $STAMP — booting runtime stack if needed" | tee "$RUN_LOG"
if [ -f /home/z/start-services.sh ]; then
  bash /home/z/start-services.sh >> "$RUN_LOG" 2>&1 || echo "[e2e-nightly] WARN: start-services rc=$?" >> "$RUN_LOG"
fi
sleep 2

# Harness readiness probe (black-box target must answer HTTP 200)
for i in $(seq 1 15); do
  code=$(curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8090/ --max-time 5 || true)
  [ "$code" = "200" ] && break
  sleep 2
done
# FIX-CH39: readiness شکست ⇒ fatal (قبلاً فقط پیام می‌چاپید و ادامه می‌داد)
if [ "${code:-000}" != "200" ]; then
  echo "[e2e-nightly] FAIL: harness 8090 not ready (code=${code:-000})" | tee -a "$RUN_LOG"
  echo "{\"ts\":\"$STAMP\",\"result\":\"harness_down\"}" >> "$HISTORY"
  exit 2
fi

# Clean limiter/cache state so the run is idempotent regardless of prior runs
# (login rate limiter = 5 attempts / 5 min per IP; E2E shares 127.0.0.1).
REDIS_DB=$(grep -E "^REDIS_DB=" /home/z/my-project/chortke/.env 2>/dev/null | cut -d= -f2 | tr -dc '0-9')
REDIS_DB=${REDIS_DB:-0}
REDIS_CLI=${REDIS_CLI:-$(command -v redis-cli || echo /home/z/tools/redis-root/usr/bin/redis-cli)}
# FIX-CH39: FLUSHDB شکست = fatal — suite روی runtime نشسته با limiter قبلی نرود
"$REDIS_CLI" -n "$REDIS_DB" FLUSHDB >/dev/null 2>&1 \
  && echo "[e2e-nightly] redis DB $REDIS_DB flushed (clean limiter state)" | tee -a "$RUN_LOG" \
  || { echo "[e2e-nightly] FAIL: redis FLUSHDB failed" | tee -a "$RUN_LOG"; exit 3; }

cd "$APP_DIR" || exit 2
echo "[e2e-nightly] running RuntimeHttpBehaviorTest ..." | tee -a "$RUN_LOG"
"$PHP_BIN" vendor/bin/phpunit tests/E2E/RuntimeHttpBehaviorTest.php >> "$RUN_LOG" 2>&1
RC=$?

SUMMARY=$(grep -E "OK \(|FAILURES!|ERRORS!" "$RUN_LOG" | tail -1)
echo "[e2e-nightly] phpunit exit=$RC ; $SUMMARY" | tee -a "$RUN_LOG"
SAFE_SUMMARY=$(printf '%s' "$SUMMARY" | sed 's/"/\x27/g' | tr -d '\n')
printf '{"ts":"%s","exit":%d,"summary":"%s","log":"%s"}\n' \
  "$STAMP" "$RC" "$SAFE_SUMMARY" "$RUN_LOG" >> "$HISTORY"

# Keep only the 30 most recent run logs
ls -1t "$LOG_DIR"/e2e-http-nightly-*.log 2>/dev/null | tail -n +31 | xargs -r rm -f

exit $RC

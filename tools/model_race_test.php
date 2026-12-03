<?php
declare(strict_types=1);

/**
 * Race-condition test for Model::firstOrCreate / updateOrCreate.
 *
 * 🧹 FIX-COSMET-31 (X6/خارج از لنز) — ۲۰۲۶-۱۱-۰۷: از tests/ ریشه به tools/ منتقل شد.
 * این فایل یک اسکریپت مستقل CLI است (pcntl_fork + تعریف کلاس‌های test-double در
 * namespace Core و App\Models)، نه تست PHPUnit — بیرون از testsuiteهای phpunit.xml
 * (Unit/Integration) بود ولی ماندنش در tests/ ریشه، ریسک بارگذاری/تصادم کلاس با
 * fixtureها را در ابزارهای آینده نگه می‌داشت. tools/ مکان استاندارد اسکریپت‌های
 * QA مستقل همین درخت است (behav1-live-test و…).
 *
 * Strategy
 * ────────
 *   • A test-double Core\Database delegates to SQLite-in-WAL-mode (allows
 *     true concurrent transactions across forked processes).
 *   • pcntl_fork() spawns N children that hammer the same row simultaneously.
 *     SQLite's UNIQUE constraint guarantees only one INSERT wins; the rest
 *     must recover via the catch path and return the SAME row id.
 *
 * Pass criteria:
 *   T1 — N concurrent firstOrCreate yields exactly ONE row in the DB.
 *   T2 — All N callers receive an object with the SAME id.
 *   T3 — Non-UNIQUE constraint failures (e.g. NOT NULL) are re-thrown.
 *   T4 — A UNIQUE violation that doesn't match the lookup columns surfaces
 *        a clear RuntimeException pointing at the missing constraint.
 */

namespace Core {
    // ── Minimal test-double for Core\Database, defined BEFORE Model loads ───
    class Database
    {
        private \PDO $pdo;
        private int $level = 0;

        public function __construct(\PDO $pdo) { $this->pdo = $pdo; }
        public function getPdo(): \PDO         { return $this->pdo; }
        public function table(string $t)
        {
            $qb = new QueryBuilder($this->pdo);
            return $qb->table($t);
        }
        public function inTransaction(): bool  { return $this->pdo->inTransaction(); }

        public function beginTransaction(): void
        {
            if ($this->level === 0) $this->pdo->beginTransaction();
            else $this->pdo->exec("SAVEPOINT sp_{$this->level}");
            $this->level++;
        }
        public function commit(): void
        {
            $this->level--;
            if ($this->level === 0) $this->pdo->commit();
            else $this->pdo->exec("RELEASE SAVEPOINT sp_{$this->level}");
        }
        public function rollback(): void
        {
            $this->level--;
            if ($this->level <= 0) {
                $this->level = 0;
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT sp_{$this->level}");
            }
        }
    }
}

namespace {
    // 🧹 FIX-COSMET-31: گارد CLI — اسکریپت fork می‌کند؛ هرگز نباید از وب اجرا شود.
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit('Access denied: این اسکریپت فقط از طریق CLI قابل اجراست.');
    }
    require_once __DIR__ . '/../core/QueryBuilder.php';
    require_once __DIR__ . '/../core/Model.php';
}

namespace App\Models {
    class TestUser extends \Core\Model
    {
        protected static string $table = 'users';
        // FIX-RACE-PHASE5 (خطای از-قبل): قرارداد جاریِ Model، create() را
        // deny-by-default می‌کند (FIX-S9-03) — $fillable خالی یعنی هیچ ستونی
        // نوشته نمی‌شود → «Insert data is empty». مدل‌های تست ستون‌های
        // نوشتنی را صریح اعلام می‌کنند (هم‌قرارداد با مدل‌های واقعی).
        protected array $fillable = ['email', 'name', 'updated_at'];
    }
    class TestThing extends \Core\Model
    {
        protected static string $table = 'things';   // no UNIQUE on slug — see T4
        protected array $fillable = ['slug', 'updated_at', 'id']; // id برای تصادم PK در T4
    }
}

namespace {

    use Core\Database;
    use App\Models\TestUser;
    use App\Models\TestThing;

    $dbFile = sys_get_temp_dir() . '/model_race_' . getmypid() . '.sqlite';
    @unlink($dbFile);

    $bootstrap = function () use ($dbFile): PDO {
        $pdo = new PDO("sqlite:$dbFile");
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_OBJ);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        return $pdo;
    };

    $pdo = $bootstrap();
    $pdo->exec("CREATE TABLE users (
        id    INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        name  TEXT,
        updated_at TEXT
    )");
    $pdo->exec("CREATE TABLE things (
        id   INTEGER PRIMARY KEY AUTOINCREMENT,
        slug TEXT NOT NULL,
        updated_at TEXT
    )");
    unset($pdo);

    $ok = true;
    $report = function (string $name, bool $passed, string $detail = '') use (&$ok) {
        echo ($passed ? "✓ " : "✗ ") . $name;
        if ($detail !== '') echo "  — $detail";
        echo "\n";
        if (!$passed) $ok = false;
    };

    // ─── T1+T2: race-safe firstOrCreate ────────────────────────────────────
    $N = 8;
    echo "═══ T1+T2: $N concurrent firstOrCreate() on UNIQUE column ═══\n";
    if (!function_exists('pcntl_fork')) {
        $report('skip (pcntl not available)', true);
    } else {
        $resultsFile = sys_get_temp_dir() . '/race_results_' . getmypid() . '.txt';
        @unlink($resultsFile);

        $pids = [];
        for ($i = 0; $i < $N; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $pdoChild = $bootstrap();
                    $db = new Database($pdoChild);
                    $model = new TestUser($db);
                    usleep(random_int(0, 5000));   // jitter so children interleave
                    $row = $model->firstOrCreate(
                        ['email' => 'race@example.com'],
                        ['name'  => 'child-' . $i]
                    );
                    file_put_contents($resultsFile, "OK:{$row->id}\n", FILE_APPEND | LOCK_EX);
                } catch (\Throwable $e) {
                    file_put_contents($resultsFile, "ERR:" . get_class($e) . ":" . $e->getMessage() . "\n",
                        FILE_APPEND | LOCK_EX);
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $p) pcntl_waitpid($p, $st);

        $pdo = $bootstrap();
        $rowCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email='race@example.com'")->fetchColumn();
        $report("T1: exactly one row created", $rowCount === 1, "got $rowCount row(s)");

        $lines = array_filter(explode("\n", (string) @file_get_contents($resultsFile)));
        $ids = [];
        foreach ($lines as $l) if (str_starts_with($l, 'OK:')) $ids[] = (int) substr($l, 3);
        $allSame = count($ids) === $N && count(array_unique($ids)) === 1;
        $report("T2: all $N callers got the same id", $allSame,
            $allSame ? "id=" . $ids[0] : "ids=" . implode(',', $ids) . " (" . (count($lines) - count($ids)) . " errors)");

        @unlink($resultsFile);
    }

    // ─── T3: non-uniqueness errors must NOT be swallowed ──────────────────
    echo "\n═══ T3: NOT NULL violation must propagate (not silently retry) ═══\n";
    $pdo = $bootstrap();
    $db  = new Database($pdo);
    $model = new TestUser($db);
    $thrown = null;
    try {
        // NOT NULL violation comes through as SQLSTATE 23000 too on some
        // drivers; old code retried; new code must not.
        $model->firstOrCreate(['email' => null], ['name' => 'should-fail']);
    } catch (\Throwable $e) { $thrown = $e; }
    $report("T3: NOT NULL violation re-thrown",
        $thrown instanceof \PDOException || $thrown instanceof \RuntimeException,
        $thrown ? get_class($thrown) : 'no exception');

    // ─── T4: missing UNIQUE constraint → clear error, not silent loop ─────
    echo "\n═══ T4: UNIQUE on wrong column → clear RuntimeException ═══\n";
    $pdo = $bootstrap();
    $db  = new Database($pdo);
    $pdo->exec("INSERT INTO things (id, slug) VALUES (999, 'pre-seeded')");
    $thrown = null;
    try {
        // We attempt firstOrCreate with attribute 'slug=never-matches' (no
        // such row), and pass $values containing id=999, which collides on
        // PRIMARY KEY. UNIQUE fires but recovery SELECT(slug='never-matches')
        // returns nothing → must throw RuntimeException explaining the
        // missing index on 'slug'.
        $model = new TestThing($db);
        $model->firstOrCreate(['slug' => 'never-matches'], ['id' => 999]);
    } catch (\Throwable $e) { $thrown = $e; }
    $report("T4: clear RuntimeException about missing UNIQUE",
        $thrown instanceof \RuntimeException && stripos($thrown->getMessage(), 'UNIQUE') !== false,
        $thrown ? get_class($thrown) . ': ' . substr($thrown->getMessage(), 0, 100) : 'no exception');

    @unlink($dbFile);
    @unlink($dbFile . '-wal');
    @unlink($dbFile . '-shm');

    echo "\n" . ($ok ? "✅ all tests passed" : "❌ some tests failed") . "\n";
    exit($ok ? 0 : 1);
}

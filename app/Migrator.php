<?php
declare(strict_types=1);

/**
 * 数据表迁移器：CLI（bin/migrate.php）与运行时兜底（.env 的 AUTO_MIGRATE）共用同一套逻辑。
 *
 * 约定：
 *  - 版本表 schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)；
 *  - 迁移文件 migrations/*.sql 按文件名排序、逐个应用，已记录的跳过（幂等）；
 *  - 单个文件包在事务里执行，失败整份回滚 —— 不留半张表（含 PRAGMA/VACUUM 的文件例外，会提示）；
 *  - run() 遇到第一个失败立即中止并返回 error，由调用方决定是否阻断发布；
 *  - verify() 反查 sqlite_master 确认真实存在，能抓出「迁移报成功但表没建」的假成功；
 *  - 并发锁由调用方负责（CLI 不需要，web 兜底必须），本类不自持锁。
 */
final class Migrator
{
    /** 版本记录表 */
    public const VERSION_TABLE = 'schema_migrations';

    /** 自检必备表：AI Agent 内核（014_ai_agents.sql）落地的表 */
    public const REQUIRED_TABLES = [
        'ai_providers',
        'ai_agents',
        'ai_runs',
        'ai_steps',
        'ai_materials',
    ];

    private string $root;
    private string $dbPath;

    public function __construct(?string $root = null, ?string $dbPath = null)
    {
        $base = $root !== null && trim($root) !== ''
            ? $root
            : (defined('APP_ROOT') ? (string) APP_ROOT : dirname(__DIR__));
        $this->root = rtrim($base, '/\\');

        if ($dbPath !== null && trim($dbPath) !== '') {
            $this->dbPath = self::absPath($this->root, $dbPath);
        } else {
            $this->dbPath = self::resolveDbPath($this->root);
        }
    }

    /* ---------------- 路径 ---------------- */

    private static function absPath(string $root, string $path): string
    {
        $p = trim($path);
        if (str_starts_with($p, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $p)) {
            return rtrim($p, '/\\');
        }
        return $root . '/' . ltrim(str_replace('\\', '/', $p), './');
    }

    private static function resolveDbPath(string $root): string
    {
        $raw = '';
        if (class_exists('Env')) {
            $raw = (string) (Env::get('DB_PATH') ?? '');
        }
        if ($raw === '') {
            $raw = 'data/app.sqlite';
        }
        return self::absPath($root, $raw);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function dbPath(): string
    {
        return $this->dbPath;
    }

    public function migrationsDir(): string
    {
        return $this->root . '/migrations';
    }

    /** 迁移文件清单：version(文件名) => 绝对路径，按文件名升序 */
    public function files(): array
    {
        $files = glob($this->migrationsDir() . '/*.sql') ?: [];
        sort($files);
        $out = [];
        foreach ($files as $file) {
            $out[basename($file)] = $file;
        }
        return $out;
    }

    /** 迁移文件快照签名，用于运行时兜底做「是否需要再查一次」的轻量判断 */
    public function signature(): string
    {
        $parts = [];
        foreach ($this->files() as $version => $file) {
            $parts[] = $version . ':' . (string) @filesize($file) . ':' . (string) @filemtime($file);
        }
        return sha1(implode('|', $parts));
    }

    /* ---------------- 连接 ---------------- */

    /**
     * 打开库连接。
     * $ensureVersionTable=true 时会建目录、开 WAL、建版本表（写操作）；
     * 传 false 时只读探查（用于 --if-pending / --status，尽量不碰库）。
     */
    public function open(bool $ensureVersionTable = true): PDO
    {
        $dir = dirname($this->dbPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $this->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        if ($ensureVersionTable) {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::VERSION_TABLE
                . ' (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)'
            );
        }
        return $pdo;
    }

    /** 版本表是否已存在 */
    public function hasVersionTable(PDO $pdo): bool
    {
        return $this->tableExists($pdo, self::VERSION_TABLE);
    }

    public function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1");
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    }

    /** 列是否真实存在（PRAGMA table_info）；表不存在时返回 false */
    public function columnExists(PDO $pdo, string $table, string $column): bool
    {
        try {
            $stmt = $pdo->prepare('PRAGMA table_info(' . $this->quoteIdent($table) . ')');
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((string) ($row['name'] ?? '') === $column) {
                    return true;
                }
            }
        } catch (Throwable) {
            // 表不存在等异常：视为列不存在
        }
        return false;
    }

    /** 标识符加双引号（防注入 + 兼容大小写表名） */
    private function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }

    /** 索引是否存在（查 sqlite_master） */
    public function indexExists(PDO $pdo, string $index): bool
    {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='index' AND name = ? LIMIT 1");
            $stmt->execute([$index]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    public function tables(PDO $pdo): array
    {
        $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter($rows, static fn($n) => $n !== 'sqlite_sequence'));
    }

    /** 已应用版本（无版本表时返回空数组） */
    public function applied(PDO $pdo): array
    {
        if (!$this->hasVersionTable($pdo)) {
            return [];
        }
        $rows = $pdo->query('SELECT version FROM ' . self::VERSION_TABLE . ' ORDER BY version')
            ->fetchAll(PDO::FETCH_COLUMN);
        return array_values($rows);
    }

    /** 待应用：version => 路径 */
    public function pending(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? $this->open(false);
        $applied = $this->applied($pdo);
        $out = [];
        foreach ($this->files() as $version => $file) {
            if (!in_array($version, $applied, true)) {
                $out[$version] = $file;
            }
        }
        return $out;
    }

    public function hasPending(): bool
    {
        return $this->pending() !== [];
    }

    /* ---------------- 执行 ---------------- */

    /**
     * 应用全部待应用迁移。
     * @param callable|null $log function(string $line): void
     * @return array{ok:bool,applied:array<string>,skipped:array<string>,error:string,failed:string,tables:array<string>}
     */
    public function run(?callable $log = null): array
    {
        $log = $log ?? static function (string $line): void {};
        $out = ['ok' => false, 'applied' => [], 'skipped' => [], 'error' => '', 'failed' => '', 'tables' => []];

        try {
            $pdo = $this->open(true);
        } catch (Throwable $e) {
            $out['error'] = '打开数据库失败：' . $e->getMessage();
            return $out;
        }

        $applied = $this->applied($pdo);

        foreach ($this->files() as $version => $file) {
            if (in_array($version, $applied, true)) {
                $out['skipped'][] = $version;
                $log('skip  ' . $version);
                continue;
            }
            $sql = (string) @file_get_contents($file);
            if (trim($sql) === '') {
                $out['failed'] = $version;
                $out['error'] = '迁移文件为空：' . $version;
                return $out;
            }

            $useTx = self::txSafe($sql);
            try {
                if ($useTx) {
                    $pdo->beginTransaction();
                } else {
                    $log('note  ' . $version . ' 含不可事务语句（PRAGMA/VACUUM/ATTACH），当前文件按顺序直写');
                }
                // 幂等护栏：重复加列/加索引自动跳过
                $guard = $this->guardAlterColumns($pdo, $sql, $log);
                foreach ($guard as $stmt) {
                    $pdo->exec($stmt);
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO ' . self::VERSION_TABLE . '(version, applied_at) VALUES(?, ?)'
                );
                $stmt->execute([$version, date('Y-m-d H:i:s')]);
                if ($useTx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $out['failed'] = $version;
                $out['error'] = '迁移失败 ' . $version . '：' . $e->getMessage();
                $log('fail  ' . $version);
                return $out;
            }
            $out['applied'][] = $version;
            $log('apply ' . $version);
        }

        try {
            $out['tables'] = $this->tables($pdo);
        } catch (Throwable $e) {
            $out['tables'] = [];
        }
        $out['ok'] = true;
        return $out;
    }

    /** 该 SQL 能否安全放进事务（SQLite 里 PRAGMA 写设置/ VACUUM / ATTACH 不行） */
    private static function txSafe(string $sql): bool
    {
        $s = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        if (preg_match('/\b(vacuum|attach|detach)\b/i', $s)) {
            return false;
        }
        if (preg_match('/\bpragma\s+\w+\s*(=|\.)/i', $s)) {
            return false;
        }
        if (preg_match('/\bcreate\s+virtual\s+table\b/i', $s)) {
            return false;
        }
        return true;
    }

    /**
     * 幂等护栏：把迁移 SQL 拆成可重执行的幂等语句。
     *
     * SQLite 不支持 `ADD COLUMN IF NOT EXISTS`；老实例若已手动加过该列（或版本表
     * 漏记），裸 ALTER 会报 `duplicate column name` 并让整份迁移事务回滚，触发更新器
     * 代码回滚（DB 已部分变更）。CREATE INDEX 不带 IF NOT EXISTS 时同理会报
     * `index already exists`。本方法解析出每条语句：
     *   - ALTER TABLE … ADD COLUMN：列已存在 → 注释掉
     *   - CREATE INDEX（无 IF NOT EXISTS）：索引已存在 → 注释掉
     * 其余语句原样保留。返回逐条可 exec 的语句数组。
     *
     * @param callable(string):void $log
     * @return array<int,string> 可逐条 exec 的语句列表
     */
    private function guardAlterColumns(PDO $pdo, string $sql, callable $log): array
    {
        // 按行扫描：遇 ; 结尾分句；触发器（BEGIN...END 内含 ;）靠 BEGIN/END 配对保持完整
        $lines = preg_split('/\r?\n/', $sql) ?: [];
        $stmts = [];
        $buf = '';
        $inTrigger = false;
        foreach ($lines as $line) {
            $buf .= $line . "\n";
            $trim = trim($line);
            if (preg_match('/^BEGIN\s*$/i', $trim)) {
                $inTrigger = true;
                continue;
            }
            if ($inTrigger && preg_match('/^END\s*;?\s*$/i', $trim)) {
                $inTrigger = false;
                $stmts[] = $buf;
                $buf = '';
                continue;
            }
            if (!$inTrigger && preg_match('/;\s*$/', $trim)) {
                $stmts[] = $buf;
                $buf = '';
            }
        }
        if (trim($buf) !== '') $stmts[] = $buf;

        $out = [];
        foreach ($stmts as $s) {
            // 提取纯 SQL（去注释行），用于分类匹配；原样保留 $s 执行（含注释无害）
            $codeOnly = implode(' ', array_filter(array_map(
                static fn(string $l): string => ltrim($l),
                preg_split('/\r?\n/', $s) ?: []
            ), static fn(string $l): bool => $l !== '' && !str_starts_with($l, '--')));
            $clean = trim($codeOnly);
            if ($clean === '') continue;

            if (preg_match('/^ALTER\s+TABLE\s+("[^"]+"|\S+)\s+ADD\s+(?:COLUMN\s+)?("[^"]+"|\S+)/i', $clean, $m)) {
                $table = trim($m[1], '"');
                $col = trim($m[2], '"');
                if ($col !== '' && $this->columnExists($pdo, $table, $col)) {
                    $log("note  列 {$table}.{$col} 已存在，跳过该 ALTER（幂等护栏）");
                    continue;
                }
            }
            if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?!IF\s+NOT\s+EXISTS)/i', $clean)) {
                if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:["\']?)([\w]+)(?:["\']?)/i', $clean, $mi)) {
                    $idx = $mi[1];
                    if ($this->indexExists($pdo, $idx)) {
                        $log("note  索引 {$idx} 已存在，跳过该 CREATE INDEX（幂等护栏）");
                        continue;
                    }
                }
            }
            $out[] = trim($s);
        }
        return $out;
    }

    /* ---------------- 自检 ---------------- */

    /**
     * 校验关键表是否真实存在。
     * @param array<int,string>|null $tables 默认用 REQUIRED_TABLES
     * @return array{ok:bool,missing:array<string>,present:array<string>}
     */
    public function verify(?PDO $pdo = null, ?array $tables = null): array
    {
        $tables = $tables !== null && $tables !== [] ? array_values($tables) : self::REQUIRED_TABLES;
        $pdo = $pdo ?? $this->open(false);
        $missing = [];
        $present = [];
        foreach ($tables as $t) {
            if ($t === '') {
                continue;
            }
            if ($this->tableExists($pdo, $t)) {
                $present[] = $t;
            } else {
                $missing[] = $t;
            }
        }
        return ['ok' => $missing === [], 'missing' => $missing, 'present' => $present];
    }

    /** 当前状态快照（只读，不建表） */
    public function status(): array
    {
        $out = [
            'db' => $this->dbPath,
            'exists' => is_file($this->dbPath),
            'files' => array_keys($this->files()),
            'applied' => [],
            'pending' => [],
            'tables' => [],
            'missing_required' => [],
        ];
        if (!$out['exists']) {
            $out['pending'] = $out['files'];
            $out['missing_required'] = self::REQUIRED_TABLES;
            return $out;
        }
        $pdo = $this->open(false);
        $out['applied'] = $this->applied($pdo);
        $out['tables'] = $this->tables($pdo);
        $out['pending'] = array_keys($this->pending($pdo));
        $out['missing_required'] = $this->verify($pdo)['missing'];
        return $out;
    }

    /* ---------------- 运行时兜底（AUTO_MIGRATE） ---------------- */

    /**
     * 请求期兜底迁移：仅在 .env 显式开启 AUTO_MIGRATE=true 时工作。
     * 设计成「几乎零成本」：迁移文件签名未变且 60 秒内检查过就直接返回；
     * 抢不到文件锁说明别的请求在做，直接返回；任何异常只记日志、不打断请求。
     *
     * @return array{ran:bool,applied:array<string>,error:string,skipped:string}
     */
    public static function autoApply(): array
    {
        $out = ['ran' => false, 'applied' => [], 'error' => '', 'skipped' => ''];

        if (!class_exists('Env') || !Env::bool('AUTO_MIGRATE', false)) {
            $out['skipped'] = 'disabled';
            return $out;
        }

        $self = new self();
        $gateFile = $self->gateDir() . '/migrate-gate.json';
        $lockFile = $self->gateDir() . '/migrate.lock';
        $dirMtime = (int) @filemtime($self->migrationsDir());

        try {
            if (!is_dir($self->gateDir())) {
                @mkdir($self->gateDir(), 0775, true);
            }

            // 快速路径：迁移目录 mtime 没变且 10 分钟内检查过 → 一个 stat 收工，不算签名、不开库
            $gate = is_file($gateFile) ? json_decode((string) @file_get_contents($gateFile), true) : null;
            if (is_array($gate)
                && (int) ($gate['dirm'] ?? -1) === $dirMtime
                && time() - (int) ($gate['at'] ?? 0) < 600
            ) {
                $out['skipped'] = 'gate';
                return $out;
            }

            $sig = $self->signature();
            if (is_array($gate) && (string) ($gate['sig'] ?? '') === $sig) {
                self::writeGate($gateFile, $sig, (int) ($gate['applied'] ?? 0), $dirMtime);
                $out['skipped'] = 'gate';
                return $out;
            }

            $fp = @fopen($lockFile, 'c');
            if (!$fp) {
                $out['skipped'] = 'no-lock-file';
                return $out;
            }
            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                fclose($fp);
                $out['skipped'] = 'locked';
                return $out;
            }

            try {
                if (!$self->hasPending()) {
                    self::writeGate($gateFile, $sig, 0, $dirMtime);
                    $out['skipped'] = 'up-to-date';
                    return $out;
                }
                $res = $self->run();
                $out['ran'] = true;
                $out['applied'] = $res['applied'];
                self::writeGate($gateFile, $sig, count($res['applied']), $dirMtime);

                if (!$res['ok']) {
                    $out['error'] = $res['error'];
                    if (class_exists('Log')) {
                        Log::error('AUTO_MIGRATE 迁移失败：' . $res['error'], ['db' => $self->dbPath()]);
                    }
                    return $out;
                }

                $ver = $self->verify();
                if (!$ver['ok']) {
                    $out['error'] = '迁移后自检缺表：' . implode(', ', $ver['missing']);
                    if (class_exists('Log')) {
                        Log::error('AUTO_MIGRATE 自检失败：' . implode(',', $ver['missing']), ['db' => $self->dbPath()]);
                    }
                } elseif (class_exists('Log')) {
                    Log::warn('AUTO_MIGRATE 已应用迁移：' . implode(', ', $res['applied']), ['db' => $self->dbPath()]);
                }
                return $out;
            } finally {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            if (class_exists('Log')) {
                Log::error('AUTO_MIGRATE 异常：' . $e->getMessage());
            }
            return $out;
        }
    }

    private static function writeGate(string $file, string $sig, int $applied, int $dirMtime): void
    {
        @file_put_contents($file, json_encode([
            'sig' => $sig,
            'at' => time(),
            'applied' => $applied,
            'dirm' => $dirMtime,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function gateDir(): string
    {
        $tmp = '';
        if (class_exists('Env')) {
            $tmp = (string) (Env::get('TEMP_DIR') ?? '');
        }
        if ($tmp !== '') {
            return self::absPath($this->root, $tmp);
        }
        return $this->root . '/data/tmp';
    }
}

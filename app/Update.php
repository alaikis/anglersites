<?php
declare(strict_types=1);

/* ============================================================
 * 版本检测与自动更新
 *
 * 唯一版本来源：仓库根目录 VERSION 文件（与 git 标签 v* 对应）
 * 分发通道：GitHub Releases（默认仓库 alaikis/anglersites，可用 UPDATE_REPO 覆盖）
 *
 * 安全边界：
 *  - check() 只读：仅访问 GitHub API 并把结果写入 data/tmp 缓存，不碰文件系统；
 *  - apply() 必须显式调用（CLI 参数 / 后台按钮），默认不对 cron 放开；
 *  - 安装前必须拿到官方 SHA256 并校验通过，否则直接中止；
 *  - 安装前把现有代码打包到 backups/，安装后执行 bin/migrate.php，失败自动回滚代码；
 *  - 永不覆盖 .env 与 data/（SQLite 库、上传文件、日志都在 data/ 下）。
 * ============================================================ */

final class Update
{
    /** 默认发布仓库（owner/repo），可用 .env 的 UPDATE_REPO 覆盖（用于 fork 自建） */
    public const DEFAULT_REPO = 'alaikis/anglersites';

    private const CACHE_OK_TTL = 600;   // 检查成功缓存 10 分钟
    private const CACHE_ERR_TTL = 120;  // 检查失败缓存 2 分钟，避免反复打 GitHub
    private const MAX_NOTES = 6000;     // 更新说明落库上限（字符）
    private const KEEP_BACKUPS = 5;     // 保留最近几份代码备份

    /** 更新时永不覆盖的根目录条目 */
    private const PROTECTED = [
        '.env', '.env.local', '.env.production', '.env.testing',
        'data', 'backups', '.git', 'node_modules', 'vendor', 'dist',
        // 仓库开发文件，运行时不需要，跳过避免不可写目录导致更新中止
        'openspec', 'docs', 'deploy', 'tests', 'scripts', '.github',
        'AGENTS.md', 'README.md', 'CLAUDE.md', 'LICENSE',
    ];

    /* ---------------- 基础信息 ---------------- */

    public static function root(): string
    {
        return defined('APP_ROOT') ? rtrim((string) APP_ROOT, '/\\') : dirname(__DIR__);
    }

    public static function versionFile(): string
    {
        return self::root() . '/VERSION';
    }

    /** 当前版本（读 VERSION 文件，缺失时回退 0.0.0） */
    public static function current(): string
    {
        $file = self::versionFile();
        $raw = is_file($file) ? (string) file_get_contents($file) : '';
        return self::normalize($raw !== '' ? $raw : '0.0.0');
    }

    /** 版本号归一化：去空白、去前缀 v */
    public static function normalize(string $version): string
    {
        $v = trim($version);
        if ($v !== '' && ($v[0] === 'v' || $v[0] === 'V')) {
            $v = substr($v, 1);
        }
        return $v === '' ? '0.0.0' : $v;
    }

    public static function repoSlug(): string
    {
        $repo = trim((string) (Env::get('UPDATE_REPO') ?? ''));
        return $repo !== '' ? $repo : self::DEFAULT_REPO;
    }

    public static function repoUrl(): string
    {
        return 'https://github.com/' . self::repoSlug();
    }

    private static function apiBase(): string
    {
        return 'https://api.github.com/repos/' . self::repoSlug();
    }

    /** 自动安装开关：默认关闭，必须在 .env 显式写 UPDATE_AUTO_INSTALL=true 才生效 */
    public static function autoInstallEnabled(): bool
    {
        return Env::bool('UPDATE_AUTO_INSTALL', false);
    }

    /* ---------------- 路径 ---------------- */

    private static function abs(string $path, string $fallback): string
    {
        $p = trim($path) !== '' ? trim($path) : $fallback;
        if (str_starts_with($p, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $p)) {
            return rtrim($p, '/\\');
        }
        return self::root() . '/' . ltrim(str_replace('\\', '/', $p), './');
    }

    public static function dataDir(): string
    {
        // 显式 DB_PATH 设定时用其父目录（兼容绝对路径部署）
        $db = trim((string) (Env::get('DB_PATH') ?? ''));
        if ($db !== '') {
            $dir = str_replace('\\', '/', dirname($db));
            return self::abs($dir === '.' ? 'data' : $dir, 'data');
        }
        // 未设 DB_PATH：APP_ID 隔离数据目录（多应用部署互不覆盖），空回退 data/
        $id = Env::appId();
        return self::abs($id !== '' ? "data/{$id}" : 'data', 'data');
    }

    public static function tempDir(): string
    {
        $explicit = trim((string) (Env::get('TEMP_DIR') ?? ''));
        if ($explicit !== '') {
            return self::abs($explicit, 'data/tmp');
        }
        $id = Env::appId();
        return self::abs($id !== '' ? "data/{$id}/tmp" : 'data/tmp', 'data/tmp');
    }

    public static function logDir(): string
    {
        $explicit = trim((string) (Env::get('LOG_DIR') ?? ''));
        if ($explicit !== '') {
            return self::abs($explicit, 'data/logs');
        }
        $id = Env::appId();
        return self::abs($id !== '' ? "data/{$id}/logs" : 'data/logs', 'data/logs');
    }

    public static function backupDir(): string
    {
        $explicit = trim((string) (Env::get('BACKUP_DIR') ?? ''));
        if ($explicit !== '') {
            return self::abs($explicit, 'backups');
        }
        // 多实例备份进 data/{APP_ID}/backups（不再顶层 backups/），老实例（APP_ID 空）仍顶层 backups/
        $id = Env::appId();
        return self::abs($id !== '' ? "data/{$id}/backups" : 'backups', 'backups');
    }

    private static function cacheFile(): string
    {
        return self::tempDir() . '/update-check.json';
    }

    /* ---------------- 检查更新（只读） ---------------- */

    public static function lastCheck(): ?array
    {
        $file = self::cacheFile();
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return null;
        }
        // 缓存可能是升级前写入的：升级后 current 已变化，必须按当前版本重新判定
        // “有新版本可用”，否则设置页会显示“同版本有新版本可用”和安装按钮。
        $latest = self::normalize((string) ($data['latest'] ?? ''));
        if ($latest !== '' && !empty($data['ok'])) {
            $data['latest'] = $latest;
            $data['current'] = self::current();
            $data['update_available'] = version_compare($latest, self::current(), '>');
        }
        return $data;
    }

    private static function writeCache(array $data): void
    {
        $file = self::cacheFile();
        @mkdir(dirname($file), 0775, true);
        $data['cached_at'] = time();
        @file_put_contents(
            $file,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    /** 读取 GitHub Releases 最新版本；$force=true 时忽略缓存 */
    public static function check(bool $force = false): array
    {
        $cached = self::lastCheck();
        if (!$force && $cached) {
            $ttl = !empty($cached['ok']) ? self::CACHE_OK_TTL : self::CACHE_ERR_TTL;
            if (time() - (int) ($cached['cached_at'] ?? 0) < $ttl) {
                return $cached;
            }
        }

        $res = self::httpGet(self::apiBase() . '/releases/latest', 10);
        $base = [
            'current' => self::current(),
            'checked_at' => date('c'),
            'auto_install' => self::autoInstallEnabled(),
            'repo' => self::repoSlug(),
            'repo_url' => self::repoUrl(),
        ];

        if (!$res['ok']) {
            // 降级：API 失败时从 releases Atom feed 获取最新版本（不受 API 限流）
            $feedUrl = 'https://github.com/' . self::repoSlug() . '/releases.atom';
            $feedRes = self::httpGet($feedUrl, 10);
            if ($feedRes['ok']) {
                $feed = (string) $feedRes['body'];
                if (preg_match('#<title>(?:[^<]*)\s*[/—]\s*(v[\d.]+)</title>#i', $feed, $fm)) {
                    $latest = self::normalize($fm[1]);
                    $zipUrl = 'https://github.com/' . self::repoSlug() . '/releases/download/' . $fm[1] . '/anglersites-' . $latest . '.zip';
                    $shaUrl = 'https://github.com/' . self::repoSlug() . '/releases/download/' . $fm[1] . '/SHA256SUMS.txt';
                    $out = $base + [
                        'ok' => true,
                        'error' => '',
                        'latest' => $latest,
                        'update_available' => version_compare(self::current(), $latest, '<'),
                        'zip_url' => $zipUrl,
                        'zip_name' => 'anglersites-' . $latest . '.zip',
                        'zip_size' => 0,
                        'sha_url' => $shaUrl,
                        'sha_name' => 'SHA256SUMS.txt',
                        'via' => 'atom-feed',
                    ];
                    self::writeCache($out);
                    return $out;
                }
            }
            $out = $base + [
                'ok' => false,
                'error' => self::errorText($res),
                'latest' => '',
                'update_available' => false,
            ];
            self::writeCache($out);
            return $out;
        }

        $json = json_decode((string) $res['body'], true);
        if (!is_array($json)) {
            $out = $base + [
                'ok' => false,
                'error' => 'GitHub 返回内容无法解析（可能被网关或代理拦截）。',
                'latest' => '',
                'update_available' => false,
            ];
            self::writeCache($out);
            return $out;
        }

        $tag = (string) ($json['tag_name'] ?? '');
        $latest = self::normalize($tag);
        $zipUrl = '';
        $zipName = '';
        $zipSize = 0;
        $shaUrl = '';
        $shaName = '';
        foreach ((array) ($json['assets'] ?? []) as $asset) {
            $name = (string) ($asset['name'] ?? '');
            $url = (string) ($asset['browser_download_url'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }
            if ($zipUrl === '' && preg_match('/\.zip$/i', $name)) {
                $zipUrl = $url;
                $zipName = $name;
                $zipSize = (int) ($asset['size'] ?? 0);
                continue;
            }
            if ($shaUrl === '' && preg_match('/(sha256|checksums?)/i', $name)) {
                $shaUrl = $url;
                $shaName = $name;
            }
        }

        $notes = (string) ($json['body'] ?? '');
        if (mb_strlen($notes) > self::MAX_NOTES) {
            $notes = mb_substr($notes, 0, self::MAX_NOTES) . "\n…（说明过长已截断，完整内容见 Release 页面）";
        }

        $out = $base + [
            'ok' => true,
            'error' => '',
            'latest' => $latest,
            'tag' => $tag,
            'name' => (string) ($json['name'] ?? $tag),
            'update_available' => version_compare($latest, self::current(), '>'),
            'prerelease' => (bool) ($json['prerelease'] ?? false),
            'published_at' => (string) ($json['published_at'] ?? ''),
            'notes' => $notes,
            'release_url' => (string) ($json['html_url'] ?? self::repoUrl() . '/releases'),
            'zip_url' => $zipUrl,
            'zip_name' => $zipName,
            'zip_size' => $zipSize,
            'sha_url' => $shaUrl,
            'sha_name' => $shaName,
        ];
        self::writeCache($out);
        return $out;
    }

    /** 后台设置页需要的展示数据 */
    public static function panel(): array
    {
        return [
            'current' => self::current(),
            'last' => self::lastCheck(),
            'auto' => self::autoInstallEnabled(),
            'repo_url' => self::repoUrl(),
            'releases_url' => self::repoUrl() . '/releases',
            'cli' => 'php ' . rtrim(str_replace('\\', '/', self::root()), '/') . '/bin/update.php --auto',
            'zip_ok' => extension_loaded('zip'),
        ];
    }

    /* ---------------- 安装更新（高风险，需显式调用） ---------------- */

    public static function apply(array $info, bool $allowSameVersion = false): array
    {
        $from = self::current();
        $to = self::normalize((string) ($info['latest'] ?? ''));
        $out = [
            'ok' => false,
            'from' => $from,
            'to' => $to,
            'message' => '',
            'backup' => null,
            'migrate' => '',
            'files' => 0,
            'steps' => [],
        ];

        if (!extension_loaded('zip')) {
            $out['message'] = '服务器未安装 PHP zip 扩展，无法安全解包，已中止。';
            return $out;
        }
        if (empty($info['ok'])) {
            $out['message'] = '未取得有效版本信息：' . (string) ($info['error'] ?? '检查更新失败');
            return $out;
        }
        if (empty($info['update_available']) && !$allowSameVersion) {
            $out['message'] = '当前已是最新版本（v' . $from . '），无需安装。';
            return $out;
        }
        $zipUrl = (string) ($info['zip_url'] ?? '');
        $shaUrl = (string) ($info['sha_url'] ?? '');
        // 允许用 .env 覆盖下载地址（内网镜像 / 已签名 zip），便于无 GitHub 出口的主机部署
        $envZip = trim((string) (Env::get('UPDATE_ZIP_URL') ?? ''));
        $envSha = trim((string) (Env::get('UPDATE_SHA_URL') ?? ''));
        if ($envZip !== '') {
            $zipUrl = $envZip;
        }
        if ($envSha !== '') {
            $shaUrl = $envSha;
        }
        if ($zipUrl === '') {
            $out['message'] = '该 Release 未提供 zip 安装包，无法安装。';
            return $out;
        }
        if ($shaUrl === '') {
            $out['message'] = '该 Release 未提供 SHA256 校验文件，出于安全考虑拒绝安装。';
            return $out;
        }
        if (!is_writable(self::root())) {
            $out['message'] = '项目目录不可写，无法更新：' . self::root();
            return $out;
        }

        $lock = self::lock();
        if ($lock === null) {
            $out['message'] = '已有更新任务正在运行，本次跳过。';
            return $out;
        }

        $stamp = date('Ymd-His');
        $work = self::tempDir() . '/update-' . $to . '-' . $stamp;
        $zipPath = self::tempDir() . '/anglersites-' . $to . '-' . $stamp . '.zip';

        try {
            @mkdir($work, 0775, true);

            /* 1. 下载安装包 */
            $dl = self::download($zipUrl, $zipPath);
            if (!$dl['ok']) {
                $out['message'] = '下载安装包失败：' . $dl['error'];
                self::writeLog('download-failed', ['to' => $to, 'error' => $dl['error']]);
                return $out;
            }
            $out['steps'][] = '已下载安装包（' . self::humanBytes((int) @filesize($zipPath)) . '）';

            /* 2. SHA256 校验 */
            $shaRes = self::httpGet($shaUrl, 20);
            if (!$shaRes['ok']) {
                $out['message'] = '下载 SHA256 校验文件失败：' . self::errorText($shaRes);
                self::writeLog('sha-download-failed', ['to' => $to]);
                return $out;
            }
            $zipBaseName = (string) ($info['zip_name'] ?? '');
            if ($zipBaseName === '') {
                $zipBaseName = basename((string) (parse_url($zipUrl, PHP_URL_PATH) ?: 'package.zip'));
            }
            $expected = self::matchSha((string) $shaRes['body'], $zipBaseName);
            if ($expected === '') {
                $out['message'] = '校验文件里没有找到安装包（' . $zipBaseName . '）对应的 SHA256，已中止。';
                self::writeLog('sha-missing', ['to' => $to, 'file' => $zipBaseName]);
                return $out;
            }
            $actual = hash_file('sha256', $zipPath);
            if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
                $out['message'] = 'SHA256 校验失败，安装包可能被篡改或不完整，已中止。';
                self::writeLog('sha-mismatch', ['to' => $to, 'expected' => $expected, 'actual' => (string) $actual]);
                return $out;
            }
            $out['steps'][] = 'SHA256 校验通过';

            /* 3. 解包到暂存目录 */
            if (!self::unzip($zipPath, $work)) {
                $out['message'] = '安装包解压失败，已中止。';
                return $out;
            }
            self::flattenSingleDir($work);
            foreach (['public/index.php', 'app/Support.php', 'VERSION'] as $need) {
                if (!is_file($work . '/' . $need)) {
                    $out['message'] = '安装包结构不完整（缺少 ' . $need . '），已中止。';
                    return $out;
                }
            }
            $pkgVersion = self::normalize((string) @file_get_contents($work . '/VERSION'));
            if ($to !== '' && version_compare($pkgVersion, $to, '!=')) {
                $out['message'] = '安装包内 VERSION（' . $pkgVersion . '）与 Release 版本（' . $to . '）不一致，已中止。';
                return $out;
            }
            $out['steps'][] = '安装包校验通过，版本 v' . $pkgVersion;

            /* 3.9 覆盖前预检：区分「致命不可写」（程序文件所在目录）与「可跳过不可写」（开发目录/挂载只读目录）。
               致命项（app/bin/public/views/migrations 等运行必需）不可写 → 中止；
               非致命项 → 收集为 skipped，复制阶段自动跳过并记录，不让整个更新失败。 */
            $skipped = [];
            $pre = self::preflight($work);
            if (!$pre['ok']) {
                $fatal = array_values(array_filter($pre['blocked'], static fn($b) => !self::isSkippableBlock($b)));
                $skipped = array_values(array_filter($pre['blocked'], static fn($b) => self::isSkippableBlock($b)));
                if ($fatal !== []) {
                    $list = implode("\n- ", $fatal);
                    $out['message'] = '程序目录不可写，已中止（未改动任何文件）：' . "\n- " . $list
                        . "\n请检查 " . self::root() . ' 的属主与权限，或用拥有该目录的用户运行更新。';
                    self::writeLog('preflight-blocked', ['to' => $to, 'error' => mb_substr($list, 0, 1500)]);
                    return $out;
                }
                if ($skipped !== []) {
                    $out['steps'][] = '跳过不可写的 ' . count($skipped) . ' 个非运行必需目录：'
                        . implode('、', array_map(static fn($b) => self::blockPath($b), $skipped));
                }
            } else {
                $out['steps'][] = '覆盖前预检通过（目标目录可写）';
            }

            /* 4. 备份现有代码（文件名加 APP_ID 前缀，多实例同目录不撞名） */
            $id = Env::appId();
            $prefix = $id !== '' ? "code-{$id}-" : 'code-';
            $backup = self::backupDir() . '/' . $prefix . $from . '-' . $stamp . '.zip';
            $bk = self::zipTree(self::root(), $backup);
            if (!$bk['ok']) {
                $out['message'] = '备份现有代码失败（' . $bk['error'] . '），未做任何修改，已中止。';
                return $out;
            }
            $out['backup'] = $backup;
            $out['steps'][] = '已备份现有代码到 ' . $backup;

            /* 5. 覆盖程序文件（.env、data/ 等受保护条目不动；不可写的非必需目录自动跳过） */
            $skipTargets = [];
            if (!empty($skipped)) {
                foreach ($skipped as $skBlock) {
                    $skipTargets[] = self::blockPath($skBlock);
                }
            }
            $cp = self::copyTree($work, self::root(), $skipTargets);
            if (!$cp['ok']) {
                $restored = self::restore($backup);
                $out['message'] = '覆盖文件失败（' . $cp['error'] . '），' .
                    ($restored ? '已从备份回滚代码。' : '回滚失败，请手工从 ' . $backup . ' 恢复。');
                self::writeLog('copy-failed', ['to' => $to, 'error' => $cp['error']]);
                return $out;
            }
            $out['files'] = (int) $cp['files'];
            $sk = isset($cp['skipped']) ? (int) $cp['skipped'] : 0;
            $out['steps'][] = '已覆盖 ' . $cp['files'] . ' 个文件'
                . ($sk > 0 ? '（跳过 ' . $sk . ' 个不可写文件/目录）' : '')
                . '（.env 与 data/ 未触碰）';

            /* 6. 数据库迁移 */
            $mig = self::migrate();
            $out['migrate'] = $mig['output'];
            if (!$mig['ok']) {
                $restored = self::restore($backup);
                $out['message'] = '数据库迁移失败，' .
                    ($restored ? '已回滚代码（备份：' . $backup . '）。' : '回滚失败，请手工从 ' . $backup . ' 恢复。') .
                    '数据库结构可能已部分变更，请对照备份检查后再启动服务。';
                self::writeLog('migrate-failed', ['to' => $to, 'output' => mb_substr($mig['output'], 0, 2000)]);
                return $out;
            }
            $out['steps'][] = '数据库迁移完成';

            /* 7. 收尾 */
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            $out['ok'] = true;
            $out['message'] = '已更新到 v' . self::current() . '。如服务使用 PHP-FPM，建议重载进程以清理 OPcache。';
            self::writeLog('apply-ok', ['from' => $from, 'to' => $to, 'backup' => $backup, 'files' => $cp['files']]);
            return $out;
        } finally {
            self::unlock($lock);
            self::rrmdir($work);
            @unlink($zipPath);
            self::pruneBackups();
        }
    }

    /* ---------------- 网络 ---------------- */

    private static function requestHeaders(): array
    {
        $headers = [
            'User-Agent: AnglerSites-Updater/' . self::current(),
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        $token = trim((string) (Env::get('UPDATE_GITHUB_TOKEN') ?? ''));
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return $headers;
    }

    private static function httpGet(string $url, int $timeout = 15): array
    {
        $headers = self::requestHeaders();
        $ca = self::caBundle();
        $insecure = self::insecureTlsAllowed();
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => !$insecure,
                CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
            ]);
            if ($ca !== null) {
                curl_setopt($ch, CURLOPT_CAINFO, $ca);
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = (string) curl_error($ch);
            curl_close($ch);
            if ($body === false || $err !== '') {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => self::tlsHint($err !== '' ? $err : '网络请求失败')];
            }
            return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $body, 'error' => ''];
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'timeout' => $timeout,
                'follow_location' => 1,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => !$insecure,
                'verify_peer_name' => !$insecure,
                'cafile' => $ca ?? '',
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }
        if ($body === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => '网络请求失败（可能需要开启 allow_url_fopen 或配置代理）'];
        }
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $body, 'error' => ''];
    }

    /** CA 证书束：优先 UPDATE_CA_BUNDLE，其次 php.ini，再次 data/cacert.pem */
    private static function caBundle(): ?string
    {
        $cands = [
            trim((string) (Env::get('UPDATE_CA_BUNDLE') ?? '')),
            (string) ini_get('curl.cainfo'),
            (string) ini_get('openssl.cafile'),
            self::dataDir() . '/cacert.pem',
        ];
        foreach ($cands as $p) {
            if ($p !== '' && is_file($p) && is_readable($p)) {
                return $p;
            }
        }
        return null;
    }

    /** 显式放弃证书校验的开关（仅内网自签/无 CA 环境应急，默认关闭） */
    private static function insecureTlsAllowed(): bool
    {
        return strtolower(trim((string) (Env::get('UPDATE_SSL_INSECURE') ?? ''))) === 'true';
    }

    /** 把 TLS 报错翻成人话，直接告诉运维怎么修 */
    private static function tlsHint(string $err): string
    {
        if (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false) {
            return '网络不可达：' . $err
                . '（服务器缺少 CA 证书。可下载 https://curl.se/ca/cacert.pem 放到 data/cacert.pem，'
                . '或在 .env 用 UPDATE_CA_BUNDLE=/路径/cacert.pem 指定；内网无 CA 时才考虑 UPDATE_SSL_INSECURE=true）';
        }
        return $err;
    }


    private static function download(string $url, string $dest): array
    {
        @mkdir(dirname($dest), 0775, true);
        $headers = self::requestHeaders();
        $ca = self::caBundle();
        $insecure = self::insecureTlsAllowed();

        if (function_exists('curl_init')) {
            $fp = @fopen($dest, 'wb');
            if (!$fp) {
                return ['ok' => false, 'error' => '无法写入临时文件'];
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => !$insecure,
                CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
            ]);
            if ($ca !== null) {
                curl_setopt($ch, CURLOPT_CAINFO, $ca);
            }
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = (string) curl_error($ch);
            curl_close($ch);
            fclose($fp);
            if ($ok === false || $status < 200 || $status >= 300) {
                @unlink($dest);
                return ['ok' => false, 'error' => self::tlsHint($err !== '' ? $err : ('HTTP ' . $status))];
            }
            return ['ok' => true, 'error' => ''];
        }

        $in = @fopen($url, 'rb', false, stream_context_create([
            'http' => [
                'timeout' => 300,
                'follow_location' => 1,
                'header' => implode("\r\n", $headers),
            ],
            'ssl' => [
                'verify_peer' => !$insecure,
                'verify_peer_name' => !$insecure,
                'cafile' => $ca ?? '',
            ],
        ]));
        if (!$in) {
            return ['ok' => false, 'error' => '下载失败（网络不可达或受 allow_url_fopen 限制）'];
        }
        $outFp = @fopen($dest, 'wb');
        if (!$outFp) {
            fclose($in);
            return ['ok' => false, 'error' => '无法写入临时文件'];
        }
        $bytes = stream_copy_to_stream($in, $outFp);
        fclose($in);
        fclose($outFp);
        if ($bytes === false) {
            @unlink($dest);
            return ['ok' => false, 'error' => '下载中断'];
        }
        return ['ok' => true, 'error' => ''];
    }

    private static function errorText(array $res): string
    {
        $status = (int) ($res['status'] ?? 0);
        if ($status === 404) {
            return '仓库暂未发布任何 Release（或仓库为私有），无法获取版本信息。';
        }
        if ($status === 403 || $status === 429) {
            return 'GitHub 接口限流（HTTP ' . $status . '），请稍后重试，或在 .env 配置 UPDATE_GITHUB_TOKEN 提高额度。';
        }
        if ($status === 0) {
            return '网络不可达：' . (string) ($res['error'] ?? '请求 GitHub 失败');
        }
        return 'GitHub 接口返回 HTTP ' . $status . (($res['error'] ?? '') !== '' ? '：' . $res['error'] : '');
    }

    /** 从校验文件里取出与安装包同名的 SHA256（找不到时退回文件中唯一的哈希） */
    private static function matchSha(string $text, string $fileName): string
    {
        $fallback = '';
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', $line, $m)) {
                $hash = strtolower($m[1]);
                $name = basename(str_replace('\\', '/', trim($m[2])));
                if ($name === $fileName) {
                    return $hash;
                }
                if ($fallback === '') {
                    $fallback = $hash;
                }
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64})$/', $line, $m) && $fallback === '') {
                $fallback = strtolower($m[1]);
            }
        }
        return $fallback;
    }

    /* ---------------- 文件与压缩 ---------------- */

    private static function unzip(string $zipPath, string $dest): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return false;
        }
        @mkdir($dest, 0775, true);
        $ok = true;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
                continue;
            }
            if (!$zip->extractTo($dest, $name)) {
                $ok = false;
            }
        }
        $zip->close();
        return $ok;
    }

    /** 安装包若只有一个顶层目录（如 anglersites-1.0.1/），把其内容提到根，兼容两种打包布局 */
    private static function flattenSingleDir(string $dir): void
    {
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        $items = array_values(array_filter($items, static fn($v) => $v !== '.' && $v !== '..'));
        if (count($items) !== 1) {
            return;
        }
        $inner = $dir . '/' . $items[0];
        if (!is_dir($inner) || is_file($inner . '/VERSION') === false && !is_dir($inner . '/app')) {
            return;
        }
        foreach (array_diff((array) @scandir($inner), ['.', '..']) as $child) {
            @rename($inner . '/' . $child, $dir . '/' . $child);
        }
        @rmdir($inner);
    }

    /** 把目录打包成 zip（跳过受保护条目与 .git） */
    private static function zipTree(string $root, string $zipPath): array
    {
        @mkdir(dirname($zipPath), 0775, true);
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return ['ok' => false, 'error' => '无法创建备份包', 'files' => 0];
        }
        $root = rtrim($root, '/\\');
        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            $path = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($path, strlen(str_replace('\\', '/', $root))), '/');
            if ($rel === '') {
                continue;
            }
            $top = explode('/', $rel)[0];
            if (in_array($top, self::PROTECTED, true)) {
                continue;
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
                continue;
            }
            if ($zip->addFile($path, $rel)) {
                $count++;
            }
        }
        $zip->close();
        return ['ok' => true, 'error' => '', 'files' => $count];
    }

    /** 覆盖式复制：根层受保护条目（.env / data / backups 等）一律跳过；skipTargets 里的目标目录自动跳过 */
    private static function copyTree(string $src, string $dst, array $skipTargets = []): array
    {
        $files = 0;
        $skipped = 0;
        $error = '';
        $skipSet = [];
        foreach ($skipTargets as $t) {
            $skipSet[rtrim(str_replace('\\', '/', $t), '/')] = true;
        }
        $isSkip = static function (string $p) use ($skipSet): bool {
            return isset($skipSet[rtrim(str_replace('\\', '/', $p), '/')]);
        };
        $walk = static function (string $from, string $to, int $depth) use (&$walk, &$files, &$skipped, &$error, $isSkip): void {
            if ($error !== '') {
                return;
            }
            if ($isSkip($to)) {
                $skipped++;
                return;
            }
            $items = @scandir($from);
            if ($items === false) {
                $error = "无法读取目录：" . $from;
                return;
            }
            if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to)) {
                // 目标目录不可写（挂载只读/属主不符）：非根层则跳过子树，根层则报错
                if ($depth > 0) {
                    $skipped++;
                    return;
                }
                $error = "无法创建目录：" . $to;
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                if ($depth === 0 && in_array($item, self::PROTECTED, true)) {
                    continue;
                }
                $s = $from . '/' . $item;
                $d = $to . '/' . $item;
                if (is_dir($s)) {
                    $walk($s, $d, $depth + 1);
                    continue;
                }
                [$ok, $err] = self::copyFileAtomic($s, $d);
                if (!$ok) {
                    // 单文件不可写（只读挂载）：记录并跳过，而非整体失败
                    $skipped++;
                    continue;
                }
                $files++;
            }
        };
        $walk(rtrim($src, '/\\'), rtrim($dst, '/\\'), 0);
        return ['ok' => $error === '', 'error' => $error, 'files' => $files, 'skipped' => $skipped];
    }

    /**
     * 覆盖前预检：确认每个待写目标所在目录可写。
     * rename 只需要目录可写（文件本身只读也能替换），所以在预检里看目录，而不是逐个文件。
     * 一次性列出全部阻塞项，避免「复制到一半才发现没权限」。
     *
     * @return array{ok:bool,blocked:array<int,string>,total:int}
     */
    private static function preflight(string $work): array
    {
        $root = rtrim(self::root(), '/\\');
        $blocked = [];
        $walk = static function (string $from, string $rel, int $depth) use (&$walk, &$blocked, $root): void {
            $items = @scandir($from);
            if ($items === false) {
                $blocked[] = '无法读取：' . $from;
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                if ($depth === 0 && in_array($item, self::PROTECTED, true)) {
                    continue;
                }
                $s = $from . '/' . $item;
                $r = $rel === '' ? $item : $rel . '/' . $item;
                if (is_dir($s)) {
                    $walk($s, $r, $depth + 1);
                    continue;
                }
                $target = $root . '/' . $r;
                if (is_dir($target)) {
                    $blocked[] = '目标同名目录冲突：' . $target;
                    continue;
                }
                $dir = dirname($target);
                $anchor = is_dir($dir) ? $dir : self::nearestExistingDir($dir);
                if ($anchor === '' || !is_writable($anchor)) {
                    $blocked[] = '目录不可写：' . ($anchor !== '' ? $anchor : $dir);
                }
            }
        };
        $walk(rtrim($work, '/\\'), '', 0);
        $blocked = array_values(array_unique($blocked));
        return ['ok' => $blocked === [], 'blocked' => $blocked, 'total' => count($blocked)];
    }

    /** 运行必需的程序目录前缀：这些不可写才算「致命」，其余（开发目录/挂载）可跳过 */
    private const RUNTIME_PREFIXES = ['app/', 'bin/', 'public/', 'views/', 'migrations/'];

    /** 一条 preflight 阻塞项里真正不可写的目录路径（剥掉「目录不可写：」等前缀） */
    private static function blockPath(string $block): string
    {
        foreach (['目录不可写：', '目标同名目录冲突：', '无法读取：'] as $p) {
            if (str_starts_with($block, $p)) {
                return substr($block, strlen($p));
            }
        }
        return $block;
    }

    /** 阻塞目录是否属于「可跳过」：落在运行必需目录（app/bin/public/views/migrations）下为致命，其余可跳过 */
    private static function isSkippableBlock(string $block): bool
    {
        $p = str_replace('\\', '/', self::blockPath($block));
        $root = rtrim(self::root(), '/\\');
        foreach (self::RUNTIME_PREFIXES as $pre) {
            if (str_starts_with($p, $root . '/' . $pre) || $p === $root) {
                return false;
            }
        }
        return true;
    }

    /** 向上找最近一个已存在的目录（目标目录尚不存在时，用最近祖先判断可写性） */
    private static function nearestExistingDir(string $dir): string
    {
        $cur = $dir;
        while ($cur !== '' && $cur !== '.' && $cur !== '/' && $cur !== '\\') {
            if (is_dir($cur)) {
                return $cur;
            }
            $parent = dirname($cur);
            if ($parent === $cur) {
                break;
            }
            $cur = $parent;
        }
        return '';
    }

    /**
     * 原子写入：先写同目录临时文件，再 rename 覆盖。
     * rename 只要求目录可写，因此「文件只读、目录可写」也能成功替换（Linux）。
     * Windows 上覆盖已存在文件可能失败，退回「删后改名」，再退回直接 copy。
     *
     * @return array{0:bool,1:string}
     */
    private static function copyFileAtomic(string $src, string $dst): array
    {
        $dir = dirname($dst);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return [false, '无法创建目录：' . $dir];
        }
        $tmp = $dir . '/.' . basename($dst) . '.new-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!@copy($src, $tmp)) {
            $e = error_get_last();
            @unlink($tmp);
            return [false, '写入临时文件失败：' . $tmp . self::errSuffix($e)];
        }
        if (@rename($tmp, $dst)) {
            return [true, ''];
        }
        if (is_file($dst) && @unlink($dst) && @rename($tmp, $dst)) {
            return [true, ''];
        }
        if (@copy($tmp, $dst)) {
            @unlink($tmp);
            return [true, ''];
        }
        $e = error_get_last();
        @unlink($tmp);
        return [false, '覆盖失败：' . $dst . self::errSuffix($e)];
    }

    /** 把 error_get_last() 拼进错误信息，避免 @ 吞掉真实原因 */
    private static function errSuffix(?array $e): string
    {
        if (!is_array($e) || empty($e['message'])) {
            return '';
        }
        return '（' . $e['message'] . '）';
    }

    private static function restore(string $backupZip): bool
    {
        if (!is_file($backupZip)) {
            return false;
        }
        $stage = self::tempDir() . '/rollback-' . date('Ymd-His');
        if (!self::unzip($backupZip, $stage)) {
            return false;
        }
        $cp = self::copyTree($stage, self::root());
        self::rrmdir($stage);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return $cp['ok'];
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::rrmdir($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($dir);
    }

    private static function pruneBackups(): void
    {
        // 仅清理本实例的备份（APP_ID 前缀匹配），不误删其它实例
        $id = Env::appId();
        $pattern = $id !== '' ? "code-{$id}-*.zip" : 'code-*.zip';
        $files = glob(self::backupDir() . '/' . $pattern) ?: [];
        if (count($files) <= self::KEEP_BACKUPS) {
            return;
        }
        sort($files);
        foreach (array_slice($files, 0, count($files) - self::KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
    }

    /* ---------------- 迁移与日志 ---------------- */

    private static function migrate(): array
    {
        $script = self::root() . '/bin/migrate.php';
        if (!is_file($script)) {
            return ['ok' => false, 'output' => '未找到 bin/migrate.php'];
        }
        // CLI 解析：PHP_BINARY 在 php-fpm 进程里指向 php-fpm8.4（不接受脚本参数），
        // 必须解析出真正的 CLI 二进制（php），否则迁移以 FPM 用法报错。
        $php = self::cliPhp();
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script);
        $lines = [];
        $code = 0;
        @exec($cmd . ' 2>&1', $lines, $code);
        return ['ok' => $code === 0, 'output' => implode("\n", $lines)];
    }

    /** 解析 CLI php 二进制：PHP_BINARY 非 fpm 时直接用；否则从 PATH 找 php */
    private static function cliPhp(): string
    {
        $bin = PHP_BINARY !== '' ? PHP_BINARY : '';
        if ($bin !== '' && preg_match('#php-fpm#i', $bin) !== 1 && is_executable($bin)) {
            return $bin;
        }
        foreach (['php', '/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $found = trim((string) shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
            if ($found !== '' && is_executable($found)) {
                return $found;
            }
        }
        return $bin !== '' ? $bin : 'php';
    }

    private static function lock()
    {
        $dir = self::tempDir();
        @mkdir($dir, 0775, true);
        $fp = @fopen($dir . '/update.lock', 'c');
        if (!$fp) {
            return null;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return null;
        }
        ftruncate($fp, 0);
        fwrite($fp, (string) getmypid());
        return $fp;
    }

    private static function unlock($fp): void
    {
        if (is_resource($fp)) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private static function writeLog(string $event, array $ctx = []): void
    {
        $dir = self::logDir();
        @mkdir($dir, 0775, true);
        $line = json_encode([
            'at' => date('c'),
            'event' => $event,
            'from' => $ctx['from'] ?? null,
            'to' => $ctx['to'] ?? null,
            'backup' => $ctx['backup'] ?? null,
            'files' => $ctx['files'] ?? null,
            'error' => $ctx['error'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        @file_put_contents($dir . '/update.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function humanBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1073741824, 2) . ' GB';
    }
}

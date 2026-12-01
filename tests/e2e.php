<?php
/**
 * 端到端测试：注册建站 → 后台内容 → 发布 → PAT → REST → 媒体 → 域名 → 前台 → 统计 → 审计
 * 用法：php tests/e2e.php [baseUrl]
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$base = $argv[1] ?? 'http://127.0.0.1:8099';
$GLOBALS['base'] = $base;
$GLOBALS['cookies'] = [];
$pass = 0;
$fail = 0;
$failures = [];
$GLOBALS['state'] = [];

function jar(): array
{
    return $GLOBALS['cookies'];
}

function jarSet(string $raw): void
{
    $first = explode(';', $raw)[0];
    if (!str_contains($first, '=')) {
        return;
    }
    [$k, $v] = explode('=', $first, 2);
    $k = trim($k);
    $v = trim($v);
    if ($v === '' || $v === 'deleted') {
        unset($GLOBALS['cookies'][$k]);
        return;
    }
    $GLOBALS['cookies'][$k] = $v;
}

function http(string $method, string $path, array $opt = []): array
{
    $base = $GLOBALS['base'];
    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $lines = [];
    $cookies = [];
    foreach (jar() as $k => $v) {
        $cookies[] = $k . '=' . $v;
    }
    if ($cookies) {
        $lines[] = 'Cookie: ' . implode('; ', $cookies);
    }
    if (!empty($opt['host'])) {
        $lines[] = 'Host: ' . $opt['host'];
    }
    foreach (($opt['headers'] ?? []) as $k => $v) {
        $lines[] = is_int($k) ? (string) $v : $k . ': ' . $v;
    }

    $body = '';
    if (array_key_exists('json', $opt)) {
        $body = json_encode($opt['json'], JSON_UNESCAPED_UNICODE);
        $lines[] = 'Content-Type: application/json';
    } elseif (array_key_exists('form', $opt)) {
        $body = http_build_query($opt['form']);
        $lines[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif (array_key_exists('raw', $opt)) {
        $body = $opt['raw'];
    }

    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $lines),
        'content' => $body,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ]]);
    $respBody = @file_get_contents($url, false, $ctx);
    $status = 0;
    $outHeaders = [];
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\d\.\d (\d{3})#', $h, $m)) {
            $status = (int) $m[1];
            $outHeaders = [];
            continue;
        }
        if (str_contains($h, ':')) {
            [$k, $v] = explode(':', $h, 2);
            $outHeaders[strtolower(trim($k))] = trim($v);
        }
    }
    if (isset($outHeaders['set-cookie'])) {
        jarSet($outHeaders['set-cookie']);
    }
    return ['status' => $status, 'headers' => $outHeaders, 'body' => (string) $respBody];
}

function isRedirect(array $r): bool
{
    return in_array($r['status'], [301, 302, 303, 307], true);
}

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  " . $name . "\n";
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' :: ' . $detail : '');
    echo "  FAIL  " . $name . ($detail !== '' ? '  << ' . $detail : '') . "\n";
}

function csrfOf(string $html): string
{
    if (preg_match('#name="_csrf" value="([^"]+)"#', $html, $m)) {
        return $m[1];
    }
    if (preg_match('#name="csrf-token" content="([^"]+)"#', $html, $m)) {
        return $m[1];
    }
    return '';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');
    }
    return $pdo;
}

$stamp = date('His');
$email = 'e2e' . $stamp . '@example.com';
$password = 'a-long-passphrase-for-e2e-2026';
$siteName = 'E2E 测试站点 ' . $stamp;
$origin = ['Origin: ' . $base];

echo "== 0. 测试前清理（限流计数） ==\n";
try {
    $n = db()->exec("DELETE FROM rate_limits WHERE bucket LIKE 'register:%' OR bucket LIKE 'login:%'");
    echo "  清理限流行数: " . (int) $n . "\n";
} catch (Throwable $e) {
    echo "  清理跳过: " . $e->getMessage() . "\n";
}

echo "== 1. 基础可用性 ==\n";
$r = http('GET', '/healthz');
ok('GET /healthz 200', $r['status'] === 200, 'status=' . $r['status']);
ok('healthz 返回 ok', str_contains($r['body'], '"ok":true'), $r['body']);

$r = http('GET', '/assets/app.css');
ok('静态资源 /assets/app.css 200', $r['status'] === 200, 'status=' . $r['status']);

$r = http('GET', '/register');
ok('GET /register 200', $r['status'] === 200, 'status=' . $r['status']);
ok('注册页含站点名字段', str_contains($r['body'], 'name="site_name"'));
ok('注册页无 PHP 报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Warning:'));

echo "== 2. 注册建站（一次性建出站点） ==\n";
$r = http('POST', '/register', [
    'form' => ['email' => $email, 'password' => $password, 'site_name' => $siteName, 'invite_code' => ''],
    'headers' => $origin,
]);
ok('POST /register 302', isRedirect($r), 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));
$loc = $r['headers']['location'] ?? '';
ok('跳转到 /admin/s/{slug}', (bool) preg_match('#^/admin/s/[a-z0-9\-]+#', $loc), 'loc=' . $loc);
$slug = trim((string) preg_replace('#^/admin/s/#', '', $loc), '/');
$GLOBALS['state']['slug'] = $slug;
ok('已下发会话 cookie', isset(jar()['ac_session']));

$site = db()->query("SELECT s.*, m.role FROM sites s JOIN site_members m ON m.site_id = s.id WHERE s.slug = " . db()->quote($slug))->fetch(PDO::FETCH_ASSOC);
ok('库中生成站点记录', (bool) $site, 'slug=' . $slug);
ok('注册者即 owner', (($site['role'] ?? '') === 'owner'), 'role=' . ($site['role'] ?? ''));
$siteId = (string) ($site['id'] ?? '');
$GLOBALS['state']['site_id'] = $siteId;

$c = (int) db()->query("SELECT COUNT(*) FROM collections WHERE site_id = " . db()->quote($siteId))->fetchColumn();
ok('默认集合已建（posts/pages）', $c >= 2, 'collections=' . $c);

$r = http('POST', '/register', [
    'form' => ['email' => $email, 'password' => $password, 'site_name' => 'dup'],
    'headers' => $origin,
]);
ok('重复邮箱注册被拒（409/400 或回显错误）', in_array($r['status'], [200, 400, 409], true) && !str_contains($r['body'], 'Fatal error'), 'status=' . $r['status']);

echo "== 3. 后台骨架 ==\n";
$r = http('GET', '/admin/s/' . $slug);
ok('后台仪表盘 200', $r['status'] === 200, 'status=' . $r['status']);
ok('仪表盘无 PHP 报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Uncaught'));
$csrf = csrfOf($r['body']);
ok('页面下发 _csrf', $csrf !== '');
$GLOBALS['state']['csrf'] = $csrf;

foreach (['collections' => '集合', 'entries' => '内容', 'media' => '媒体库', 'analytics' => '访问统计', 'domains' => '域名', 'settings' => '设置', 'docs' => '使用文档'] as $p => $label) {
    $r = http('GET', '/admin/s/' . $slug . '/' . $p);
    ok('后台 ' . $p . ' 页 200', $r['status'] === 200, 'status=' . $r['status']);
    ok('后台 ' . $p . ' 页无报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Uncaught'));
}

$r = http('GET', '/admin/s/' . $slug . '/settings');
ok('设置页含版本与更新卡片', str_contains($r['body'], '系统版本与更新'), 'body 无该卡片');
ok('设置页展示当前版本', str_contains($r['body'], trim((string) @file_get_contents(__DIR__ . '/../VERSION'))), '未找到版本号');
ok('设置页含检查更新按钮', str_contains($r['body'], '检查更新'), '未找到按钮');
ok('设置页含覆盖风险提示', str_contains($r['body'], '覆盖'), '未找到风险提示');

$r = http('GET', '/admin/s/' . $slug . '/docs');
ok('文档页含对象存储章节', str_contains($r['body'], '对象存储'), '未找到对象存储章节');
ok('文档页列出版本更新章节', str_contains($r['body'], '版本升级与自动更新'), '未找到更新章节');
ok('文档页含自动安装默认关闭说明', str_contains($r['body'], 'UPDATE_AUTO_INSTALL'), '未找到自动安装开关说明');

echo "== 4. 后台写内容（PRG + CSRF） ==\n";
$post = ['collection' => 'posts', 'title' => 'E2E 第一篇：开工', 'slug' => 'e2e-first', 'excerpt' => '这是摘要', 'body_html' => '<p>正文第一段</p>'];
$r = http('POST', '/admin/s/' . $slug . '/entries/new', [
    'form' => $post + ['_csrf' => $csrf],
    'headers' => $origin,
]);
ok('新建条目 302', isRedirect($r), 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 200));

$entry = db()->query("SELECT * FROM entries WHERE site_id = " . db()->quote($siteId) . " ORDER BY created_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok('库中有条目', (bool) $entry, 'site=' . $siteId);
$GLOBALS['state']['entry_id'] = (string) ($entry['id'] ?? '');
ok('条目 slug = e2e-first', ($entry['slug'] ?? '') === 'e2e-first', 'slug=' . ($entry['slug'] ?? ''));
ok('条目初态 draft', ($entry['status'] ?? '') === 'draft', 'status=' . ($entry['status'] ?? ''));

$r = http('POST', '/admin/s/' . $slug . '/entries/new', [
    'form' => ['_csrf' => 'bad-token', 'collection' => 'posts', 'title' => 'CSRF 测试'],
    'headers' => $origin,
]);
ok('CSRF 错误被拒（403）', $r['status'] === 403, 'status=' . $r['status']);

$entryId = $GLOBALS['state']['entry_id'];
$r = http('POST', '/admin/s/' . $slug . '/entries/' . $entryId . '/publish', [
    'form' => ['_csrf' => $csrf],
    'headers' => $origin,
]);
ok('发布条目 302', isRedirect($r), 'status=' . $r['status']);
$status = (string) db()->query("SELECT status FROM entries WHERE id = " . db()->quote($entryId))->fetchColumn();
ok('条目状态 published', $status === 'published', 'status=' . $status);

echo "== 5. PAT 与 REST v1 ==\n";
$r = http('POST', '/admin/s/' . $slug . '/settings/tokens', [
    'form' => ['_csrf' => $csrf, 'name' => 'E2E Token', 'scopes' => ['content:read', 'content:write', 'media:read', 'media:write', 'site:read', 'domain:write', 'analytics:read']],
    'headers' => $origin,
]);
ok('创建 PAT 302', isRedirect($r), 'status=' . $r['status']);
$tl = (string) ($r['headers']['location'] ?? '');
ok('令牌明文仅回显一次', str_contains($tl, 'token='), 'loc=' . $tl);
parse_str((string) parse_url($tl, PHP_URL_QUERY), $q);
$pat = (string) ($q['token'] ?? '');
$GLOBALS['state']['pat'] = $pat;
ok('拿到 PAT', $pat !== '');

$auth = ['Authorization: Bearer ' . $pat];
$r = http('GET', '/api/v1/whoami', ['headers' => $auth]);
ok('GET /api/v1/whoami 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));
$me = json_decode($r['body'], true) ?: [];
ok('whoami 站点 slug 正确', (($me['site']['slug'] ?? '') === $slug), json_encode($me['site'] ?? null, JSON_UNESCAPED_UNICODE));

$r = http('GET', '/api/v1/whoami');
ok('无 token 访问 401', $r['status'] === 401, 'status=' . $r['status']);
$r2 = json_decode($r['body'], true) ?: [];
ok('错误体含 code/request_id', isset($r2['code'], $r2['request_id']), $r['body']);

$r = http('GET', '/api/v1/site', ['headers' => $auth]);
ok('GET /api/v1/site 200', $r['status'] === 200, 'status=' . $r['status']);
$sd = json_decode($r['body'], true) ?: [];
ok('返回集合列表', count($sd['collections'] ?? []) >= 2, 'n=' . count($sd['collections'] ?? []));

$r = http('GET', '/api/v1/entries?collection=posts', ['headers' => $auth]);
ok('GET /api/v1/entries 200', $r['status'] === 200, 'status=' . $r['status']);
$list = json_decode($r['body'], true) ?: [];
ok('列表含已建条目', ($list['total'] ?? 0) >= 1, 'total=' . ($list['total'] ?? 0));

$r = http('POST', '/api/v1/entries', [
    'json' => ['collection' => 'posts', 'data' => ['title' => 'API 建的稿', 'body_html' => '<p>来自智能体</p>'], 'status' => 'draft'],
    'headers' => $auth,
]);
ok('POST /api/v1/entries 201', $r['status'] === 201, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));
$created = json_decode($r['body'], true) ?: [];
$apiEntryId = (string) ($created['entry']['id'] ?? '');
$rev = (int) ($created['entry']['rev'] ?? 0);
ok('API 建的条目有 id/rev', $apiEntryId !== '' && $rev >= 1, 'id=' . $apiEntryId . ' rev=' . $rev);

$r = http('PATCH', '/api/v1/entries/' . $apiEntryId, [
    'json' => ['data' => ['title' => 'API 改过的标题'], 'rev' => $rev],
    'headers' => $auth,
]);
ok('PATCH 带 rev 成功 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));

$r = http('PATCH', '/api/v1/entries/' . $apiEntryId, [
    'json' => ['data' => ['title' => '并发覆盖'], 'rev' => $rev],
    'headers' => $auth,
]);
ok('旧 rev 触发 409 乐观锁', $r['status'] === 409, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));

$r = http('POST', '/api/v1/entries/' . $apiEntryId . '/publish', ['json' => [], 'headers' => $auth]);
ok('API 发布条目 200', $r['status'] === 200, 'status=' . $r['status']);

echo "== 6. 媒体三段式上传（proxy 模式） ==\n";
$bytes = "hello-media-e2e\n";
$sha = hash('sha256', $bytes);
$r = http('POST', '/api/v1/media/begin', [
    'json' => ['filename' => 'note.txt', 'mime' => 'text/plain', 'size' => strlen($bytes), 'sha256' => $sha],
    'headers' => $auth,
]);
ok('media/begin 201', $r['status'] === 201, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 240));
$mb = json_decode($r['body'], true) ?: [];
$mediaId = (string) ($mb['media']['id'] ?? '');
ok('返回 media.id', $mediaId !== '');
ok('local 模式走 proxy', (($mb['upload']['mode'] ?? '') === 'proxy'), json_encode($mb['upload'] ?? null, JSON_UNESCAPED_UNICODE));

$r = http('POST', '/api/media/' . $mediaId . '/chunk', [
    'raw' => $bytes,
    'headers' => array_merge($auth, ['X-Chunk-Offset: 0', 'Content-Type: application/octet-stream']),
]);
ok('分片写入 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));

$r = http('POST', '/api/v1/media/' . $mediaId . '/complete', ['json' => ['sha256' => $sha], 'headers' => $auth]);
ok('media/complete 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 240));
$mc = json_decode($r['body'], true) ?: [];
ok('完成后 status=ready', (($mc['status'] ?? '') === 'ready'), 'status=' . ($mc['status'] ?? ''));

$r = http('GET', '/media/' . $mediaId);
ok('GET /media/{id} 200', $r['status'] === 200, 'status=' . $r['status']);
ok('读出字节一致', $r['body'] === $bytes, 'len=' . strlen($r['body']));
ok('响应不暴露存储地址', !str_contains(strtolower($r['body']), 's3') && !isset($r['headers']['x-amz-request-id']));

$r = http('GET', '/api/v1/media', ['headers' => $auth]);
ok('媒体列表 200', $r['status'] === 200, 'status=' . $r['status']);
ok('列表含刚上传文件', str_contains($r['body'], 'note.txt'));

$r = http('POST', '/api/v1/media/begin', [
    'json' => ['filename' => 'note-dup.txt', 'mime' => 'text/plain', 'size' => strlen($bytes), 'sha256' => $sha],
    'headers' => $auth,
]);
$dup = json_decode($r['body'], true) ?: [];
ok('相同 sha256 走秒传复用', ($dup['reused'] ?? false) === true, json_encode($dup['reused'] ?? null));

echo "== 7. 域名绑定 ==\n";
$host = 'e2e' . $stamp . '.test';
$r = http('POST', '/admin/s/' . $slug . '/domains', [
    'form' => ['_csrf' => $csrf, 'hostname' => $host, 'role' => 'alias'],
    'headers' => $origin,
]);
ok('添加域名重定向', isRedirect($r), 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 200));
$dom = db()->query("SELECT * FROM domains WHERE hostname = " . db()->quote($host))->fetch(PDO::FETCH_ASSOC);
ok('库中有域名记录', (bool) $dom, 'host=' . $host);
$domainId = (string) ($dom['id'] ?? '');
ok('域名初态 pending', (($dom['cf_status'] ?? '') === 'pending'), 'cf=' . ($dom['cf_status'] ?? ''));

$r = http('POST', '/admin/s/' . $slug . '/domains/' . $domainId . '/primary', [
    'form' => ['_csrf' => $csrf],
    'headers' => $origin,
]);
ok('设为主域名重定向', isRedirect($r), 'status=' . $r['status']);
$isPrimary = (int) db()->query("SELECT is_primary FROM domains WHERE id = " . db()->quote($domainId))->fetchColumn();
ok('主域名标记为 1', $isPrimary === 1, 'is_primary=' . $isPrimary);

$r = http('POST', '/admin/s/' . $slug . '/domains', [
    'form' => ['_csrf' => $csrf, 'hostname' => 'bad host!!', 'role' => 'alias'],
    'headers' => $origin,
]);
ok('非法域名被拒 422', $r['status'] === 422, 'status=' . $r['status']);

$r = http('POST', '/admin/s/' . $slug . '/domains', [
    'form' => ['_csrf' => $csrf, 'hostname' => $host, 'role' => 'alias'],
    'headers' => $origin,
]);
ok('重复域名 409', $r['status'] === 409, 'status=' . $r['status']);

echo "== 8. 前台渲染（按 Host 定位站点） ==\n";
$r = http('GET', '/', ['host' => $host]);
ok('前台首页 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 200));
ok('首页出现站点名', str_contains($r['body'], $siteName), 'site=' . $siteName);
ok('首页出现已发布文章标题', str_contains($r['body'], 'E2E 第一篇'), '');
ok('首页无 PHP 报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Uncaught'));
ok('前台带安全头 nosniff', (($r['headers']['x-content-type-options'] ?? '') === 'nosniff'), json_encode($r['headers']));
ok('HTML 不暴露内部路径/密钥', !str_contains($r['body'], '.sqlite') && !str_contains($r['body'], 'APP_SECRET'));

$r = http('GET', '/post/e2e-first', ['host' => $host]);
ok('文章详情 200', $r['status'] === 200, 'status=' . $r['status']);
ok('详情含正文', str_contains($r['body'], '正文第一段'));

$r = http('GET', '/post/not-exist-post', ['host' => $host]);
ok('不存在的文章 404', $r['status'] === 404, 'status=' . $r['status']);

$r = http('GET', '/', ['host' => 'unbound-' . $stamp . '.test']);
ok('未绑定域名回落到落地页', $r['status'] === 200 && !str_contains($r['body'], $siteName), 'status=' . $r['status']);

$r = http('GET', '/preview/' . $slug . '/post/e2e-first');
ok('后台预览 200', $r['status'] === 200, 'status=' . $r['status']);
ok('预览内容可见', str_contains($r['body'], '正文第一段'));

// 代理 / VPN / CDN 回源场景：真实 Host 被改写时用透传头兜底
$r = http('GET', '/', ['host' => 'origin-internal.local', 'headers' => ['X-Forwarded-Host: ' . $host]]);
ok('X-Forwarded-Host 透传可定位站点', str_contains($r['body'], $siteName), 'x-forwarded-host');
$r = http('GET', '/', ['host' => 'origin-internal.local', 'headers' => ['Forwarded: for=10.0.0.9;host=' . $host . ';proto=https']]);
ok('Forwarded host= 可定位站点', str_contains($r['body'], $siteName), 'forwarded');
$r = http('GET', '/', ['host' => strtoupper($host) . ':8099']);
ok('Host 大写且带端口仍可定位', str_contains($r['body'], $siteName), 'host-upper-port');

echo "== 9. 埋点与统计 ==\n";
$r = http('POST', '/_e', ['host' => $host, 'json' => ['path' => '/', 'referrer' => 'https://example.com', 'ua' => 'e2e-agent']]);
ok('埋点上报 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 160));
$pv = (int) db()->query("SELECT COALESCE(SUM(pv),0) FROM analytics_daily WHERE site_id = " . db()->quote($siteId))->fetchColumn();
ok('统计表累计 pv >= 1', $pv >= 1, 'pv=' . $pv);

$r = http('GET', '/api/v1/analytics/summary?days=7', ['headers' => $auth]);
ok('统计接口 200', $r['status'] === 200, 'status=' . $r['status']);
$sum = json_decode($r['body'], true) ?: [];
ok('统计接口返回 pv/uv', isset($sum['summary']['pv'], $sum['summary']['uv']), mb_substr($r['body'], 0, 200));

$r = http('GET', '/admin/s/' . $slug . '/analytics');
ok('后台统计页 200', $r['status'] === 200, 'status=' . $r['status']);

echo "== 10. 审计日志 ==\n";
$r = http('GET', '/api/v1/logs/audit', ['headers' => $auth]);
ok('无 admin scope 读审计 403', $r['status'] === 403, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));

$r = http('POST', '/admin/s/' . $slug . '/settings/tokens', [
    'form' => ['_csrf' => $csrf, 'name' => 'E2E Admin Token', 'scopes' => ['admin']],
    'headers' => $origin,
]);
ok('创建 admin 令牌重定向', isRedirect($r), 'status=' . $r['status']);
parse_str((string) parse_url((string) ($r['headers']['location'] ?? ''), PHP_URL_QUERY), $q2);
$patAdmin = (string) ($q2['token'] ?? '');
ok('拿到 admin PAT', $patAdmin !== '');

$r = http('GET', '/api/v1/logs/audit?limit=50', ['headers' => ['Authorization: Bearer ' . $patAdmin]]);
ok('admin 令牌读审计 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));
$aud = json_decode($r['body'], true) ?: [];
$actions = array_column($aud['items'] ?? [], 'action');
ok('审计条目非空', count($actions) >= 3, 'n=' . count($actions));
foreach (['domain.add', 'entry.create', 'media.begin'] as $want) {
    ok('审计包含 ' . $want, in_array($want, $actions, true), implode(',', array_slice(array_values(array_unique($actions)), 0, 12)));
}

echo "== 11. scope 隔离与令牌吊销 ==\n";
$r = http('POST', '/admin/s/' . $slug . '/settings/tokens', [
    'form' => ['_csrf' => $csrf, 'name' => 'E2E Readonly Token', 'scopes' => ['content:read']],
    'headers' => $origin,
]);
parse_str((string) parse_url((string) ($r['headers']['location'] ?? ''), PHP_URL_QUERY), $q3);
$patRo = (string) ($q3['token'] ?? '');
ok('拿到只读 PAT', $patRo !== '');
$r = http('GET', '/api/v1/entries?collection=posts', ['headers' => ['Authorization: Bearer ' . $patRo]]);
ok('只读令牌可读 200', $r['status'] === 200, 'status=' . $r['status']);
$r = http('POST', '/api/v1/entries', [
    'json' => ['collection' => 'posts', 'data' => ['title' => '越权尝试']],
    'headers' => ['Authorization: Bearer ' . $patRo],
]);
ok('只读令牌写入 403', $r['status'] === 403, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));

$r = http('GET', '/api/v1/whoami', ['headers' => ['Authorization: Bearer ' . $patRo]]);
ok('只读令牌 whoami 200', $r['status'] === 200, 'status=' . $r['status']);
$roId = (string) (db()->query("SELECT id FROM api_tokens WHERE name = 'E2E Readonly Token' ORDER BY created_at DESC LIMIT 1")->fetchColumn() ?: '');
ok('库中能找到只读令牌', $roId !== '');
$r = http('POST', '/admin/s/' . $slug . '/settings/tokens/' . $roId . '/revoke', [
    'form' => ['_csrf' => $csrf],
    'headers' => $origin,
]);
ok('吊销令牌重定向', isRedirect($r), 'status=' . $r['status']);
$r = http('GET', '/api/v1/whoami', ['headers' => ['Authorization: Bearer ' . $patRo]]);
ok('吊销后 401', $r['status'] === 401, 'status=' . $r['status']);

echo "== 12. 会话登录 / 登出 ==\n";
$r = http('POST', '/logout', ['form' => ['_csrf' => $csrf], 'headers' => $origin]);
ok('登出重定向到 /login', isRedirect($r) && str_contains((string) ($r['headers']['location'] ?? ''), '/login'), 'loc=' . ($r['headers']['location'] ?? ''));
$r = http('GET', '/admin/s/' . $slug);
ok('登出后后台跳登录', isRedirect($r) && str_contains((string) ($r['headers']['location'] ?? ''), '/login'), 'status=' . $r['status'] . ' loc=' . ($r['headers']['location'] ?? ''));

$r = http('POST', '/login', ['form' => ['email' => $email, 'password' => $password], 'headers' => $origin]);
ok('重新登录重定向', isRedirect($r), 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 160));
$r = http('GET', '/admin/s/' . $slug);
ok('登录后后台可访问 200', $r['status'] === 200, 'status=' . $r['status']);

echo "== 13. SaaS 纳管：system/info 探测接口 ==\n";
$r = http('GET', '/api/v1/system/info');
ok('system/info 无令牌 401', $r['status'] === 401, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 160));
$r = http('GET', '/api/v1/system/info', ['headers' => ['Authorization: Bearer ' . $pat]]);
$errBody = json_decode($r['body'], true) ?: [];
ok(
    'system/info 非 admin 令牌 403',
    $r['status'] === 403 && ($errBody['code'] ?? '') === 'INSUFFICIENT_SCOPE',
    'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 160)
);

$r = http('GET', '/api/v1/system/info', ['headers' => ['Authorization: Bearer ' . $patAdmin]]);
$si = json_decode($r['body'], true) ?: [];
ok('system/info admin 令牌 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 200));
foreach ([
    'version', 'php_version', 'site_count', 'user_count', 'media_count',
    'media_bytes', 'db_size_bytes', 'disk_free_bytes', 'last_backup_at', 'health',
] as $field) {
    ok('system/info 含字段 ' . $field, array_key_exists($field, $si));
}
ok(
    'system/info health 含两项布尔',
    is_bool($si['health']['db_ok'] ?? null) && is_bool($si['health']['data_writable'] ?? null)
        && ($si['health']['db_ok'] ?? false) === true && ($si['health']['data_writable'] ?? false) === true,
    'health=' . json_encode($si['health'] ?? null, JSON_UNESCAPED_UNICODE)
);
$versionFile = trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION'));
ok('system/info version 与 VERSION 一致', ($si['version'] ?? '') === $versionFile, 'api=' . ($si['version'] ?? '') . ' file=' . $versionFile);
ok('system/info php_version 可用', is_string($si['php_version'] ?? null) && version_compare((string) $si['php_version'], '8.0.0', '>='), 'php=' . ($si['php_version'] ?? ''));
ok('system/info site_count ≥ 1', (int) ($si['site_count'] ?? 0) >= 1, 'site_count=' . ($si['site_count'] ?? 'null'));
ok('system/info user_count ≥ 1', (int) ($si['user_count'] ?? 0) >= 1, 'user_count=' . ($si['user_count'] ?? 'null'));
$readyMedia = (int) db()->query("SELECT COUNT(*) FROM media WHERE status = 'ready'")->fetchColumn();
$readyBytes = (int) db()->query("SELECT COALESCE(SUM(size), 0) FROM media WHERE status = 'ready'")->fetchColumn();
ok('system/info media_count 与库一致', (int) ($si['media_count'] ?? -1) === $readyMedia, 'api=' . ($si['media_count'] ?? 'null') . ' db=' . $readyMedia);
ok('system/info media_bytes 与库一致', (int) ($si['media_bytes'] ?? -1) === $readyBytes, 'api=' . ($si['media_bytes'] ?? 'null') . ' db=' . $readyBytes);
ok('system/info db_size_bytes > 0', (int) ($si['db_size_bytes'] ?? 0) > 0, 'db_size_bytes=' . ($si['db_size_bytes'] ?? 'null'));
ok('system/info disk_free_bytes > 0', (int) ($si['disk_free_bytes'] ?? 0) > 0, 'disk_free_bytes=' . ($si['disk_free_bytes'] ?? 'null'));
ok(
    'system/info last_backup_at 为 null 或 ISO 时间',
    $si['last_backup_at'] === null || (is_string($si['last_backup_at']) && strtotime((string) $si['last_backup_at']) !== false),
    'last_backup_at=' . json_encode($si['last_backup_at'], JSON_UNESCAPED_UNICODE)
);
$r = http('GET', '/api/v1/system/info', ['headers' => ['Authorization: Bearer ' . $patAdmin]]);
ok(
    'system/info 只读无副作用（连查两次结果稳定）',
    $r['status'] === 200 && (int) (json_decode($r['body'], true)['site_count'] ?? -1) === (int) ($si['site_count'] ?? -2),
    'status=' . $r['status']
);

echo "== 14. SaaS 纳管：bin/backup.php 数据库一致性备份 ==\n";
$phpBin = PHP_BINARY !== '' ? PHP_BINARY : 'php';
$projectRoot = dirname(__DIR__);
$backupDir = $projectRoot . '/backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0775, true);
}
$backupFile = $backupDir . '/db-e2e-' . $stamp . '-' . bin2hex(random_bytes(3)) . '.sqlite';

$runBackup = static function (string $args) use ($phpBin, $projectRoot): array {
    $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($projectRoot . '/bin/backup.php') . ' ' . $args . ' 2>&1';
    $lines = [];
    $code = 0;
    @exec($cmd, $lines, $code);
    return ['code' => $code, 'raw' => trim(implode("\n", $lines))];
};

$res = $runBackup('--out ' . escapeshellarg($backupFile) . ' --json');
$jb = json_decode($res['raw'], true) ?: [];
ok('backup 退出码 0', $res['code'] === 0, 'code=' . $res['code'] . ' out=' . mb_substr($res['raw'], 0, 200));
ok('backup 输出 ok=true', ($jb['ok'] ?? false) === true, 'raw=' . mb_substr($res['raw'], 0, 200));
ok('backup 输出 out 为请求的绝对路径', isset($jb['out']) && strcasecmp(str_replace('/', '\\', (string) $jb['out']), str_replace('/', '\\', $backupFile)) === 0, 'out=' . ($jb['out'] ?? 'null') . ' want=' . $backupFile);
ok('backup 输出 bytes 为整数', is_int($jb['bytes'] ?? null), 'bytes=' . json_encode($jb['bytes'] ?? null));
ok('backup 输出 duration_ms 为整数', is_int($jb['duration_ms'] ?? null), 'duration_ms=' . json_encode($jb['duration_ms'] ?? null));
ok('备份文件存在', is_file($backupFile), 'path=' . $backupFile);
clearstatcache(true, $backupFile);
$snapshotBytes = is_file($backupFile) ? (int) filesize($backupFile) : 0;
ok('备份文件非空', $snapshotBytes > 0, 'bytes=' . $snapshotBytes);
ok('备份 bytes 与实际文件大小一致', (int) ($jb['bytes'] ?? -1) === $snapshotBytes, 'json=' . ($jb['bytes'] ?? 'null') . ' file=' . $snapshotBytes);

$snapCheck = 'open-failed';
$snapTables = 0;
$snapSites = -1;
try {
    $snap = new PDO('sqlite:' . $backupFile);
    $snap->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $snapCheck = strtolower((string) $snap->query('PRAGMA integrity_check')->fetchColumn());
    $snapTables = (int) $snap->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
    $snapSites = (int) $snap->query('SELECT COUNT(*) FROM sites')->fetchColumn();
    $snap = null;
} catch (Throwable $e) {
    $snapCheck = 'error: ' . $e->getMessage();
}
ok('备份文件 integrity_check = ok', $snapCheck === 'ok', 'check=' . $snapCheck);
ok('备份文件含业务表（>10 张）', $snapTables > 10, 'tables=' . $snapTables);
$liveSites = (int) db()->query('SELECT COUNT(*) FROM sites')->fetchColumn();
ok('备份内容与源库一致（站点数相同）', $snapSites === $liveSites, 'snapshot=' . $snapSites . ' live=' . $liveSites);

$res = $runBackup('--json');
ok('backup 缺 --out 退出码 2', $res['code'] === 2, 'code=' . $res['code'] . ' raw=' . mb_substr($res['raw'], 0, 200));
$jbErr = json_decode($res['raw'], true) ?: [];
ok(
    'backup 缺 --out 返回 INVALID_ARGUMENT',
    ($jbErr['ok'] ?? null) === false && ($jbErr['code'] ?? '') === 'INVALID_ARGUMENT',
    'raw=' . mb_substr($res['raw'], 0, 200)
);

$r = http('GET', '/api/v1/system/info', ['headers' => ['Authorization: Bearer ' . $patAdmin]]);
$si2 = json_decode($r['body'], true) ?: [];
ok(
    '备份后 system/info last_backup_at 非空且为近期时间',
    is_string($si2['last_backup_at'] ?? null)
        && abs(time() - (int) strtotime((string) $si2['last_backup_at'])) < 180,
    'last_backup_at=' . json_encode($si2['last_backup_at'] ?? null, JSON_UNESCAPED_UNICODE)
);

echo "\n================ 结果 ================\n";
echo 'PASS: ' . $pass . '   FAIL: ' . $fail . "\n";
if ($fail > 0) {
    echo "失败项：\n";
    foreach ($failures as $f) {
        echo ' - ' . $f . "\n";
    }
}
echo 'slug=' . $slug . '  host=' . $host . '  siteId=' . $siteId . "\n";
exit($fail > 0 ? 1 : 0);

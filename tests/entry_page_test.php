<?php
/**
 * 专项测试：内容条目独立编辑页（整页为主，抽屉降级为片段）
 * 用法：php tests/entry_page_test.php [baseUrl]
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$base = $argv[1] ?? 'http://127.0.0.1:8100';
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
    foreach (($opt['headers'] ?? []) as $k => $v) {
        $lines[] = is_int($k) ? (string) $v : $k . ': ' . $v;
    }

    $body = '';
    if (array_key_exists('form', $opt)) {
        $body = http_build_query($opt['form']);
        $lines[] = 'Content-Type: application/x-www-form-urlencoded';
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
    return '';
}

/** 整页与片段的判定：整页必须带后台外壳，片段必须不带 */
function hasShell(string $html): bool
{
    return str_contains($html, '<!doctype') || str_contains($html, '<!DOCTYPE');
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

$stamp = date('His') . substr((string) mt_rand(100, 999), 0, 3);
$email = 'entrypage' . $stamp . '@example.com';
$password = 'a-long-passphrase-for-entry-page-2026';
$origin = ['Origin: ' . $base];

echo "== 0. 测试前清理（限流计数） ==\n";
try {
    $n = db()->exec("DELETE FROM rate_limits WHERE bucket LIKE 'register:%' OR bucket LIKE 'login:%'");
    echo "  清理限流行数: " . (int) $n . "\n";
} catch (Throwable $e) {
    echo "  清理跳过: " . $e->getMessage() . "\n";
}

echo "== 1. 注册建站 ==\n";
$r = http('POST', '/register', [
    'form' => ['email' => $email, 'password' => $password, 'site_name' => '编辑页测试站 ' . $stamp, 'invite_code' => ''],
    'headers' => $origin,
]);
ok('注册 302', isRedirect($r), 'status=' . $r['status'] . ' body=' . mb_substr($r['body'], 0, 160));
$loc = (string) ($r['headers']['location'] ?? '');
$slug = trim((string) preg_replace('#^/admin/s/#', '', $loc), '/');
ok('拿到站点 slug', $slug !== '', 'loc=' . $loc);

$r = http('GET', '/admin/s/' . $slug);
ok('仪表盘 200', $r['status'] === 200, 'status=' . $r['status']);
$csrf = csrfOf($r['body']);
ok('拿到 _csrf', $csrf !== '');

echo "== 2. 列表页入口形态 ==\n";
$r = http('GET', '/admin/s/' . $slug . '/entries?collection=posts');
ok('列表页 200', $r['status'] === 200, 'status=' . $r['status']);
$listHtml = $r['body'];
ok('主入口「新建文章」指向整页（href 不带 partial）', (bool) preg_match('#<a class="btn btn-primary" href="[^"]*/entries/new\?collection=posts">新建文章</a>#', $listHtml), '未匹配到主入口');
ok('保留「快速新建」抽屉入口', str_contains($listHtml, '快速新建') && str_contains($listHtml, 'data-drawer'));
ok('标题链接不再绑定抽屉', !preg_match('#<a href="[^"]*/entries/[^"]*"\s+data-drawer#', $listHtml));
ok('快速编辑入口已移除', !str_contains($listHtml, '快速编辑'));


$rPosts = http('GET', '/admin/s/' . $slug . '/posts');
ok('独立 /posts 入口 200 且为文章列表', $rPosts['status'] === 200 && str_contains($rPosts['body'], '搜索文章…'));
$rPages = http('GET', '/admin/s/' . $slug . '/pages');
ok('独立 /pages 入口 200 且为页面列表', $rPages['status'] === 200 && str_contains($rPages['body'], '搜索页面…'));
$rTree = http('GET', '/admin/s/' . $slug . '/pages?tree=1');
ok('页面层级视图 200 且搜索表单保留 tree=1', $rTree['status'] === 200 && str_contains($rTree['body'], 'name="tree" value="1"'));
ok('侧边栏「文章」「页面」指向独立入口', str_contains($rPosts['body'], '/admin/s/' . $slug . '/posts') && str_contains($rPosts['body'], '/admin/s/' . $slug . '/pages'));

echo "== 3. 新建：整页 vs 片段 ==\n";
$newUrl = '/admin/s/' . $slug . '/entries/new?collection=posts';
$r = http('GET', $newUrl);
ok('新建默认整页 200', $r['status'] === 200, 'status=' . $r['status']);
ok('整页带后台外壳', hasShell($r['body']));
ok('整页无 PHP 报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Uncaught'));
ok('整页表单 id=entry-form', str_contains($r['body'], 'id="entry-form"'));
ok('整页不使用抽屉表单 id', !str_contains($r['body'], 'id="drawer-form"'));
ok('整页有页面头标题', str_contains($r['body'], '新建文章'));
ok('整页有返回列表', str_contains($r['body'], '返回列表'));

$r = http('GET', $newUrl, ['headers' => ['X-Partial: 1']]);
ok('X-Partial 请求返回片段 200', $r['status'] === 200, 'status=' . $r['status']);
ok('片段不带后台外壳', !hasShell($r['body']), 'body 头=' . mb_substr($r['body'], 0, 120));
ok('片段表单 id=drawer-form', str_contains($r['body'], 'id="drawer-form"'));

$r = http('GET', $newUrl . '&partial=1');
ok('?partial=1 也返回片段', $r['status'] === 200 && !hasShell($r['body']), 'status=' . $r['status']);

echo "== 4. 新建保存后跳到编辑页 ==\n";
$r = http('POST', '/admin/s/' . $slug . '/entries/new', [
    'form' => ['_csrf' => $csrf, 'collection' => 'posts', 'f_title' => '编辑页专项第一篇', 'f_slug' => 'entry-page-first', 'f_excerpt' => '摘要', 'f_body' => json_encode([['type' => 'paragraph', 'text' => '正文']], JSON_UNESCAPED_UNICODE)],
    'headers' => $origin,
]);
ok('新建 POST 303', $r['status'] === 303, 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 160));
$loc = (string) ($r['headers']['location'] ?? '');
ok('跳转目标是编辑页而非列表', (bool) preg_match('#/admin/s/' . preg_quote($slug, '#') . '/entries/[A-Za-z0-9]{6,}#', $loc), 'loc=' . $loc);
$lst = http('GET', '/admin/s/' . $slug . '/posts');
ok('行内次要操作收进「更多」菜单', str_contains($lst['body'], '更多 ▾') && str_contains($lst['body'], 'row-more-menu'));
ok('列表不再有「快速编辑」', !str_contains($lst['body'], '快速编辑'));
$entryId = '';
if (preg_match('#/admin/s/[^/]+/entries/([A-Za-z0-9]{6,})#', $loc, $m)) {
    $entryId = $m[1];
}
if ($entryId === '') {
    $entryId = (string) db()->query("SELECT id FROM entries WHERE site_id = (SELECT id FROM sites WHERE slug = " . db()->quote($slug) . ") ORDER BY created_at DESC LIMIT 1")->fetchColumn();
}
ok('拿到条目 ID', $entryId !== '', 'loc=' . $loc);

echo "== 5. 编辑页整页形态（默认块编辑器 / ?basic=1 基础表单） ==\n";
$editUrl = '/admin/s/' . $slug . '/entries/' . $entryId;
$r = http('GET', $editUrl);
ok('默认编辑页即 Elementor 块编辑器', $r['status'] === 200 && str_contains($r['body'], 'id="el-app"') && str_contains($r['body'], 'window.__ELEMENTOR') && str_contains($r['body'], '/assets/elementor.js') && str_contains($r['body'], '?basic=1'));
ok('默认块编辑器载入旧版正文（非空白画布）', str_contains($r['body'], '正文') && str_contains($r['body'], 'blk_legacy'), 'len=' . strlen($r['body']) . ' hasWen=' . (str_contains($r['body'], '正文') ? '1' : '0') . ' hasLegacy=' . (str_contains($r['body'], 'blk_legacy') ? '1' : '0') . ' snip=' . mb_substr(preg_replace('/\s+/', ' ', strip_tags($r['body'])), 0, 160));
$editUrl .= '?basic=1';
$r = http('GET', $editUrl);
ok('编辑页 200', $r['status'] === 200, 'status=' . $r['status'] . ' url=' . $editUrl . ' dbIds=' . implode(',', array_map('strval', db()->query("SELECT id FROM entries WHERE site_id = (SELECT id FROM sites WHERE slug = " . db()->quote($slug) . ")")->fetchAll(PDO::FETCH_COLUMN))) . ' body=' . mb_substr(strip_tags($r['body']), 0, 120));
ok('编辑页带外壳', hasShell($r['body']));
ok('编辑页无 PHP 报错', !str_contains($r['body'], 'Fatal error') && !str_contains($r['body'], 'Uncaught'));
ok('编辑页表单 id=entry-form', str_contains($r['body'], 'id="entry-form"'));
ok('编辑页不含抽屉表单 id', !str_contains($r['body'], 'id="drawer-form"'));
ok('编辑页右栏展示状态', str_contains($r['body'], '状态'));
ok('编辑页右栏展示修订号', str_contains($r['body'], '修订号'));
ok('编辑页右栏可改字段结构', str_contains($r['body'], '保存字段结构'));
ok('编辑页回显标题', str_contains($r['body'], '编辑页专项第一篇'));

$r = http('GET', $editUrl, ['headers' => ['X-Partial: 1']]);
ok('编辑页片段 200', $r['status'] === 200, 'status=' . $r['status']);
ok('编辑页片段不带外壳', !hasShell($r['body']));
ok('编辑页片段表单 id=drawer-form', str_contains($r['body'], 'id="drawer-form"'));
ok('片段内提供「打开完整编辑页」', str_contains($r['body'], '打开完整编辑页'));

echo "== 6. 更新保存后回到编辑页 ==\n";
$r = http('GET', $editUrl);
$csrf = csrfOf($r['body']);
$rev = 0;
if (preg_match('#name="_rev" value="(\d+)"#', $r['body'], $m)) {
    $rev = (int) $m[1];
}
ok('编辑页带 _rev', $rev >= 1, 'rev=' . $rev);

$r = http('POST', $editUrl, [
    'form' => ['_csrf' => $csrf, 'collection' => 'posts', '_rev' => (string) $rev, 'f_title' => '编辑页专项：改过标题', 'f_slug' => 'entry-page-first', 'f_excerpt' => '摘要2', 'f_body' => json_encode([['type' => 'paragraph', 'text' => '正文2']], JSON_UNESCAPED_UNICODE)],
    'headers' => $origin,
]);
ok('更新 POST 303', $r['status'] === 303, 'status=' . $r['status'] . ' body=' . mb_substr(strip_tags($r['body']), 0, 160));
$loc = (string) ($r['headers']['location'] ?? '');
ok('更新后跳回同一编辑页', str_contains($loc, '/entries/' . $entryId), 'loc=' . $loc);
ok('跳转带保存成功提示', str_contains($loc, 'ok='), 'loc=' . $loc);

$r = http('GET', $loc);
ok('保存后编辑页 200', $r['status'] === 200, 'status=' . $r['status']);
ok('保存后看到成功提示条', str_contains($r['body'], 'alert-ok'), 'body 无 alert-ok');
ok('保存后标题已更新', str_contains($r['body'], '改过标题'));

echo "== 7. 冲突时整页回显而非裸片段 ==\n";
$r = http('POST', $editUrl, [
    'form' => ['_csrf' => $csrf, 'collection' => 'posts', '_rev' => '9999', 'f_title' => '冲突提交', 'f_slug' => 'entry-page-first'],
    'headers' => $origin,
]);
ok('版本冲突返回 409', $r['status'] === 409, 'status=' . $r['status']);
ok('冲突响应是整页（可读）', hasShell($r['body']), 'body 头=' . mb_substr($r['body'], 0, 120));
ok('冲突页提示错误', str_contains($r['body'], 'alert-error'));

$r = http('POST', $editUrl, [
    'form' => ['_csrf' => $csrf, 'collection' => 'posts', '_rev' => '9999', 'f_title' => '冲突片段', 'f_slug' => 'entry-page-first', '_partial' => '1'],
    'headers' => $origin + [],
]);
ok('片段式冲突仍是 409', $r['status'] === 409, 'status=' . $r['status']);

echo "== 8. 匿名访问拦截 ==\n";
$saved = $GLOBALS['cookies'];
$GLOBALS['cookies'] = [];
$r = http('GET', $editUrl);
ok('匿名访问编辑页被重定向到登录', isRedirect($r) && str_contains((string) ($r['headers']['location'] ?? ''), 'login'), 'status=' . $r['status'] . ' loc=' . (string) ($r['headers']['location'] ?? ''));
$r = http('GET', $newUrl, ['headers' => ['X-Partial: 1']]);
ok('匿名访问片段也被拦（不泄露表单）', !hasShell($r['body']) && $r['status'] !== 200, 'status=' . $r['status']);
$GLOBALS['cookies'] = $saved;

echo "== 9. 清理测试站点 ==\n";
try {
    $sid = (string) db()->query("SELECT id FROM sites WHERE slug = " . db()->quote($slug))->fetchColumn();
    if ($sid !== '') {
        foreach (['entries', 'collections', 'media', 'site_domains', 'site_members', 'audit_logs', 'rate_limits'] as $tbl) {
            try {
                db()->exec("DELETE FROM " . $tbl . " WHERE site_id = " . db()->quote($sid));
            } catch (Throwable $e) {
                // 表结构差异忽略
            }
        }
        db()->exec("DELETE FROM sites WHERE id = " . db()->quote($sid));
        db()->exec("DELETE FROM users WHERE email = " . db()->quote($email));
        echo "  已清理站点 " . $sid . "\n";
    }
} catch (Throwable $e) {
    echo "  清理跳过: " . $e->getMessage() . "\n";
}

echo "\nPASS: " . $pass . "  FAIL: " . $fail . "\n";
if ($fail > 0) {
    echo "-- 失败明细 --\n";
    foreach ($failures as $f) {
        echo "  * " . $f . "\n";
    }
    exit(1);
}
exit(0);

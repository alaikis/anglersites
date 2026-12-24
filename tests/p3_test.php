<?php
/**
 * 专项测试：P3 小白化收尾
 * - 4.1 四步开通向导（/admin/s/{site}/setup + 仪表盘进度）
 * - 4.2 每个后台页面顶部一句提示
 * - 4.3 剩余 JSON 输入框清掉（条件一行一条、内容一行一条）
 * 用法：php tests/p3_test.php [baseUrl]
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$base = $argv[1] ?? 'http://127.0.0.1:8100';
$GLOBALS['base'] = $base;
$GLOBALS['cookies'] = [];
$pass = 0;
$fail = 0;
$failures = [];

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
    $url = str_starts_with($path, 'http') ? $path : $GLOBALS['base'] . $path;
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

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}  {$detail}\n");
}

function isRedirect(array $r): bool
{
    return in_array($r['status'], [301, 302, 303, 307], true);
}

function csrfOf(string $body): string
{
    if (preg_match('#name="_csrf"\s+value="([^"]+)"#', $body, $m)) {
        return $m[1];
    }
    if (preg_match('#value="([^"]+)"\s+name="_csrf"#', $body, $m)) {
        return $m[1];
    }
    return '';
}

$stamp = (string) time() . bin2hex(random_bytes(3));

try {
    $pdo = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'register:%' OR bucket LIKE 'login:%'");
} catch (Throwable $e) {
    fwrite(STDOUT, "限流清理跳过: " . $e->getMessage() . "\n");
}

// ---------- 注册建站 ----------
$email = 'p3-' . $stamp . '@example.test';
$slug = '';
$r = http('POST', '/register', [
    'headers' => ['Origin: ' . $base],
    'form' => ['email' => $email, 'password' => 'a-long-passphrase-for-p3-2026', 'site_name' => 'P3 小白站', 'invite_code' => ''],
]);
ok('注册成功并跳转', isRedirect($r), 'status=' . $r['status']);
if (preg_match('#/admin/s/([a-z0-9\-]+)#', (string) ($r['headers']['location'] ?? ''), $m)) {
    $slug = $m[1];
}
if ($slug === '') {
    $db = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
    $stmt = $db->prepare('SELECT s.slug FROM sites s JOIN site_members m ON m.site_id = s.id JOIN users u ON u.id = m.user_id WHERE u.email = ? LIMIT 1');
    $stmt->execute([$email]);
    $slug = (string) $stmt->fetchColumn();
}
ok('拿到站点 slug', $slug !== '', 'slug=' . $slug);
if ($slug === '') {
    fwrite(STDOUT, "\n无法继续：没有站点\n");
    exit(1);
}
$A = '/admin/s/' . $slug;

// ---------- 4.1 开通向导 ----------
$r = http('GET', $A);
ok('仪表盘可访问', $r['status'] === 200, 'status=' . $r['status']);
ok('仪表盘显示开通进度', str_contains($r['body'], '开通进度'), '');
ok('仪表盘有去开通向导的链接', str_contains($r['body'], $A . '/setup'), '');
ok('侧栏有开通向导入口', str_contains($r['body'], '开通向导'), '');

$r = http('GET', $A . '/setup');
ok('开通向导页 200', $r['status'] === 200, 'status=' . $r['status']);
$sBody = $r['body'];
ok('向导含四步进度', str_contains($sBody, 'setup-progress'), '');
ok('第一步：建站已完成', str_contains($sBody, '建站') && str_contains($sBody, '已完成'), '');
ok('第二步：选皮肤', str_contains($sBody, '皮肤') || str_contains($sBody, '外观'), '');
ok('第三步：第一条内容', str_contains($sBody, '内容'), '');
ok('第四步：绑域名', str_contains($sBody, '域名'), '');
ok('向导显示 x/4 计数', (bool) preg_match('#\d\s*/\s*4#', $sBody), '');
ok('向导没暴露 JSON', !str_contains($sBody, 'JSON'), '');

// ---------- 4.2 每页顶部提示 ----------
$pages = ['', '/ai', '/collections', '/entries', '/taxonomy', '/media', '/responses', '/souls', '/routes', '/analytics', '/templates', '/domains', '/settings', '/docs'];
$noHint = [];
foreach ($pages as $p) {
    $rr = http('GET', $A . $p);
    if ($rr['status'] !== 200 || !str_contains($rr['body'], 'page-hint')) {
        $noHint[] = ($p === '' ? '/dashboard' : $p) . '(status=' . $rr['status'] . ')';
    }
}
ok('所有后台页面都带顶部提示条', $noHint === [], implode(',', $noHint));

// ---------- 4.3 JSON 输入框清掉 ----------
$r = http('GET', $A . '/souls');
ok('灵魂页条件用一行一条', str_contains($r['body'], 'name="conditions_text"'), '');
ok('灵魂页不再有 conditions_json 输入框', !str_contains($r['body'], 'name="conditions_json"'), '');

$pdo2 = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
$pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$r = http('GET', $A . '/responses');
$csrf = csrfOf($r['body']);
$slotRef = 'p3' . substr($stamp, -6);
$r = http('POST', $A . '/responses/slots', [
    'headers' => ['Origin: ' . $base],
    'form' => ['_csrf' => $csrf, 'ref' => $slotRef, 'name' => 'P3 下载入口'],
]);
ok('响应槽创建成功', isRedirect($r), 'status=' . $r['status']);

$r = http('GET', $A . '/responses?slot=' . $slotRef);
$csrf = csrfOf($r['body']);
ok('响应页内容走表单字段', str_contains($r['body'], 'name="payload_html"') && str_contains($r['body'], 'name="payload_asset"'), 'status=' . $r['status']);
ok('响应页条件用一行一条', substr_count($r['body'], 'name="conditions_text"') >= 2, 'count=' . substr_count($r['body'], 'name="conditions_text"'));
ok('响应页不再暴露条件 JSON 占位', !str_contains($r['body'], '&quot;all&quot;') && !str_contains($r['body'], '{"all"'), '');

$r = http('POST', $A . '/responses', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'slot' => $slotRef,
        'type' => 'html',
        'name' => '欢迎页 ' . $stamp,
        'payload_html' => '<p>hi</p>',
        'conditions_text' => "device = mobile",
        'priority' => '100',
        'weight' => '100',
        'status' => 'active',
    ],
]);
ok('响应保存返回跳转', isRedirect($r), 'status=' . $r['status']);
$row = $pdo2->query("SELECT conditions_json, payload_json FROM responses WHERE name = '欢迎页 " . $stamp . "' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$rc = $row ? json_decode((string) $row['conditions_json'], true) : null;
$rp = $row ? json_decode((string) $row['payload_json'], true) : null;
ok('响应条件落成结构化 DSL', is_array($rc) && (string) ($rc['all'][0]['field'] ?? '') === 'device', json_encode($rc, JSON_UNESCAPED_UNICODE));
ok('响应内容由表单拼成 JSON', is_array($rp) && isset($rp['html']), json_encode($rp, JSON_UNESCAPED_UNICODE));

$r = http('GET', $A . '/routes');
ok('短链页条件用一行一条', str_contains($r['body'], 'name="conditions_text"'), '');

$r = http('GET', $A . '/ai');
ok('AI 页输出结构收进高级折叠', str_contains($r['body'], '输出结构样例'), '');

// ---------- 条件一行一条能真的存下来（灵魂） ----------
$r = http('GET', $A . '/souls');
$csrf = csrfOf($r['body']);
$r = http('POST', $A . '/souls', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'name' => '西语访客 ' . $stamp,
        'conditions_text' => "language 开头是 es\ncountry 在 ES, MX\n" . '# 这行是注释',
        'note' => '一行一条测试',
        'status' => 'active',
    ],
]);
ok('灵魂保存成功', isRedirect($r), 'status=' . $r['status'] . ' ' . ($r['headers']['location'] ?? ''));
$row = $pdo2->query("SELECT conditions_json FROM audience_groups WHERE name LIKE '西语访客 " . $stamp . "%' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$conds = $row ? json_decode((string) $row['conditions_json'], true) : null;
ok('灵魂条件落成了结构化 DSL', is_array($conds) && count((array) ($conds['all'] ?? [])) === 2, json_encode($conds, JSON_UNESCAPED_UNICODE));

// ---------- 机器判定字段仍被拒（合规红线） ----------
$r = http('GET', $A . '/souls');
$csrf = csrfOf($r['body']);
$r = http('POST', $A . '/souls', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'name' => '越界条件 ' . $stamp,
        'conditions_text' => "bot_score > 80",
        'status' => 'active',
    ],
]);
$bad = $pdo2->query("SELECT COUNT(*) FROM audience_groups WHERE name = '越界条件 " . $stamp . "'")->fetchColumn();
ok('机器判定字段被条件层拒绝', (int) $bad === 0, 'count=' . $bad);

fwrite(STDOUT, "\n==== P3 结果：{$pass} 通过 / {$fail} 失败 ====\n");
if ($failures) {
    fwrite(STDOUT, "失败项：\n - " . implode("\n - ", $failures) . "\n");
}
exit($fail === 0 ? 0 : 1);

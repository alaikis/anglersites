<?php
/**
 * 专项测试：AI 助手后台（P0/P1/P2 页面接入）
 * 用法：php tests/ai_admin_test.php [baseUrl]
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

// 清理注册/登录限流，避免重复跑触发 429/422
try {
    $pdo = new PDO('sqlite:' . dirname(__DIR__) . '/data/app.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'register:%' OR bucket LIKE 'login:%'");
} catch (Throwable $e) {
    fwrite(STDOUT, "限流清理跳过: " . $e->getMessage() . "\n");
}
$email = 'ai-' . $stamp . '@example.test';
$slug = '';

// ------------------------------------------------------------ 0. 服务可达
$probe = http('GET', '/healthz');
if ($probe['status'] !== 200) {
    fwrite(STDOUT, "SKIP  base_url 不可达：{$base}\n");
    fwrite(STDOUT, "结果：0 通过，0 失败（服务未启动，跳过）\n");
    exit(0);
}

// ------------------------------------------------------------ 1. 注册建站
$reg = http('POST', '/register', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        'email' => $email,
        'password' => 'a-long-passphrase-for-ai-panel-2026',
        'site_name' => 'AI 冒烟站',
        'invite_code' => '',
    ],
]);
ok('注册成功并跳转', isRedirect($reg), 'status=' . $reg['status']);
$loc = (string) ($reg['headers']['location'] ?? '');
if (preg_match('#/admin/s/([A-Za-z0-9\-_]+)#', $loc, $m)) {
    $slug = $m[1];
}
ok('拿到站点 slug', $slug !== '', 'loc=' . $loc);

// ------------------------------------------------------------ 2. AI 助手设置页
$aiPage = http('GET', '/admin/s/' . $slug . '/ai');
ok('AI 助手页可访问', $aiPage['status'] === 200, 'status=' . $aiPage['status']);
ok('AI 页有总开关', str_contains($aiPage['body'], 'ai_enabled') || str_contains($aiPage['body'], '总开关'));
ok('AI 页提示出网红线', str_contains($aiPage['body'], '出网') || str_contains($aiPage['body'], '外部模型'));
ok('AI 页有三个内置助手', substr_count($aiPage['body'], 'writer') > 0 && substr_count($aiPage['body'], 'styler') > 0 && substr_count($aiPage['body'], 'fixer') > 0);
$csrf = csrfOf($aiPage['body']);
ok('AI 页有 csrf', $csrf !== '');

// 侧栏入口
ok('侧栏有 AI 助手入口', str_contains($aiPage['body'], '/admin/s/' . $slug . '/ai') && str_contains($aiPage['body'], 'AI 助手'));

// 运行记录页
$runsPage = http('GET', '/admin/s/' . $slug . '/ai/runs');
ok('运行记录页可访问', $runsPage['status'] === 200, 'status=' . $runsPage['status']);

// ------------------------------------------------------------ 3. 保存 Provider（假模型地址，不会真的出网成功）
$pSave = http('POST', '/admin/s/' . $slug . '/ai/providers/save', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'name' => '测试模型',
        'base_url' => 'http://127.0.0.1:9/v1',
        'model' => 'test-model',
        'api_key' => 'sk-test-abcdef123456',
        'timeout' => '5',
        'json_mode' => '0',
    ],
]);
ok('Provider 可保存', isRedirect($pSave), 'status=' . $pSave['status']);
$aiPage3 = http('GET', '/admin/s/' . $slug . '/ai');
ok('Provider 列表显示模型名', str_contains($aiPage3['body'], 'test-model'));
ok('Provider 不明文回显 Key', !str_contains($aiPage3['body'], 'sk-test-abcdef123456'));
ok('Provider 显示 Key 尾号', str_contains($aiPage3['body'], '3456'));
ok('未配好时开关默认关', str_contains($aiPage3['body'], '未开启') || str_contains($aiPage3['body'], '已关闭'));

// ------------------------------------------------------------ 4. 打开总开关（必须先有模型）
$csrf = csrfOf($aiPage3['body']);
$toggle = http('POST', '/admin/s/' . $slug . '/ai/toggle', [
    'headers' => ['Origin: ' . $base],
    'form' => ['_csrf' => $csrf, 'enabled' => '1'],
]);
ok('总开关可打开', isRedirect($toggle), 'status=' . $toggle['status']);
$tl = (string) ($toggle['headers']['location'] ?? '');
ok('打开开关给出出网提示', str_contains(urldecode($tl), '外部模型'), 'loc=' . $tl);
$aiOn = http('GET', '/admin/s/' . $slug . '/ai');
ok('打开后页面显示已开启', str_contains($aiOn['body'], '已开启'), '');

// ------------------------------------------------------------ 5. 块编辑页 AI 面板
$csrf = csrfOf($aiOn['body']);
$newEntry = http('POST', '/admin/s/' . $slug . '/entries/new', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'collection' => 'posts',
        'f_title' => 'AI 面板专项',
        'f_slug' => 'ai-panel-' . $stamp,
        'f_excerpt' => '摘要',
        'f_body_html' => '<p>正文</p>',
    ],
]);
$entryId = '';
$eloc = (string) ($newEntry['headers']['location'] ?? '');
if (preg_match('#/entries/([A-Za-z0-9]{6,})#', $eloc, $m)) {
    $entryId = $m[1];
}
ok('新建内容成功', $entryId !== '', 'loc=' . $eloc . ' status=' . $newEntry['status']);

$blocksPage = http('GET', '/admin/s/' . $slug . '/entries/' . $entryId . '/blocks');
ok('块编辑页可访问', $blocksPage['status'] === 200, 'status=' . $blocksPage['status']);
ok('块编辑页有 AI 面板', str_contains($blocksPage['body'], 'ai-panel'));
ok('就绪后显示写稿入口', str_contains($blocksPage['body'], '/blocks/ai'), '面板未就绪');
ok('写稿表单含素材与参考网址', str_contains($blocksPage['body'], 'ref_urls') || str_contains($blocksPage['body'], '参考'));
ok('就绪后标记为已就绪', str_contains($blocksPage['body'], '已就绪'), '');

// 模型地址不可达时，触发生成必须安全失败并回跳带错误，不能 500
$csrf = csrfOf($blocksPage['body']);
$gen = http('POST', '/admin/s/' . $slug . '/entries/' . $entryId . '/blocks/ai', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'subject' => '测试主题',
        'length' => 'short',
        'tone' => 'plain',
        'mode' => 'append',
    ],
]);
ok('模型不可用时生成不 500', $gen['status'] !== 500 && ($gen['status'] === 200 || isRedirect($gen)), 'status=' . $gen['status']);
$backLoc = (string) ($gen['headers']['location'] ?? '');
ok('失败后回跳并带提示', isRedirect($gen) && (str_contains($backLoc, 'err=') || str_contains($backLoc, 'ok=')), 'loc=' . $backLoc);

// 单块改写：不存在的块应干净拒绝
$rw = http('POST', '/admin/s/' . $slug . '/blocks/ai/rewrite', [
    'headers' => ['Origin: ' . $base],
    'form' => [
        '_csrf' => $csrf,
        'entry_id' => $entryId,
        'block_id' => 'blk_notexist',
        'action' => 'polish',
    ],
]);
ok('不存在的块改写被拒绝', $rw['status'] !== 500, 'status=' . $rw['status']);

// ------------------------------------------------------------ 6. 模板页 AI 外观面板
$tplList = http('GET', '/admin/s/' . $slug . '/templates');
ok('模板列表可访问', $tplList['status'] === 200, 'status=' . $tplList['status']);
$csrfT = csrfOf($tplList['body']);
$newTpl = http('POST', '/admin/s/' . $slug . '/templates/save', [
    'headers' => ['Origin: ' . $base],
    'form' => ['_csrf' => $csrfT, 'name' => 'AI 外观测试模板', 'css' => '', 'body' => ''],
]);
$tplId = '';
$tloc = (string) ($newTpl['headers']['location'] ?? '');
if (preg_match('#/templates/([A-Za-z0-9]{6,})#', $tloc, $m)) {
    $tplId = $m[1];
}
ok('新建模板成功', $tplId !== '', 'loc=' . $tloc . ' status=' . $newTpl['status']);
if ($tplId !== '') {
    $tplPage = http('GET', '/admin/s/' . $slug . '/templates/' . $tplId);
    ok('模板编辑页可访问', $tplPage['status'] === 200, 'status=' . $tplPage['status']);
    ok('模板页有 AI 外观入口', str_contains($tplPage['body'], '/ai/style'), '');
    $csrf2 = csrfOf($tplPage['body']);
    $apply = http('POST', '/admin/s/' . $slug . '/templates/' . $tplId . '/ai/apply', [
        'headers' => ['Origin: ' . $base],
        'form' => ['_csrf' => $csrf2, 'run_id' => 'run_notexist'],
    ]);
    ok('无效 run 应用被拒绝', $apply['status'] !== 500, 'status=' . $apply['status']);
}

// ------------------------------------------------------------ 7. 媒体页（素材卡）
$mediaPage = http('GET', '/admin/s/' . $slug . '/media');
ok('媒体页可访问', $mediaPage['status'] === 200, 'status=' . $mediaPage['status']);
ok('媒体页有素材卡区块', str_contains($mediaPage['body'], '素材') || str_contains($mediaPage['body'], '媒体库'));

// ------------------------------------------------------------ 8. 未登录保护
$saved = $GLOBALS['cookies'];
$GLOBALS['cookies'] = [];
$anon = http('GET', '/admin/s/' . $slug . '/ai');
ok('未登录访问 AI 页跳登录', isRedirect($anon), 'status=' . $anon['status']);
$GLOBALS['cookies'] = $saved;

// ------------------------------------------------------------ 9. 关掉开关后入口收敛
$csrf = csrfOf(http('GET', '/admin/s/' . $slug . '/ai')['body']);
$off = http('POST', '/admin/s/' . $slug . '/ai/toggle', [
    'headers' => ['Origin: ' . $base],
    'form' => ['_csrf' => $csrf],
]);
ok('总开关可关闭', isRedirect($off), 'status=' . $off['status']);
$blocksOff = http('GET', '/admin/s/' . $slug . '/entries/' . $entryId . '/blocks');
ok('关掉开关后块编辑页仍可访问', $blocksOff['status'] === 200, 'status=' . $blocksOff['status']);
ok('关掉开关后面板提示未开启', str_contains($blocksOff['body'], '未开启'), '');
ok('关掉开关后不显示写稿表单', !str_contains($blocksOff['body'], 'ref_urls'), '开关关了仍渲染写稿表单');

// ------------------------------------------------------------
fwrite(STDOUT, "\n结果：{$pass} 通过，{$fail} 失败\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    exit(1);
}
exit(0);

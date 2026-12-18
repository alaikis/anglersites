<?php
declare(strict_types=1);
/** 画布直接编辑（双击改字 / 点击换媒体）测试：php tests/canvas_direct_edit_test.php [base_url] */
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$base = isset($argv[1]) ? rtrim((string) $argv[1], '/') : '';
ob_start();
$pass = 0;
$fail = 0;
$failures = [];
function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++;
    $failures[] = $label . ($hint !== '' ? ' — ' . $hint : '');
    echo "  FAIL  {$label}" . ($hint !== '' ? "  [{$hint}]" : '') . "\n";
}

/* ---------------- 1. HtmlNodeEdit 节点路径精改写（CLI） ---------------- */
$html = '<section class="h5l-hero"><h1 class="h5l-title">Old title</h1><p class="h5l-eyebrow"><span class="h5l-dot"></span>Hello</p><img src="/media/old1" alt="pic"><div style="background-image:url(\'/img/bg.jpg\')"></div></section>';

$r1 = HtmlNodeEdit::setTextAtPath($html, [0, 0, 0], 'New title');
ok('setTextAtPath 改 h1 文本节点', ($r1['ok'] ?? false) === true && str_contains((string) ($r1['html'] ?? ''), '<h1 class="h5l-title">New title</h1>'), json_encode($r1, JSON_UNESCAPED_UNICODE));
ok('setTextAtPath 不动其它节点', str_contains((string) ($r1['html'] ?? ''), 'Hello') && str_contains((string) ($r1['html'] ?? ''), 'src="/media/old1"'));
$r2 = HtmlNodeEdit::setTextAtPath($html, [0, 1, 1], 'New Hello');
ok('混合元素下改单个文本节点保留子 span', str_contains((string) ($r2['html'] ?? ''), '<p class="h5l-eyebrow"><span class="h5l-dot"></span>New Hello</p>'), json_encode($r2, JSON_UNESCAPED_UNICODE));
$r3 = HtmlNodeEdit::setTextAtPath($html, [0, 0, 0], '<script>alert(1)</script>');
ok('文本值被 HTML 转义（不注入）', ($r3['ok'] ?? false) === true && !str_contains((string) ($r3['html'] ?? ''), '<script>') && str_contains((string) ($r3['html'] ?? ''), '&lt;script&gt;'));
$r4 = HtmlNodeEdit::setTextAtPath($html, [0, 9, 9], 'x');
ok('无效路径返回 NODE_NOT_FOUND', ($r4['ok'] ?? true) === false && ($r4['code'] ?? '') === 'NODE_NOT_FOUND');

$m1 = HtmlNodeEdit::setMediaAtPath($html, [0, 2], '/media/new22');
ok('setMediaAtPath 替换 img src 保留 alt', ($m1['ok'] ?? false) === true && str_contains((string) ($m1['html'] ?? ''), 'src="/media/new22"') && str_contains((string) ($m1['html'] ?? ''), 'alt="pic"'), json_encode($m1, JSON_UNESCAPED_UNICODE));
$m2 = HtmlNodeEdit::setMediaAtPath($html, [0, 3], '/media/bg33');
ok('setMediaAtPath 替换内联背景图 url', ($m2['ok'] ?? false) === true && (str_contains((string) ($m2['html'] ?? ''), '/media/bg33') && (str_contains((string) ($m2['html'] ?? ''), 'background-image') || str_contains((string) ($m2['html'] ?? ''), 'background'))), json_encode($m2, JSON_UNESCAPED_UNICODE));
$m3 = HtmlNodeEdit::setMediaAtPath($html, [0, 2], 'javascript:alert(1)');
ok('setMediaAtPath 拒绝 javascript: 地址', ($m3['ok'] ?? true) === false && ($m3['code'] ?? '') === 'MEDIA_URL_INVALID');
$m4 = HtmlNodeEdit::setMediaAtPath($html, [0, 0], '/media/x');
ok('setMediaAtPath 拒绝非媒体元素', ($m4['ok'] ?? true) === false && ($m4['code'] ?? '') === 'MEDIA_TARGET_INVALID');

/* ---------------- 2. 前后端接线源码断言 ---------------- */
$js = (string) file_get_contents($root . '/public/assets/elementor.js');
$css = (string) file_get_contents($root . '/public/assets/elementor.css');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');
$view = (string) file_get_contents($root . '/views/pages/elementor_editor.php');
ok('JS 双击文字内联编辑（caretRangeFromPoint + 浮层 + 提交）', str_contains($js, 'onCanvasTextDblClick') && str_contains($js, 'caretRangeFromPoint') && str_contains($js, 'openInlineTextEditor') && str_contains($js, 'el-inline-edit') && str_contains($js, "'dblclick'"));
ok('JS 文字/媒体修改对接 edit_text / edit_media', str_contains($js, "edit_text") && str_contains($js, "edit_media") && str_contains($js, 'commitCanvasTextEdit') && str_contains($js, 'commitCanvasMediaEdit'));
ok('JS 点击媒体打开替换弹窗（媒体库 + 上传 + 自定义地址）', str_contains($js, 'onCanvasMediaClick') && str_contains($js, 'openMediaPickerModal') && str_contains($js, '/elementor/media/upload') && str_contains($js, 'uploadCanvasMediaFile') && str_contains($js, 'el-media-confirm'));
ok('JS 结构化块按点击文字/媒体匹配字段并 applyField', str_contains($js, 'findStructuredTextField') && str_contains($js, 'findStructuredMediaField') && str_contains($js, 'blockContextFromElement') && str_contains($js, 'nodePathIn'));
ok('CSS 含内联编辑浮层与媒体替换弹窗样式', str_contains($css, '.el-inline-edit') && str_contains($css, '.el-media-modal') && str_contains($css, '.el-media-grid') && str_contains($css, '.el-media-item.is-selected'));
ok('Admin 含 HtmlNodeEdit 动作与媒体库/上传端点', str_contains($admin, "action === 'edit_text'") && str_contains($admin, "action === 'edit_media'") && str_contains($admin, 'function elementorMedia(') && str_contains($admin, 'function elementorMediaUpload(') && str_contains($admin, 'HtmlNodeEdit::setTextAtPath') && str_contains($admin, 'HtmlNodeEdit::setMediaAtPath'));
ok('路由注册 elementor/media 与 upload', str_contains($index, 'elementor/media') && str_contains($index, 'elementor/media/upload') && str_contains($index, 'HtmlNodeEdit.php'));
ok('画布提示含双击改字/点击换媒体', str_contains($view, '双击文字直接编辑') && str_contains($view, '点击图片/视频替换媒体'));
// 灵敏度增强：内容块禁用原生拖拽、更宽松文本命中、click detail 兜底、悬停替换按钮
ok('内容块禁用原生拖拽（保留结构拖拽）', str_contains($js, 'isContentBlock') && str_contains($js, "node.setAttribute('draggable', isContentBlock ? 'false' : 'true')") && str_contains($js, "t.closest('.blk-wrap, .blk-html, .blk, img, video, source, audio, a')"));
ok('双击文字命中更宽松 + click detail>=2 兜底', str_contains($js, 'nearestTextNodeIn') && str_contains($js, 'document.elementFromPoint') && str_contains($js, 'ev.detail >= 2') && str_contains($js, 'lastCanvasTextOpen'));
ok('画布媒体悬停显示「替换图片/视频」按钮', str_contains($js, 'onCanvasMediaHoverMove') && str_contains($js, 'showMediaHoverFor') && str_contains($js, 'el-media-hover-btn') && str_contains($css, '.el-media-hover-btn') && str_contains($css, 'cursor: text'));

/* ---------------- 3. HTTP 端点（传 base_url 时执行） ---------------- */
if ($base !== '') {
    function cdRequest(string $method, string $url, array $headers = [], ?array $json = null): array
    {
        $h = $headers;
        $body = null;
        if ($json !== null) {
            $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $h[] = 'Content-Type: application/json';
            $h[] = 'Accept: application/json';
            $h[] = 'X-Elementor: 1';
            $h[] = 'Content-Length: ' . strlen($body);
        }
        $opts = ['http' => [
            'method' => $method, 'header' => implode("\r\n", $h), 'ignore_errors' => true,
            'follow_location' => 0, 'timeout' => 20,
        ]];
        if ($body !== null) { $opts['http']['content'] = $body; }
        $res = @file_get_contents($url, false, stream_context_create($opts));
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int) $m[1]; }
        }
        return ['status' => $status, 'body' => is_string($res) ? $res : ''];
    }
    $stamp = substr((string) time(), -6) . bin2hex(random_bytes(2));
    $uid = Str::ulid();
    $email = 'canvas-' . $stamp . '@example.test';
    Db::insert('users', ['id' => $uid, 'email' => $email, 'password_hash' => password_hash('x', PASSWORD_BCRYPT), 'name' => 'Canvas Tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
    $sid = Str::ulid();
    $slug = 'canvas-' . $stamp;
    Db::insert('sites', ['id' => $sid, 'owner_id' => $uid, 'slug' => $slug, 'name' => 'Canvas 测试站', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF, 'created_at' => Str::now(), 'updated_at' => Str::now()]);
    Db::insert('site_members', ['site_id' => $sid, 'user_id' => $uid, 'role' => 'owner', 'created_at' => Str::now()]);
    Db::insert('domains', ['id' => Str::ulid(), 'site_id' => $sid, 'hostname' => $slug . '.test', 'role' => 'primary', 'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now()]);
    $token = Auth::startSession($uid);
    $sess = Db::one('SELECT id FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
    $csrf = $sess !== null ? hash_hmac('sha256', (string) $sess['id'], Auth::secret()) : '';
    $headers = ['Host: ' . $slug . '.test', 'Cookie: ac_session=' . $token, 'X-CSRF-Token: ' . $csrf];

    $ep = $base . '/admin/s/' . $slug . '/elementor/html';
    $html2 = '<section class="h5l-hero"><h1 class="h5l-title">Old</h1><img src="/media/old1" alt="a"></section>';
    $er = cdRequest('POST', $ep, $headers, ['action' => 'edit_text', 'html' => $html2, 'path' => [0, 0, 0], 'value' => 'Via HTTP']);
    $ed = json_decode($er['body'], true) ?: [];
    ok('HTTP elementor/html edit_text 200 改中文本', $er['status'] === 200 && str_contains((string) ($ed['html'] ?? ''), '<h1 class="h5l-title">Via HTTP</h1>'), 'status=' . $er['status'] . ' body=' . substr($er['body'], 0, 160));
    $mr = cdRequest('POST', $ep, $headers, ['action' => 'edit_media', 'html' => $html2, 'path' => [0, 1], 'url' => '/media/new1']);
    $md = json_decode($mr['body'], true) ?: [];
    ok('HTTP elementor/html edit_media 200 改中 src', $mr['status'] === 200 && str_contains((string) ($md['html'] ?? ''), 'src="/media/new1"'), 'status=' . $mr['status'] . ' body=' . substr($mr['body'], 0, 160));
    $med = cdRequest('GET', $base . '/admin/s/' . $slug . '/elementor/media', $headers);
    $medD = json_decode($med['body'], true) ?: [];
    ok('HTTP GET elementor/media 200 返回 media 数组', $med['status'] === 200 && is_array($medD['media'] ?? null), 'status=' . $med['status'] . ' body=' . substr($med['body'], 0, 160));
    $up = cdRequest('POST', $base . '/admin/s/' . $slug . '/elementor/media/upload', $headers, []);
    ok('HTTP 上传无文件返回 422', $up['status'] === 422, 'status=' . $up['status'] . ' body=' . substr($up['body'], 0, 160));
    $unauth = cdRequest('GET', $base . '/admin/s/' . $slug . '/elementor/media', ['Host: ' . $slug . '.test']);
    ok('未登录 elementor/media 401', $unauth['status'] === 401, 'status=' . $unauth['status']);
}

$buffered = ob_get_clean();
echo $buffered;
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) {
    foreach ($failures as $f) { echo "  ✗ {$f}\n"; }
    exit(1);
}
exit(0);

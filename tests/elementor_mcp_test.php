<?php
/**
 * Elementor 体系 MCP 工具与文档测试
 * 用法：php tests/elementor_mcp_test.php http://127.0.0.1:8100
 */
declare(strict_types=1);

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
require_once $root . '/app/Controllers/Mcp.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');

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

function mcpRequest(string $url, string $authHeader, string $method, array $params = [], int $id = 1): array
{
    $body = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $opts = ['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: {$authHeader}\r\nContent-Length: " . strlen($body),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 20,
    ]];
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $d = json_decode(is_string($res) ? $res : '', true);
    return is_array($d) ? $d : ['_raw' => (string) $res];
}

function mcpTool(string $url, string $authHeader, string $name, array $args = []): array
{
    $resp = mcpRequest($url, $authHeader, 'tools/call', ['name' => $name, 'arguments' => $args]);
    if (isset($resp['result']['structuredContent']) && is_array($resp['result']['structuredContent'])) {
        return $resp['result']['structuredContent'];
    }
    if (isset($resp['error'])) {
        return ['__error' => (string) ($resp['error']['message'] ?? 'error'), '__data' => $resp['error']['data'] ?? null];
    }
    return ['__raw' => $resp];
}

function mcpDoc(string $text): array
{
    return [
        'sections' => [[
            'id' => 'sec_mcp00001',
            'settings' => [],
            'columns' => [[
                'id' => 'col_mcp00001',
                'width' => 1,
                'blocks' => [[
                    'id' => 'blk_mcp00001',
                    'type' => 'heading',
                    'data' => ['text' => $text],
                ]],
            ]],
        ]],
    ];
}

/* ---------------- 夹具：用户/站点/只读 PAT ---------------- */
$stamp = substr((string) time(), -5) . bin2hex(random_bytes(2));
$userId = Str::ulid();
$email = 'mcp-' . $stamp . '@example.test';
$password = 'mcp-pass-123';
Db::insert('users', [
    'id' => $userId, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_BCRYPT),
    'name' => 'MCP Tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
]);
$siteId = Str::ulid();
$siteSlug = 'mcp-' . $stamp;
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $userId, 'slug' => $siteSlug, 'name' => 'MCP 测试站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $userId, 'role' => 'owner', 'created_at' => Str::now()]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $siteSlug . '.test', 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
$readToken = 'mcp_ro_' . bin2hex(random_bytes(12));
Db::insert('api_tokens', [
    'id' => Str::ulid(), 'user_id' => $userId, 'site_id' => $siteId, 'name' => 'MCP 只读',
    'token_hash' => hash('sha256', $readToken), 'scopes_json' => json_encode(['site:read']),
    'created_at' => Str::now(), 'expires_at' => null, 'last_used_at' => null,
]);

$otherUser = Str::ulid();
Db::insert('users', [
    'id' => $otherUser, 'email' => 'mcp-other-' . $stamp . '@example.test',
    'password_hash' => password_hash('x', PASSWORD_BCRYPT), 'name' => 'Other', 'role' => 'owner',
    'status' => 'active', 'created_at' => Str::now(),
]);
$otherSite = Str::ulid();
Db::insert('sites', [
    'id' => $otherSite, 'owner_id' => $otherUser, 'slug' => 'mcp-other-' . $stamp, 'name' => 'Other MCP Site',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
$otherTpl = ElementTemplates::create($otherSite, 'library', 'section', 'Other MCP Tpl', mcpDoc('OTHER MCP'), [], [], 'draft', 10);

$mcpUrl = $base . '/mcp?site=' . rawurlencode($siteSlug);
$basic = 'Basic ' . base64_encode($email . ':' . $password);
$roAuth = 'Bearer ' . $readToken;

echo "== 1. tools/list 包含全部 Elementor 工具与 schema ==\n";
$listResp = mcpRequest($mcpUrl, $basic, 'tools/list');
$tools = [];
foreach (($listResp['result']['tools'] ?? []) as $t) {
    $tools[(string) $t['name']] = $t;
}
$expected = [
    'element_template_list', 'element_template_get', 'element_template_create', 'element_template_update',
    'element_template_delete', 'element_template_duplicate', 'element_template_export', 'element_template_import',
    'page_design_list', 'page_design_get', 'page_design_save', 'page_design_delete',
    'entry_blocks_get', 'entry_blocks_save',
];
foreach ($expected as $name) {
    ok('tools/list 含 ' . $name, isset($tools[$name]));
}
ok('element_template_create schema 必需字段', in_array('kind', $tools['element_template_create']['inputSchema']['required'] ?? [], true)
    && in_array('type', $tools['element_template_create']['inputSchema']['required'] ?? [], true)
    && in_array('name', $tools['element_template_create']['inputSchema']['required'] ?? [], true)
    && in_array('doc', $tools['element_template_create']['inputSchema']['required'] ?? [], true)
    && isset($tools['element_template_create']['inputSchema']['properties']['priority']));
ok('element_template_update/delete/duplicate schema id', isset($tools['element_template_update']['inputSchema']['properties']['id'])
    && isset($tools['element_template_delete']['inputSchema']['properties']['id'])
    && isset($tools['element_template_duplicate']['inputSchema']['properties']['id']));
ok('element_template_import schema payload/mode', isset($tools['element_template_import']['inputSchema']['properties']['payload'])
    && isset($tools['element_template_import']['inputSchema']['properties']['mode']));
ok('page_design_save / entry_blocks_save schema', isset($tools['page_design_save']['inputSchema']['properties']['doc'])
    && isset($tools['page_design_save']['inputSchema']['properties']['rev'])
    && isset($tools['entry_blocks_save']['inputSchema']['properties']['doc'])
    && in_array('id', $tools['entry_blocks_save']['inputSchema']['required'] ?? [], true));

echo "\n== 2. element_template_* 模板库/主题模板 ==\n";
$libCreate = mcpTool($mcpUrl, $basic, 'element_template_create', [
    'kind' => 'library', 'type' => 'section', 'name' => 'MCP Library Tpl',
    'doc' => mcpDoc('MCP LIB'),
    'settings' => ['tokens' => ['accent' => '#112233']],
    'conditions' => [],
]);
$libId = (string) ($libCreate['template']['id'] ?? '');
ok('创建 library 模板', $libId !== '' && ($libCreate['template']['kind'] ?? '') === 'library' && ($libCreate['template']['name'] ?? '') === 'MCP Library Tpl' && ($libCreate['template']['rev'] ?? 0) === 1, json_encode($libCreate, JSON_UNESCAPED_UNICODE));
$libGet = mcpTool($mcpUrl, $basic, 'element_template_get', ['id' => $libId]);
ok('读取 library 模板', ($libGet['template']['id'] ?? '') === $libId && str_contains((string) json_encode($libGet['template']['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'MCP LIB'));

$themeCreate = mcpTool($mcpUrl, $basic, 'element_template_create', [
    'kind' => 'theme', 'type' => 'header', 'name' => 'MCP Header Tpl',
    'doc' => mcpDoc('MCP HEADER'),
    'conditions' => ['targets' => ['front'], 'languages' => ['en']],
    'status' => 'published', 'priority' => 5,
]);
$themeId = (string) ($themeCreate['template']['id'] ?? '');
ok('创建 theme 模板含条件/状态/优先级', $themeId !== '' && ($themeCreate['template']['kind'] ?? '') === 'theme' && ($themeCreate['template']['type'] ?? '') === 'header' && ($themeCreate['template']['conditions']['targets'] ?? []) === ['front'] && ($themeCreate['template']['status'] ?? '') === 'published' && (int) ($themeCreate['template']['priority'] ?? 0) === 5, json_encode($themeCreate, JSON_UNESCAPED_UNICODE));
$listLib = mcpTool($mcpUrl, $basic, 'element_template_list', ['kind' => 'library', 'q' => 'MCP Library']);
ok('列表按 kind/q 筛选 library', count($listLib['templates'] ?? []) === 1 && ($listLib['templates'][0]['id'] ?? '') === $libId);
$listTheme = mcpTool($mcpUrl, $basic, 'element_template_list', ['kind' => 'theme', 'type' => 'header']);
ok('列表按 kind/type 筛选 theme', count($listTheme['templates'] ?? []) === 1 && ($listTheme['templates'][0]['id'] ?? '') === $themeId);

$upd = mcpTool($mcpUrl, $basic, 'element_template_update', [
    'id' => $libId, 'rev' => 1, 'name' => 'MCP Library Renamed',
    'doc' => mcpDoc('MCP LIB V2'), 'status' => 'published', 'priority' => 3,
    'settings' => ['tokens' => ['accent' => '#445566']],
]);
ok('更新 library 模板 rev+1 与字段', ($upd['template']['name'] ?? '') === 'MCP Library Renamed' && ($upd['template']['rev'] ?? 0) === 2 && ($upd['template']['status'] ?? '') === 'published' && (int) ($upd['template']['priority'] ?? 0) === 3 && str_contains((string) json_encode($upd['template']['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'MCP LIB V2'), json_encode($upd, JSON_UNESCAPED_UNICODE));
$staleUpd = mcpTool($mcpUrl, $basic, 'element_template_update', ['id' => $libId, 'rev' => 1, 'name' => 'STALE']);
ok('更新旧 rev 返回错误', isset($staleUpd['__error']), json_encode($staleUpd, JSON_UNESCAPED_UNICODE));

$dup = mcpTool($mcpUrl, $basic, 'element_template_duplicate', ['id' => $libId]);
$dupId = (string) ($dup['template']['id'] ?? '');
ok('复制模板生成新 ID 草稿', $dupId !== '' && $dupId !== $libId && ($dup['template']['status'] ?? '') === 'draft');
$delDup = mcpTool($mcpUrl, $basic, 'element_template_delete', ['id' => $dupId]);
$getDup = mcpTool($mcpUrl, $basic, 'element_template_get', ['id' => $dupId]);
ok('删除后读取报错', ($delDup['ok'] ?? false) === true && isset($getDup['__error']));

echo "\n== 3. 导出/导入（copy 副本）与站点隔离 ==\n";
$export = mcpTool($mcpUrl, $basic, 'element_template_export', ['template_ids' => [$libId, $themeId]]);
$exportJson = json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
ok('export 返回 elementor/v1 结构', ($export['format'] ?? '') === 'anglersites.elementor/v1' && (int) ($export['version'] ?? 0) === 1 && count($export['templates'] ?? []) === 2 && empty($export['page_designs']));
ok('export 不含站点敏感信息', !str_contains((string) $exportJson, $siteId) && !str_contains((string) $exportJson, 'site_id'));
$importRes = mcpTool($mcpUrl, $basic, 'element_template_import', ['payload' => $export, 'mode' => 'copy']);
$libAfterImport = mcpTool($mcpUrl, $basic, 'element_template_list', ['kind' => 'library', 'q' => 'MCP Library']);
ok('import copy 成功创建副本', ($importRes['ok'] ?? false) === true && ($importRes['created']['templates'] ?? 0) === 2 && count($libAfterImport['templates'] ?? []) === 2, json_encode($importRes, JSON_UNESCAPED_UNICODE));
$importBad = mcpTool($mcpUrl, $basic, 'element_template_import', ['payload' => ['format' => 'bad']]);
ok('import 非法结构返回 ok=false 错误', ($importBad['ok'] ?? true) === false && count($importBad['errors'] ?? []) > 0);

$crossGet = mcpTool($mcpUrl, $basic, 'element_template_get', ['id' => (string) $otherTpl['id']]);
ok('跨站读取他站模板失败', isset($crossGet['__error']), json_encode($crossGet, JSON_UNESCAPED_UNICODE));

echo "\n== 4. page_design_list/get/save/delete ==\n";
$pdSave = mcpTool($mcpUrl, $basic, 'page_design_save', [
    'name' => 'MCP Page Design', 'slug' => 'mcp-page',
    'doc' => mcpDoc('MCP PAGE'), 'settings' => ['tokens' => ['accent' => '#778899'], 'noindex' => true],
]);
$pdId = (string) ($pdSave['design']['id'] ?? '');
ok('page_design_save 创建', $pdId !== '' && ($pdSave['design']['slug'] ?? '') === 'mcp-page' && ($pdSave['design']['status'] ?? '') === 'draft' && str_contains((string) json_encode($pdSave['design']['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'MCP PAGE'), json_encode($pdSave, JSON_UNESCAPED_UNICODE));
$pdGet = mcpTool($mcpUrl, $basic, 'page_design_get', ['id' => $pdId]);
ok('page_design_get 读取 doc/settings/rev', ($pdGet['design']['id'] ?? '') === $pdId && ($pdGet['design']['settings']['tokens']['accent'] ?? '') === '#778899' && (int) ($pdGet['design']['rev'] ?? 0) >= 2);
$pdList = mcpTool($mcpUrl, $basic, 'page_design_list');
$foundPd = false;
foreach (($pdList['designs'] ?? []) as $row) {
    if (($row['id'] ?? '') === $pdId) { $foundPd = true; }
}
ok('page_design_list 包含新设计', $foundPd);
$pdRev = (int) ($pdGet['design']['rev'] ?? 1);
$pdUpd = mcpTool($mcpUrl, $basic, 'page_design_save', [
    'id' => $pdId, 'rev' => $pdRev, 'doc' => mcpDoc('MCP PAGE V2'), 'status' => 'published',
    'settings' => ['tokens' => ['accent' => '#000000']],
]);
ok('page_design_save 更新 rev+1', ($pdUpd['design']['rev'] ?? 0) === $pdRev + 1 && ($pdUpd['design']['status'] ?? '') === 'published' && str_contains((string) json_encode($pdUpd['design']['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'MCP PAGE V2'), json_encode($pdUpd, JSON_UNESCAPED_UNICODE));
$pdStale = mcpTool($mcpUrl, $basic, 'page_design_save', ['id' => $pdId, 'rev' => $pdRev, 'doc' => mcpDoc('STALE')]);
ok('page_design_save 旧 rev 返回冲突错误', isset($pdStale['__error']) && str_contains((string) ($pdStale['__error'] ?? ''), '冲突'), json_encode($pdStale, JSON_UNESCAPED_UNICODE));
$pdDel = mcpTool($mcpUrl, $basic, 'page_design_delete', ['id' => $pdId]);
$pdGetAfter = mcpTool($mcpUrl, $basic, 'page_design_get', ['id' => $pdId]);
ok('page_design_delete 后读取报错', ($pdDel['ok'] ?? false) === true && isset($pdGetAfter['__error']));

echo "\n== 5. entry_blocks_get/save ==\n";
$col = Collections::create($siteId, 'pages', '页面', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'text', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
], '/{slug}');
$entry = Entries::create($siteId, $col, ['title' => 'MCP Entry', 'slug' => 'mcp-entry'], 'published');
$entryId = (string) $entry['id'];
$ebGet = mcpTool($mcpUrl, $basic, 'entry_blocks_get', ['id' => $entryId]);
ok('entry_blocks_get 返回 doc/blocks/rev', ($ebGet['entry_id'] ?? '') === $entryId && isset($ebGet['doc']['sections']) && is_array($ebGet['blocks'] ?? null) && isset($ebGet['rev']));
$ebSave = mcpTool($mcpUrl, $basic, 'entry_blocks_save', [
    'id' => $entryId, 'rev' => (int) $ebGet['rev'], 'doc' => mcpDoc('MCP BLOCK SAVE'),
]);
ok('entry_blocks_save 写入成功 rev+1', ($ebSave['ok'] ?? false) === true && (int) ($ebSave['rev'] ?? 0) === (int) $ebGet['rev'] + 1, json_encode($ebSave, JSON_UNESCAPED_UNICODE));
$ebGet2 = mcpTool($mcpUrl, $basic, 'entry_blocks_get', ['id' => $entryId]);
ok('entry_blocks_get 读取更新后内容', str_contains((string) json_encode($ebGet2['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'MCP BLOCK SAVE'));
$ebStale = mcpTool($mcpUrl, $basic, 'entry_blocks_save', ['id' => $entryId, 'rev' => (int) $ebGet['rev'], 'doc' => mcpDoc('STALE')]);
ok('entry_blocks_save 旧 rev 冲突', isset($ebStale['__error']) && str_contains((string) ($ebStale['__error'] ?? ''), '冲突'), json_encode($ebStale, JSON_UNESCAPED_UNICODE));
$ebCross = mcpTool($mcpUrl, $basic, 'entry_blocks_get', ['id' => 'e_nonexistent']);
ok('entry_blocks_get 不存在条目报错', isset($ebCross['__error']));

echo "\n== 6. 权限 scope 与未认证 ==\n";
$noAuth = mcpRequest($mcpUrl, 'Bearer invalid-token', 'tools/call', ['name' => 'element_template_list', 'arguments' => []]);
ok('无有效令牌 tools/call 报错', isset($noAuth['error']) && (str_contains((string) ($noAuth['error']['message'] ?? ''), '未认证') || str_contains((string) ($noAuth['error']['message'] ?? ''), '凭据')), json_encode($noAuth, JSON_UNESCAPED_UNICODE));
$roWrite = mcpTool($mcpUrl, $roAuth, 'element_template_create', [
    'kind' => 'library', 'type' => 'section', 'name' => 'RO Should Fail', 'doc' => mcpDoc('RO'),
]);
ok('只读令牌写工具返回权限不足', isset($roWrite['__error']) && str_contains((string) $roWrite['__error'], '权限'), json_encode($roWrite, JSON_UNESCAPED_UNICODE));
$roRead = mcpTool($mcpUrl, $roAuth, 'element_template_list', ['kind' => 'library']);
ok('只读令牌可读模板列表', !isset($roRead['__error']) && is_array($roRead['templates'] ?? null));

echo "\n== 7. docs / skills.md 文档章节 ==\n";
$sessionToken = @Auth::startSession($userId);
$docsOpts = ['http' => [
    'method' => 'GET',
    'header' => "Host: {$siteSlug}.test\r\nCookie: ac_session={$sessionToken}\r\n",
    'ignore_errors' => true, 'timeout' => 20,
]];
$docsHtml = @file_get_contents($base . '/admin/s/' . rawurlencode($siteSlug) . '/docs', false, stream_context_create($docsOpts));
$docsHtml = is_string($docsHtml) ? $docsHtml : '';
ok('后台 docs 页含 Elementor 第 13 节', str_contains($docsHtml, 'Elementor') && str_contains($docsHtml, '模板库') && str_contains($docsHtml, '主题模板') && str_contains($docsHtml, '动态绑定') && str_contains($docsHtml, '导入导出'));
ok('docs 页含 MCP 新工具名', str_contains($docsHtml, 'element_template_create') && str_contains($docsHtml, 'page_design_save') && str_contains($docsHtml, 'entry_blocks_save'));
$skills = Mcp::skillsMarkdown($base);
ok('skills.md 说明含 Elementor 工具与格式', str_contains($skills, 'element_template_create') && str_contains($skills, 'anglersites.elementor/v1') && str_contains($skills, '动态绑定') && str_contains($skills, '模板库'));

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

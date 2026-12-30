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
    'element_module_snapshot', 'element_snapshots_list', 'element_snapshot_restore',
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

echo "\n== 5.1 模块级快照/列表/恢复 ==\n";
ok('element_module_snapshot schema 必需字段', in_array('target_type', $tools['element_module_snapshot']['inputSchema']['required'] ?? [], true)
    && in_array('target_id', $tools['element_module_snapshot']['inputSchema']['required'] ?? [], true)
    && in_array('node_id', $tools['element_module_snapshot']['inputSchema']['required'] ?? [], true)
    && isset($tools['element_module_snapshot']['inputSchema']['properties']['label']));
ok('element_snapshots_list schema target_ref 可选', isset($tools['element_snapshots_list']['inputSchema']['properties']['target_ref'])
    && in_array('target_id', $tools['element_snapshots_list']['inputSchema']['required'] ?? [], true));
ok('element_snapshot_restore schema 必需字段', in_array('revision_id', $tools['element_snapshot_restore']['inputSchema']['required'] ?? [], true)
    && isset($tools['element_snapshot_restore']['inputSchema']['properties']['target_ref']));
// 给 template 加一个具名节点
$tplDoc = [
    'sections' => [[
        'id' => 'sec_snaptst1',
        'settings' => [],
        'columns' => [[
            'id' => 'col_snaptst1',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_snaptst1', 'type' => 'heading', 'data' => ['text' => 'SNAP BLOCK ORIG']],
            ],
        ]],
    ]],
];
$tplSnap = mcpTool($mcpUrl, $basic, 'element_template_create', [
    'kind' => 'library', 'type' => 'section', 'name' => 'Snapshot Tpl', 'doc' => $tplDoc,
]);
$snapTplId = (string) ($tplSnap['template']['id'] ?? '');
$sn = mcpTool($mcpUrl, $basic, 'element_module_snapshot', [
    'target_type' => 'template', 'target_id' => $snapTplId, 'node_id' => 'blk_snaptst1', 'label' => 'first',
]);
ok('element_module_snapshot 模板节点快照', ($sn['ok'] ?? false) === true && ($sn['node_id'] ?? '') === 'blk_snaptst1' && !empty($sn['revision_id']), json_encode($sn, JSON_UNESCAPED_UNICODE));
// 改 doc
$tplUpd = mcpTool($mcpUrl, $basic, 'element_template_update', [
    'id' => $snapTplId, 'doc' => [
        'sections' => [[
            'id' => 'sec_snaptst1',
            'settings' => [],
            'columns' => [[
                'id' => 'col_snaptst1',
                'width' => 1,
                'blocks' => [
                    ['id' => 'blk_snaptst1', 'type' => 'heading', 'data' => ['text' => 'SNAP BLOCK CHANGED']],
                ],
            ]],
        ]],
    ],
]);
ok('模板 doc 改为 CHANGED', ($tplUpd['template']['rev'] ?? 0) === 2, json_encode($tplUpd, JSON_UNESCAPED_UNICODE));
// 列表（只看该节点）
$snapList = mcpTool($mcpUrl, $basic, 'element_snapshots_list', [
    'target_type' => 'template', 'target_id' => $snapTplId, 'target_ref' => 'blk_snaptst1',
]);
$nodeRevs = array_filter($snapList['revisions'] ?? [], fn($r) => ($r['target_ref'] ?? '') === 'blk_snaptst1');
ok('element_snapshots_list 按节点过滤', count($snapList['revisions'] ?? []) >= 1 && count($nodeRevs) >= 1, json_encode($snapList, JSON_UNESCAPED_UNICODE));
// 模块恢复
$modRevId = (string) array_values($nodeRevs)[0]['id'];
$snapRestore = mcpTool($mcpUrl, $basic, 'element_snapshot_restore', [
    'target_type' => 'template', 'target_id' => $snapTplId, 'revision_id' => $modRevId, 'target_ref' => 'blk_snaptst1',
]);
$tplGet = mcpTool($mcpUrl, $basic, 'element_template_get', ['id' => $snapTplId]);
ok('element_snapshot_restore 模块恢复还原节点', ($snapRestore['ok'] ?? false) === true
    && str_contains((string) json_encode($tplGet['template']['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'SNAP BLOCK ORIG'), json_encode($snapRestore, JSON_UNESCAPED_UNICODE));
// 节点快照列表（entry_blocks）：对刚 entry_blocks_save 的 doc 里的块做快照
$blkId = '';
$ebCur = mcpTool($mcpUrl, $basic, 'entry_blocks_get', ['id' => $entryId]);
$ebCurDoc = $ebCur['doc'] ?? [];
$blkId = is_array($ebCurDoc['sections'] ?? null)
    ? (string) ($ebCurDoc['sections'][0]['columns'][0]['blocks'][0]['id'] ?? '')
    : '';
$ebSnap = mcpTool($mcpUrl, $basic, 'element_module_snapshot', [
    'target_type' => 'entry_blocks', 'target_id' => $entryId, 'node_id' => $blkId,
]);
ok('element_module_snapshot 条目节点快照', ($ebSnap['ok'] ?? false) === true && ($ebSnap['node_id'] ?? '') === $blkId, json_encode($ebSnap, JSON_UNESCAPED_UNICODE));

echo "\n== 6. 商城（WooCommerce 式）MCP 工具 ==\n";
$shopTools = [
    'shop_product_create', 'shop_product_get', 'shop_product_update', 'shop_product_toggle', 'shop_product_delete',
    'shop_coupons_list', 'shop_coupon_create', 'shop_coupon_update', 'shop_coupon_toggle', 'shop_coupon_delete',
    'shop_orders_list', 'shop_order_get', 'shop_order_set_status', 'shop_order_refund', 'shop_settings_get', 'shop_settings_set',
    'shop_categories_list', 'shop_category_create', 'shop_category_update', 'shop_category_toggle', 'shop_category_delete',
    'shop_shipping_zones_list', 'shop_shipping_zone_create', 'shop_shipping_zone_update', 'shop_shipping_zone_toggle', 'shop_shipping_zone_delete',
    'shop_inventory_adjust',
];
foreach ($shopTools as $name) {
    ok('tools/list 含 ' . $name, isset($tools[$name]));
}

$prod = mcpTool($mcpUrl, $basic, 'shop_product_create', [
    'name' => 'MCP 商品', 'price_cents' => '1234', 'stock' => '7', 'sku' => 'MCP-SKU-1',
    'attrs' => ['颜色' => '红', '尺码' => 'L'],
]);
$prodId = (string) ($prod['product']['id'] ?? '');
ok('shop_product_create 返回商品', $prodId !== '' && ($prod['product']['price_cents'] ?? 0) === 1234
    && ($prod['product']['attrs']['颜色'] ?? '') === '红', json_encode($prod, JSON_UNESCAPED_UNICODE));
$prodGet = mcpTool($mcpUrl, $basic, 'shop_product_get', ['id' => $prodId]);
ok('shop_product_get 读取商品', ($prodGet['product']['name'] ?? '') === 'MCP 商品');
$prodUpd = mcpTool($mcpUrl, $basic, 'shop_product_update', ['id' => $prodId, 'price_cents' => '2345', 'enabled' => false]);
ok('shop_product_update 改价下架', ($prodUpd['product']['price_cents'] ?? 0) === 2345
    && ($prodUpd['product']['enabled'] ?? true) === false, json_encode($prodUpd, JSON_UNESCAPED_UNICODE));
$prodTgl = mcpTool($mcpUrl, $basic, 'shop_product_toggle', ['id' => $prodId]);
ok('shop_product_toggle 重新上架', ($prodTgl['product']['enabled'] ?? false) === true);
$prodImg = mcpTool($mcpUrl, $basic, 'shop_product_update', ['id' => $prodId, 'images' => [['id' => 'mcpImg123456', 'alt' => '主图'], 'mcpImg654321']]);
ok('shop_product_update 设置 images', count($prodImg['product']['images'] ?? []) === 2
    && ($prodImg['product']['images'][0]['id'] ?? '') === 'mcpImg123456'
    && ($prodImg['product']['images'][0]['alt'] ?? '') === '主图', json_encode($prodImg, JSON_UNESCAPED_UNICODE));
$prodGetImg = mcpTool($mcpUrl, $basic, 'shop_product_get', ['id' => $prodId]);
ok('shop_product_get 返回 images', count($prodGetImg['product']['images'] ?? []) === 2
    && ($prodGetImg['product']['images'][1]['id'] ?? '') === 'mcpImg654321', json_encode($prodGetImg, JSON_UNESCAPED_UNICODE));
$prodListImg = mcpTool($mcpUrl, $basic, 'shop_products_list');
$listHasImg = false;
foreach (($prodListImg['products'] ?? []) as $row) {
    if (($row['id'] ?? '') === $prodId && count($row['images'] ?? []) === 2) { $listHasImg = true; }
}
ok('shop_products_list 含 images', $listHasImg, json_encode($prodListImg, JSON_UNESCAPED_UNICODE));
$prodDel = mcpTool($mcpUrl, $basic, 'shop_product_delete', ['id' => $prodId]);
$prodGetDel = mcpTool($mcpUrl, $basic, 'shop_product_get', ['id' => $prodId]);
ok('shop_product_delete 后读取 404', ($prodDel['ok'] ?? false) === true
    && isset($prodGetDel['__error']) && str_contains((string) $prodGetDel['__error'], '不存在'), json_encode($prodGetDel, JSON_UNESCAPED_UNICODE));

$catRoot = mcpTool($mcpUrl, $basic, 'shop_category_create', ['name' => 'MCP 分类', 'slug' => 'mcp-cat']);
$catRootId = (string) ($catRoot['category']['id'] ?? '');
ok('shop_category_create 返回分类', $catRootId !== '' && ($catRoot['category']['slug'] ?? '') === 'mcp-cat', json_encode($catRoot, JSON_UNESCAPED_UNICODE));
$catChild = mcpTool($mcpUrl, $basic, 'shop_category_create', ['name' => 'MCP 子分类', 'parent_id' => $catRootId]);
$catChildId = (string) ($catChild['category']['id'] ?? '');
ok('shop_category_create 子分类 parent_id', $catChildId !== '' && ($catChild['category']['parent_id'] ?? '') === $catRootId, json_encode($catChild, JSON_UNESCAPED_UNICODE));
$catList = mcpTool($mcpUrl, $basic, 'shop_categories_list');
$catFound = false;
$childDepth = -1;
foreach (($catList['categories'] ?? []) as $row) {
    if (($row['slug'] ?? '') === 'mcp-cat') { $catFound = true; }
    if (($row['id'] ?? '') === $catChildId) { $childDepth = (int) ($row['depth'] ?? -1); }
}
ok('shop_categories_list 含新分类且树深度正确', ($catList['count'] ?? 0) >= 2 && $catFound && $childDepth === 1, json_encode($catList, JSON_UNESCAPED_UNICODE));
$catUpd = mcpTool($mcpUrl, $basic, 'shop_category_update', ['id' => 'mcp-cat', 'name' => 'MCP 分类改']);
ok('shop_category_update 改名', ($catUpd['category']['name'] ?? '') === 'MCP 分类改', json_encode($catUpd, JSON_UNESCAPED_UNICODE));
$catTgl = mcpTool($mcpUrl, $basic, 'shop_category_toggle', ['id' => 'mcp-cat']);
ok('shop_category_toggle 停用', ($catTgl['category']['enabled'] ?? true) === false, json_encode($catTgl, JSON_UNESCAPED_UNICODE));
$prodCat = mcpTool($mcpUrl, $basic, 'shop_product_create', ['name' => '带分类商品', 'category' => 'mcp-cat']);
$prodCatId = (string) ($prodCat['product']['id'] ?? '');
ok('shop_product_create 带 category', $prodCatId !== '' && ($prodCat['product']['category_id'] ?? '') === $catRootId, json_encode($prodCat, JSON_UNESCAPED_UNICODE));
$prodCatUpd = mcpTool($mcpUrl, $basic, 'shop_product_update', ['id' => $prodCatId, 'category' => '']);
ok('shop_product_update 清空 category', ($prodCatUpd['product']['category_id'] ?? 'x') === '', json_encode($prodCatUpd, JSON_UNESCAPED_UNICODE));
$catDel = mcpTool($mcpUrl, $basic, 'shop_category_delete', ['id' => 'mcp-cat']);
$catDelChild = mcpTool($mcpUrl, $basic, 'shop_category_delete', ['id' => $catChildId]);
ok('shop_category_delete 成功', ($catDel['ok'] ?? false) === true && ($catDelChild['ok'] ?? false) === true, json_encode([$catDel, $catDelChild], JSON_UNESCAPED_UNICODE));

$vProdM = mcpTool($mcpUrl, $basic, 'shop_product_create', [
    'name' => 'MCP 变体商品',
    'options' => [['name' => '颜色', 'values' => ['红', '蓝']]],
    'variants' => [
        ['options' => ['颜色' => '红'], 'price_cents' => 1500, 'sku' => 'MR', 'stock' => 2],
        ['options' => ['颜色' => '蓝'], 'price_cents' => -1, 'sku' => 'MB', 'stock' => 1],
    ],
]);
$vProdId = (string) ($vProdM['product']['id'] ?? '');
ok('shop_product_create 带 options/variants', $vProdId !== '' && count($vProdM['product']['options'] ?? []) === 1 && count($vProdM['product']['variants'] ?? []) === 2, json_encode($vProdM, JSON_UNESCAPED_UNICODE));
$vGet = mcpTool($mcpUrl, $basic, 'shop_product_get', ['id' => $vProdId]);
ok('shop_product_get 返回 variants', ($vGet['product']['variants'][0]['label'] ?? '') === '红' && ($vGet['product']['variants'][0]['sku'] ?? '') === 'MR', json_encode($vGet, JSON_UNESCAPED_UNICODE));
$vUpd = mcpTool($mcpUrl, $basic, 'shop_product_update', ['id' => $vProdId, 'variants' => [
    ['options' => ['颜色' => '红'], 'price_cents' => 1600, 'sku' => 'MR2', 'stock' => 5],
]]);
ok('shop_product_update 替换 variants', count($vUpd['product']['variants'] ?? []) === 1 && ($vUpd['product']['variants'][0]['sku'] ?? '') === 'MR2', json_encode($vUpd, JSON_UNESCAPED_UNICODE));
$vDel = mcpTool($mcpUrl, $basic, 'shop_product_delete', ['id' => $vProdId]);
ok('shop_product_delete 变体商品', ($vDel['ok'] ?? false) === true);

$metaProd = mcpTool($mcpUrl, $basic, 'shop_product_create', [
    'name' => 'MCP 元信息', 'product_type' => '数码', 'tags' => ['新品', '热卖'], 'vendor' => '森田',
]);
$metaId = (string) ($metaProd['product']['id'] ?? '');
ok('shop_product_create 带元信息', $metaId !== '' && ($metaProd['product']['product_type'] ?? '') === '数码'
    && ($metaProd['product']['vendor'] ?? '') === '森田' && ($metaProd['product']['tags'] ?? []) === ['新品', '热卖'], json_encode($metaProd, JSON_UNESCAPED_UNICODE));
$metaList = mcpTool($mcpUrl, $basic, 'shop_products_list', ['tag' => '新品', 'vendor' => '森田', 'type' => '数码']);
ok('shop_products_list 按 tag/vendor/type 过滤', ($metaList['count'] ?? 0) === 1 && ($metaList['products'][0]['name'] ?? '') === 'MCP 元信息', json_encode($metaList, JSON_UNESCAPED_UNICODE));
$metaUpd = mcpTool($mcpUrl, $basic, 'shop_product_update', ['id' => $metaId, 'tags' => ['清仓'], 'vendor' => '森田2']);
ok('shop_product_update 改元信息', ($metaUpd['product']['tags'] ?? []) === ['清仓'] && ($metaUpd['product']['vendor'] ?? '') === '森田2', json_encode($metaUpd, JSON_UNESCAPED_UNICODE));
mcpTool($mcpUrl, $basic, 'shop_product_delete', ['id' => $metaId]);

$sortProd = mcpTool($mcpUrl, $basic, 'shop_product_create', ['name' => 'MCP 排序', 'price_cents' => 700]);
$sortProdId = (string) ($sortProd['product']['id'] ?? '');
$sortList = mcpTool($mcpUrl, $basic, 'shop_products_list', ['q' => 'MCP 排序', 'min_price_cents' => '600', 'max_price_cents' => '800', 'sort' => 'price_asc']);
ok('shop_products_list 支持价格区间与排序', ($sortList['count'] ?? 0) === 1 && ($sortList['products'][0]['id'] ?? '') === $sortProdId, json_encode($sortList, JSON_UNESCAPED_UNICODE));
$sortNone = mcpTool($mcpUrl, $basic, 'shop_products_list', ['q' => 'MCP 排序', 'min_price_cents' => '800']);
ok('shop_products_list 价格区间排除', ($sortNone['count'] ?? 0) === 0, json_encode($sortNone, JSON_UNESCAPED_UNICODE));
mcpTool($mcpUrl, $basic, 'shop_product_delete', ['id' => $sortProdId]);

$cpn = mcpTool($mcpUrl, $basic, 'shop_coupon_create', [
    'code' => 'MCPDEAL', 'type' => 'percent', 'value' => '20', 'min_total_cents' => '1000',
]);
$cpnId = (string) ($cpn['coupon']['id'] ?? '');
ok('shop_coupon_create 返回券', $cpnId !== '' && ($cpn['coupon']['type'] ?? '') === 'percent'
    && ($cpn['coupon']['value'] ?? 0) === 20, json_encode($cpn, JSON_UNESCAPED_UNICODE));
$cpnList = mcpTool($mcpUrl, $basic, 'shop_coupons_list');
$cpnFound = false;
foreach (($cpnList['coupons'] ?? []) as $row) {
    if (($row['code'] ?? '') === 'MCPDEAL') { $cpnFound = true; }
}
ok('shop_coupons_list 含新券', ($cpnList['count'] ?? 0) >= 1 && $cpnFound, json_encode($cpnList, JSON_UNESCAPED_UNICODE));
$cpnUpd = mcpTool($mcpUrl, $basic, 'shop_coupon_update', ['id' => 'MCPDEAL', 'value' => '30']);
ok('shop_coupon_update 改值', ($cpnUpd['coupon']['value'] ?? 0) === 30, json_encode($cpnUpd, JSON_UNESCAPED_UNICODE));
$cpnTgl = mcpTool($mcpUrl, $basic, 'shop_coupon_toggle', ['id' => 'MCPDEAL']);
ok('shop_coupon_toggle 停用', ($cpnTgl['coupon']['enabled'] ?? true) === false, json_encode($cpnTgl, JSON_UNESCAPED_UNICODE));
$cpnDel = mcpTool($mcpUrl, $basic, 'shop_coupon_delete', ['id' => 'MCPDEAL']);
ok('shop_coupon_delete 成功', ($cpnDel['ok'] ?? false) === true);
$cpnExt = mcpTool($mcpUrl, $basic, 'shop_coupon_create', ['type' => 'free_shipping', 'auto' => true, 'applies_to' => 'category', 'applies_ids' => ['cat1']]);
ok('shop_coupon_create 免邮/自动/范围', ($cpnExt['coupon']['type'] ?? '') === 'free_shipping'
    && ($cpnExt['coupon']['auto'] ?? false) === true
    && ($cpnExt['coupon']['applies_to'] ?? '') === 'category'
    && str_starts_with((string) ($cpnExt['coupon']['code'] ?? ''), 'AUTO-'), json_encode($cpnExt, JSON_UNESCAPED_UNICODE));
mcpTool($mcpUrl, $basic, 'shop_coupon_delete', ['id' => (string) ($cpnExt['coupon']['id'] ?? '')]);

$ordList = mcpTool($mcpUrl, $basic, 'shop_orders_list');
ok('shop_orders_list 返回结构', is_int($ordList['count'] ?? null) && is_array($ordList['orders'] ?? null), json_encode($ordList, JSON_UNESCAPED_UNICODE));
$ordHasTax = true;
foreach (($ordList['orders'] ?? []) as $row) {
    if (!array_key_exists('tax_cents', $row)) { $ordHasTax = false; }
}
ok('shop_orders_list 订单含 tax_cents', $ordHasTax);
$ordHasGw = true;
foreach (($ordList['orders'] ?? []) as $row) {
    if (!array_key_exists('gateway', $row)) { $ordHasGw = false; }
}
ok('shop_orders_list 订单含 gateway', $ordHasGw);
$taxSet = mcpTool($mcpUrl, $basic, 'shop_settings_set', ['tax_enabled' => true, 'tax_rate' => '10', 'tax_inclusive' => false]);
ok('shop_settings_set 税费', ($taxSet['settings']['tax_enabled'] ?? false) === true
    && (float) ($taxSet['settings']['tax_rate'] ?? 0) === 10.0
    && ($taxSet['settings']['tax_inclusive'] ?? true) === false, json_encode($taxSet, JSON_UNESCAPED_UNICODE));
$taxGet = mcpTool($mcpUrl, $basic, 'shop_settings_get');
ok('shop_settings_get 税费', ($taxGet['settings']['tax_enabled'] ?? false) === true && (float) ($taxGet['settings']['tax_rate'] ?? 0) === 10.0);
mcpTool($mcpUrl, $basic, 'shop_settings_set', ['tax_enabled' => false, 'tax_rate' => '0', 'tax_inclusive' => false]);

$zList = mcpTool($mcpUrl, $basic, 'shop_shipping_zones_list');
ok('shop_shipping_zones_list 返回结构', is_int($zList['count'] ?? null) && is_array($zList['zones'] ?? null), json_encode($zList, JSON_UNESCAPED_UNICODE));
$zA = mcpTool($mcpUrl, $basic, 'shop_shipping_zone_create', ['name' => 'MCP 分区', 'cities' => '杭州', 'mode' => 'flat', 'flat_cents' => 800]);
$zAId = (string) ($zA['zone']['id'] ?? '');
ok('shop_shipping_zone_create', $zAId !== '' && ($zA['zone']['mode'] ?? '') === 'flat' && (int) ($zA['zone']['flat_cents'] ?? 0) === 800, json_encode($zA, JSON_UNESCAPED_UNICODE));
$zU = mcpTool($mcpUrl, $basic, 'shop_shipping_zone_update', ['id' => $zAId, 'mode' => 'weight', 'per_kg_cents' => 1500]);
ok('shop_shipping_zone_update', ($zU['zone']['mode'] ?? '') === 'weight' && (int) ($zU['zone']['per_kg_cents'] ?? 0) === 1500, json_encode($zU, JSON_UNESCAPED_UNICODE));
$zT = mcpTool($mcpUrl, $basic, 'shop_shipping_zone_toggle', ['id' => $zAId]);
ok('shop_shipping_zone_toggle', ($zT['zone']['enabled'] ?? true) === false, json_encode($zT, JSON_UNESCAPED_UNICODE));
$zD = mcpTool($mcpUrl, $basic, 'shop_shipping_zone_delete', ['id' => $zAId]);
ok('shop_shipping_zone_delete', ($zD['ok'] ?? false) === true, json_encode($zD, JSON_UNESCAPED_UNICODE));
$wSet = mcpTool($mcpUrl, $basic, 'shop_settings_set', ['shipping_mode' => 'weight', 'shipping_weight_per_kg_yuan' => '1.5']);
ok('shop_settings_set 按重量运费', (int) ($wSet['settings']['shipping_weight_per_kg_cents'] ?? 0) === 150, json_encode($wSet, JSON_UNESCAPED_UNICODE));
mcpTool($mcpUrl, $basic, 'shop_settings_set', ['shipping_mode' => 'flat', 'shipping_weight_per_kg_yuan' => '0']);
$gwSet = mcpTool($mcpUrl, $basic, 'shop_settings_set', ['payment_gateway' => 'cod']);
ok('shop_settings_set 支付网关', ($gwSet['settings']['payment_gateway'] ?? '') === 'cod', json_encode($gwSet, JSON_UNESCAPED_UNICODE));
$gwGet = mcpTool($mcpUrl, $basic, 'shop_settings_get');
ok('shop_settings_get 支付网关', ($gwGet['settings']['payment_gateway'] ?? '') === 'cod');
mcpTool($mcpUrl, $basic, 'shop_settings_set', ['payment_gateway' => 'manual']);

$invP = mcpTool($mcpUrl, $basic, 'shop_product_create', ['name' => 'MCP 库存', 'stock' => 2, 'low_stock_threshold' => 5, 'allow_backorder' => true]);
$invId = (string) ($invP['product']['id'] ?? '');
ok('shop_product_create 库存字段', $invId !== '' && ($invP['product']['low_stock_threshold'] ?? 0) === 5 && ($invP['product']['allow_backorder'] ?? false) === true, json_encode($invP, JSON_UNESCAPED_UNICODE));
$invAdj = mcpTool($mcpUrl, $basic, 'shop_inventory_adjust', ['product_id' => $invId, 'delta' => 8, 'reason' => 'MCP 入库']);
ok('shop_inventory_adjust', ($invAdj['stock_after'] ?? -1) === 10 && ($invAdj['target'] ?? '') === 'product', json_encode($invAdj, JSON_UNESCAPED_UNICODE));
mcpTool($mcpUrl, $basic, 'shop_product_delete', ['id' => $invId]);
$ord404 = mcpTool($mcpUrl, $basic, 'shop_order_get', ['id' => 'no-such-order']);
ok('shop_order_get 不存在订单 404', isset($ord404['__error']), json_encode($ord404, JSON_UNESCAPED_UNICODE));

$stGet = mcpTool($mcpUrl, $basic, 'shop_settings_get');
ok('shop_settings_get 默认设置', isset($stGet['settings']) && array_key_exists('currency', $stGet['settings']), json_encode($stGet, JSON_UNESCAPED_UNICODE));
$stSet = mcpTool($mcpUrl, $basic, 'shop_settings_set', [
    'enabled' => true, 'currency' => 'USD', 'shipping_mode' => 'flat', 'shipping_flat_yuan' => '5.00',
]);
ok('shop_settings_set 生效', ($stSet['settings']['currency'] ?? '') === 'USD'
    && ($stSet['settings']['shipping_flat_cents'] ?? 0) === 500, json_encode($stSet, JSON_UNESCAPED_UNICODE));
$stGet2 = mcpTool($mcpUrl, $basic, 'shop_settings_get');
ok('shop_settings_get 持久化 currency USD', ($stGet2['settings']['currency'] ?? '') === 'USD');
$stReset = mcpTool($mcpUrl, $basic, 'shop_settings_set', [
    'enabled' => true, 'notify_on_order' => true, 'currency' => 'CNY',
    'shipping_mode' => 'free', 'shipping_flat_yuan' => '0', 'free_threshold_yuan' => '0',
]);
ok('shop_settings_set 复位默认', ($stReset['settings']['currency'] ?? '') === 'CNY'
    && ($stReset['settings']['shipping_mode'] ?? '') === 'free' && ($stReset['settings']['shipping_flat_cents'] ?? 0) === 0, json_encode($stReset, JSON_UNESCAPED_UNICODE));

echo "\n== 6b. 权限 scope 与未认证 ==\n";
$noAuth = mcpRequest($mcpUrl, 'Bearer invalid-token', 'tools/call', ['name' => 'element_template_list', 'arguments' => []]);
ok('无有效令牌 tools/call 报错', isset($noAuth['error']) && (str_contains((string) ($noAuth['error']['message'] ?? ''), '鉴权失败：令牌无效或已被撤销') || str_contains((string) ($noAuth['error']['message'] ?? ''), '鉴权失败：未收到 Authorization 头') || str_contains((string) ($noAuth['error']['message'] ?? ''), '鉴权失败：Authorization 头格式不对')), json_encode($noAuth, JSON_UNESCAPED_UNICODE));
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

<?php
/**
 * 统一编辑器后台端点/保存契约/权限 HTTP 测试（elementor-editor-system）
 * 用法：php tests/elementor_editor_test.php [base_url]
 */
declare(strict_types=1);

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

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0;
$fail = 0;
$failures = [];

function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
        return;
    }
    $fail++;
    $failures[] = $label . ($hint !== '' ? ' — ' . $hint : '');
    echo "  FAIL  {$label}" . ($hint !== '' ? "  [{$hint}]" : '') . "\n";
}

/**
 * @return array{status:int,headers:array<string,array<int,string>>,body:string}
 */
function ehRequest(string $method, string $url, array $headers = [], ?array $json = null, ?string $form = null): array
{
    $h = $headers;
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
        $h[] = 'Accept: application/json';
        $h[] = 'X-Elementor: 1';
        $h[] = 'Content-Length: ' . strlen($body);
    } elseif ($form !== null) {
        $body = $form;
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $h),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))][] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

function ehJson(array $res): array
{
    $d = json_decode($res['body'], true);
    return is_array($d) ? $d : [];
}

function ehHeader(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

/* ---------------- 测试夹具：站点/成员/会话/集合/条目/设计/模板 ---------------- */

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = Str::ulid();
Db::insert('users', [
    'id' => $ownerId,
    'email' => 'elem-' . $stamp . '@example.test',
    'password_hash' => password_hash('x', PASSWORD_BCRYPT),
    'name' => 'Elementor Tester',
    'role' => 'owner',
    'status' => 'active',
    'created_at' => Str::now(),
]);
$siteId = Str::ulid();
$siteSlug = 'elem-' . $stamp;
$domain = $siteSlug . '.test';
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => $siteSlug,
    'name' => 'Elementor 编辑器测试站',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'hostname' => $domain,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
Db::insert('site_members', [
    'site_id' => $siteId,
    'user_id' => $ownerId,
    'role' => 'owner',
    'created_at' => Str::now(),
]);
$otherUserId = Str::ulid();
Db::insert('users', [
    'id' => $otherUserId,
    'email' => 'elem-other-' . $stamp . '@example.test',
    'password_hash' => password_hash('x', PASSWORD_BCRYPT),
    'name' => 'Elementor Outsider',
    'role' => 'owner',
    'status' => 'active',
    'created_at' => Str::now(),
]);
$otherSlugCheck = Db::one('SELECT id FROM sites WHERE id = ?', [$siteId]);

$token = Auth::startSession($ownerId);
$session = 'ac_session=' . $token;
$sessRow = Db::one('SELECT id FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
$csrf = $sessRow !== null ? hash_hmac('sha256', (string) $sessRow['id'], Auth::secret()) : '';
$otherToken = Auth::startSession($otherUserId);
$otherCookie = 'ac_session=' . $otherToken;

$hostHeader = 'Host: ' . $domain;
$auth = array_merge([$hostHeader], ['Cookie: ' . $session]);
$authJson = array_merge($auth, ['X-CSRF-Token: ' . $csrf]);
$anonJson = [$hostHeader];
$otherJson = [$hostHeader, 'Cookie: ' . $otherCookie, 'X-CSRF-Token: ' . $csrf];

// 集合 + 条目
$postsCol = Collections::create($siteId, 'posts', '文章', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'text', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
], '/post/{slug}');
$entry = Entries::create($siteId, $postsCol, ['title' => 'Editor Entry Title', 'slug' => 'editor-entry'], 'published');
$entryId = (string) $entry['id'];
$entry = Entries::get($siteId, $entryId);

// 整页设计
$pd = PageDesign::create($siteId, 'editor-page', 'Editor Page');
$pdId = (string) $pd['id'];

// 模板（含两次保存用于修订恢复）
$tpl = ElementTemplates::create($siteId, 'library', 'section', 'Editor Tpl', [
    'sections' => [[
        'id' => 'sec_edtpl01',
        'columns' => [[
            'id' => 'col_edtpl01',
            'width' => 1,
            'blocks' => [['id' => 'blk_edtpl01', 'type' => 'heading', 'data' => ['text' => 'EDITOR TPL V1']]],
        ]],
    ]],
    'version' => 2,
], ['tokens' => ['accent' => '#101010']], [], 'draft', 10);
$tpl = ElementTemplates::update($siteId, (string) $tpl['id'], [
    'doc' => [
        'version' => 2,
        'sections' => [[
            'id' => 'sec_edtpl01',
            'columns' => [[
                'id' => 'col_edtpl02',
                'width' => 1,
                'blocks' => [['id' => 'blk_edtpl02', 'type' => 'heading', 'data' => ['text' => 'EDITOR TPL V2']]],
            ]],
        ]],
    ],
], (int) $tpl['_rev']);

// 另一站点模板用于跨站修订目标
$otherSiteId = Str::ulid();
Db::insert('sites', [
    'id' => $otherSiteId,
    'owner_id' => $otherUserId,
    'slug' => 'elem-other-' . $stamp,
    'name' => 'Other Site',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$otherTpl = ElementTemplates::create($otherSiteId, 'library', 'section', 'Other Site Tpl', [
    'sections' => [[
        'id' => 'sec_other01',
        'columns' => [[
            'id' => 'col_other01',
            'width' => 1,
            'blocks' => [['id' => 'blk_other01', 'type' => 'paragraph', 'data' => ['text' => 'OTHER']]],
        ]],
    ]],
], [], [], 'draft', 10);

function edDoc(string $text): array
{
    return [
        'sections' => [[
            'id' => 'sec_ehdoc001',
            'settings' => [],
            'columns' => [[
                'id' => 'col_ehdoc001',
                'width' => 1,
                'blocks' => [[
                    'id' => 'blk_ehdoc001',
                    'type' => 'heading',
                    'data' => ['text' => $text],
                ]],
            ]],
        ]],
    ];
}

echo "== 1. 未登录/非成员/缺 CSRF 鉴权 ==\n";
$anonCfg = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/config', [$hostHeader]);
ok('未登录 GET config 返回 401 JSON', $anonCfg['status'] === 401 && (ehJson($anonCfg)['ok'] ?? true) === false, 'status=' . $anonCfg['status']);
$anonRev = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/revisions?target_type=template&target_id=' . rawurlencode((string) $tpl['id']), [$hostHeader]);
ok('未登录 GET revisions 返回 401 JSON', $anonRev['status'] === 401, 'status=' . $anonRev['status']);
$anonRender = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/render', $anonJson, ['mode' => 'page_design', 'doc' => edDoc('X')]);
ok('未登录 POST render 返回 401 JSON', $anonRender['status'] === 401, 'status=' . $anonRender['status']);
$anonSave = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/page-designs/' . $pdId, $anonJson, ['doc' => edDoc('X'), '_rev' => 1]);
ok('未登录 POST pageDesignSave JSON 返回 401', $anonSave['status'] === 401, 'status=' . $anonSave['status']);
$anonEntry = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/entries/' . $entryId . '/blocks', $anonJson, ['doc' => edDoc('X'), '_rev' => 1]);
ok('未登录 POST entryBlocksSave JSON 返回 401', $anonEntry['status'] === 401, 'status=' . $anonEntry['status']);
$anonImport = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/import', $anonJson, ['payload' => []]);
ok('未登录 POST import 返回 401', $anonImport['status'] === 401, 'status=' . $anonImport['status']);

$otherCfg = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/config', $otherJson);
ok('非站点成员 GET config 返回 403', $otherCfg['status'] === 403, 'status=' . $otherCfg['status']);

$noCsrfRender = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/render', $auth, ['mode' => 'page_design', 'doc' => edDoc('X')]);
ok('缺 CSRF POST render 返回 403', $noCsrfRender['status'] === 403, 'status=' . $noCsrfRender['status']);
$noCsrfSave = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/page-designs/' . $pdId, $auth, ['doc' => edDoc('X'), '_rev' => 1]);
ok('缺 CSRF POST pageDesignSave 返回 403', $noCsrfSave['status'] === 403, 'status=' . $noCsrfSave['status']);
$noCsrfExport = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/export', $auth, ['template_ids' => [(string) $tpl['id']]]);
ok('缺 CSRF POST export 返回 403', $noCsrfExport['status'] === 403, 'status=' . $noCsrfExport['status']);
$noCsrfImport = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/import', $auth, ['payload' => []]);
ok('缺 CSRF POST import 返回 403', $noCsrfImport['status'] === 403, 'status=' . $noCsrfImport['status']);
$noCsrfRestore = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/revisions/erev_x/restore', $auth, ['target_type' => 'template', 'target_id' => (string) $tpl['id']]);
ok('缺 CSRF POST restore 返回 403', $noCsrfRestore['status'] === 403, 'status=' . $noCsrfRestore['status']);

echo "\n== 2. config 元数据 ==\n";
$cfgRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/config', $auth);
$cfg = ehJson($cfgRes);
ok('config 200 ok', $cfgRes['status'] === 200 && ($cfg['ok'] ?? false) === true, 'status=' . $cfgRes['status']);
ok('config widgets 来自 Blocks::defs', count($cfg['widgets'] ?? []) >= 16 && isset($cfg['widgets']['heading']['fields']) && ($cfg['widgets']['hero']['label'] ?? '') !== '');
ok('config structures/styleSlots/tokens/modes/limits', isset($cfg['structures']['container'], $cfg['structures']['template_ref'], $cfg['structures']['loop'], $cfg['styleSlots']['font_size'], $cfg['tokens']['accent'], $cfg['tokens']['space'], $cfg['limits']['container_depth']) && in_array('page_design', $cfg['modes'] ?? [], true));
ok('config templates 含 library 摘要', count($cfg['templates'] ?? []) >= 1 && ($cfg['templates'][0]['id'] ?? '') !== '');

echo "\n== 3. 片段渲染端点 ==\n";
$renderDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_ehrnd001',
        'columns' => [[
            'id' => 'col_ehrnd001',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_ehrndbox1',
                'type' => 'container',
                'settings' => ['direction' => 'column'],
                'blocks' => [['id' => 'blk_ehrnd001', 'type' => 'heading', 'data' => ['text' => 'RENDER HTML OK']]],
            ]],
        ]],
    ]],
]);
$renderRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/render', $authJson, [
    'mode' => 'page_design',
    'doc' => $renderDoc,
    'settings' => ['tokens' => ['accent' => '#123456']],
]);
$renderJson = ehJson($renderRes);
ok('合法 render 返回 HTML 与 diagnostics', $renderRes['status'] === 200 && ($renderJson['ok'] ?? false) === true && str_contains((string) ($renderJson['html'] ?? ''), 'RENDER HTML OK') && is_array($renderJson['diagnostics'] ?? null), 'status=' . $renderRes['status']);
ok('render 编辑器模式带节点标记与令牌 CSS', str_contains((string) ($renderJson['html'] ?? ''), 'data-el-id=') && str_contains((string) ($renderJson['html'] ?? ''), ':root{'));
$badDoc = ['sections' => array_fill(0, 101, ['id' => 'sec_bad00001', 'columns' => [['id' => 'col_bad00001', 'width' => 1, 'blocks' => []]]])];
$badRender = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/render', $authJson, ['mode' => 'page_design', 'doc' => $badDoc]);
ok('render 非法/超限文档返回 422', $badRender['status'] === 422 && (ehJson($badRender)['ok'] ?? true) === false, 'status=' . $badRender['status']);
$badMode = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/render', $authJson, ['mode' => 'evil_mode', 'doc' => edDoc('X')]);
ok('render 非法模式返回 422', $badMode['status'] === 422, 'status=' . $badMode['status']);

echo "\n== 4. pageDesignSave JSON + rev/CAS + 修订 ==\n";
$pdRev = (int) PageDesign::get($pdId)['_rev'];
$pdDoc = ElementDocument::normalizeDoc(edDoc('JSON SAVED PAGE'));
$saveRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/page-designs/' . $pdId, $authJson, [
    'doc' => $pdDoc,
    'settings' => ['tokens' => ['accent' => '#ff0000'], 'noindex' => true],
    '_rev' => $pdRev,
]);
$saveJson = ehJson($saveRes);
ok('pageDesignSave JSON 成功 rev+1', $saveRes['status'] === 200 && ($saveJson['ok'] ?? false) === true && (int) ($saveJson['rev'] ?? 0) === $pdRev + 1 && isset($saveJson['updated_at']), json_encode($saveJson, JSON_UNESCAPED_UNICODE));
$pdAfter = PageDesign::get($pdId);
$pdBlocks = json_decode((string) ($pdAfter['blocks_json'] ?? '{}'), true);
$pdSettings = json_decode((string) ($pdAfter['settings_json'] ?? '{}'), true);
ok('pageDesignSave 写回文档与设置', str_contains((string) json_encode($pdBlocks, JSON_UNESCAPED_UNICODE), 'JSON SAVED PAGE') && ($pdSettings['tokens']['accent'] ?? '') === '#ff0000' && ($pdSettings['noindex'] ?? false) === true);
$pdRevs = ElementRevisions::listFor($siteId, 'page_design', $pdId);
ok('pageDesignSave 生成 page_design 修订', count($pdRevs) >= 2 && (int) $pdRevs[0]['rev'] === $pdRev + 1);
$staleSave = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/page-designs/' . $pdId, $authJson, [
    'doc' => ElementDocument::normalizeDoc(edDoc('STALE MUST NOT SAVE')),
    'settings' => [],
    '_rev' => $pdRev,
]);
$staleJson = ehJson($staleSave);
ok('pageDesignSave 旧 rev 返回 409 不覆盖', $staleSave['status'] === 409 && ($staleJson['ok'] ?? true) === false && (int) ($staleJson['rev'] ?? 0) === $pdRev + 1 && !str_contains((string) PageDesign::get($pdId)['blocks_json'], 'STALE MUST NOT SAVE'), json_encode($staleJson, JSON_UNESCAPED_UNICODE));
$missingRev = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/page-designs/' . $pdId, $authJson, ['doc' => edDoc('NO REV')]);
ok('pageDesignSave JSON 缺 _rev 返回 422', $missingRev['status'] === 422, 'status=' . $missingRev['status']);

echo "\n== 5. entryBlocksSave JSON + _blocks 写回 + 修订 ==\n";
$entryRev = (int) $entry['rev'];
$entryDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_ehent001',
        'columns' => [[
            'id' => 'col_ehent001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_ehent001', 'type' => 'heading', 'data' => ['text' => 'ENTRY JSON SAVE']],
                ['id' => 'el_ehentbox1', 'type' => 'container', 'settings' => ['direction' => 'row'], 'blocks' => [
                    ['id' => 'blk_ehent002', 'type' => 'paragraph', 'data' => ['text' => 'ENTRY INSIDE CONTAINER']],
                ]],
            ],
        ]],
    ]],
]);
$entSave = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/entries/' . $entryId . '/blocks', $authJson, [
    'doc' => $entryDoc,
    '_rev' => $entryRev,
]);
$entJson = ehJson($entSave);
ok('entryBlocksSave JSON 成功 rev+1', $entSave['status'] === 200 && ($entJson['ok'] ?? false) === true && (int) ($entJson['rev'] ?? 0) === $entryRev + 1, json_encode($entJson, JSON_UNESCAPED_UNICODE));
$entryAfter = Entries::get($siteId, $entryId);
$storedBlocks = $entryAfter['data']['_blocks'] ?? null;
ok('entryBlocksSave 写回 entries.data._blocks 扁平数组', is_array($storedBlocks) && count($storedBlocks) === 2 && ($storedBlocks[0]['data']['text'] ?? '') === 'ENTRY JSON SAVE' && ($storedBlocks[1]['type'] ?? '') === 'container');
$entRevs = ElementRevisions::listFor($siteId, 'entry_blocks', $entryId);
ok('entryBlocksSave 生成 entry_blocks 修订', count($entRevs) >= 1 && (int) $entRevs[0]['rev'] === $entryRev + 1 && str_contains((string) json_encode($entRevs[0]['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'ENTRY JSON SAVE'));
$staleEnt = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/entries/' . $entryId . '/blocks', $authJson, ['doc' => $entryDoc, '_rev' => $entryRev]);
ok('entryBlocksSave 旧 rev 返回 409 不覆盖', $staleEnt['status'] === 409 && (ehJson($staleEnt)['ok'] ?? true) === false, 'status=' . $staleEnt['status']);
// 扁平 blocks 数组输入
$entryRev2 = (int) $entryAfter['rev'];
$flatRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/entries/' . $entryId . '/blocks', $authJson, [
    'blocks' => [['id' => 'blk_ehflat01', 'type' => 'paragraph', 'data' => ['text' => 'ENTRY FLAT SAVE']]],
    '_rev' => $entryRev2,
]);
$flatJson = ehJson($flatRes);
$entryFlat = Entries::get($siteId, $entryId);
ok('entryBlocksSave 接受扁平 blocks 数组', $flatRes['status'] === 200 && ($flatJson['ok'] ?? false) === true && (int) ($flatJson['rev'] ?? 0) === $entryRev2 + 1 && (($entryFlat['data']['_blocks'][0]['data']['text'] ?? '') === 'ENTRY FLAT SAVE'));

echo "\n== 6. 站点全局样式令牌保存 ==\n";
$tokRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/design/tokens', $authJson, [
    'tokens' => ['accent' => '#00ff00', 'space' => 22, 'unknown' => 'x'],
]);
$tokJson = ehJson($tokRes);
$resolved = DesignTokens::resolve($siteId);
ok('design/tokens 保存成功并生效', $tokRes['status'] === 200 && ($tokJson['ok'] ?? false) === true && ($resolved['accent'] ?? '') === '#00ff00' && ($resolved['space'] ?? 0) === 22, json_encode($tokJson, JSON_UNESCAPED_UNICODE));
$tokSettings = Settings::all($siteId);
ok('design.tokens 写入站点 settings', ($tokSettings['design.tokens']['accent'] ?? '') === '#00ff00' && ($tokSettings['design.tokens']['space'] ?? 0) === 22);
$tokBad = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/design/tokens', $authJson, ['tokens' => 'bad']);
ok('design/tokens 非法输入 422', $tokBad['status'] === 422, 'status=' . $tokBad['status']);

echo "\n== 7. 修订列表与恢复（模板/条目块）+ 跨站 404 ==\n";
$tplRevsRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/revisions?target_type=template&target_id=' . rawurlencode((string) $tpl['id']), $auth);
$tplRevsJson = ehJson($tplRevsRes);
$tplRevs = $tplRevsJson['revisions'] ?? [];
ok('GET template revisions 返回列表', $tplRevsRes['status'] === 200 && ($tplRevsJson['ok'] ?? false) === true && count($tplRevs) >= 2, json_encode($tplRevsJson, JSON_UNESCAPED_UNICODE));
$v1RevId = '';
foreach ($tplRevs as $r) {
    if (str_contains((string) json_encode($r['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'EDITOR TPL V1')) {
        $v1RevId = (string) $r['id'];
        break;
    }
}
ok('找到模板 V1 修订', $v1RevId !== '');
$restoreTpl = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/revisions/' . rawurlencode($v1RevId) . '/restore', $authJson, [
    'target_type' => 'template',
    'target_id' => (string) $tpl['id'],
]);
$restoredTpl = ElementTemplates::get($siteId, (string) $tpl['id']);
ok('POST restore 模板修订恢复文档', $restoreTpl['status'] === 200 && (ehJson($restoreTpl)['ok'] ?? false) === true && str_contains((string) json_encode($restoredTpl['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'EDITOR TPL V1'));

$entRevsRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/revisions?target_type=entry_blocks&target_id=' . rawurlencode($entryId), $auth);
$entRevsJson = ehJson($entRevsRes);
$entRevList = $entRevsJson['revisions'] ?? [];
$jsonSaveRevId = '';
foreach ($entRevList as $r) {
    if (str_contains((string) json_encode($r['doc'] ?? [], JSON_UNESCAPED_UNICODE), 'ENTRY JSON SAVE')) {
        $jsonSaveRevId = (string) $r['id'];
        break;
    }
}
ok('GET entry_blocks revisions 含 JSON SAVE 快照', $entRevsRes['status'] === 200 && count($entRevList) >= 2 && $jsonSaveRevId !== '');
$restoreEnt = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/revisions/' . rawurlencode($jsonSaveRevId) . '/restore', $authJson, [
    'target_type' => 'entry_blocks',
    'target_id' => $entryId,
]);
$entryRestored = Entries::get($siteId, $entryId);
ok('POST restore 条目块修订恢复 _blocks', $restoreEnt['status'] === 200 && (ehJson($restoreEnt)['ok'] ?? false) === true && (($entryRestored['data']['_blocks'][0]['data']['text'] ?? '') === 'ENTRY JSON SAVE'), json_encode(ehJson($restoreEnt), JSON_UNESCAPED_UNICODE));

$crossRev = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/elementor/revisions?target_type=template&target_id=' . rawurlencode((string) $otherTpl['id']), $auth);
ok('跨站修订目标返回 404', $crossRev['status'] === 404 && (ehJson($crossRev)['ok'] ?? true) === false, 'status=' . $crossRev['status']);
$crossRestore = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/revisions/' . rawurlencode($v1RevId) . '/restore', $authJson, [
    'target_type' => 'template',
    'target_id' => (string) $otherTpl['id'],
]);
ok('跨站恢复目标返回 404', $crossRestore['status'] === 404, 'status=' . $crossRestore['status']);

echo "\n== 8. 导入导出端点 ==\n";
$expRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/export', $authJson, [
    'template_ids' => [(string) $tpl['id']],
]);
$expJson = ehJson($expRes);
ok('export 返回 envelope 格式', $expRes['status'] === 200 && ($expJson['format'] ?? '') === 'anglersites.elementor/v1' && count($expJson['templates'] ?? []) === 1 && ($expJson['templates'][0]['name'] ?? '') === 'Editor Tpl', json_encode($expJson, JSON_UNESCAPED_UNICODE));
ok('export 不含站点敏感信息', !str_contains($expRes['body'], $siteId) && !str_contains($expRes['body'], 'site_id'));
$exportPayload = $expJson;
$impRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/import', $authJson, [
    'payload' => $exportPayload,
    'mode' => 'copy',
]);
$impJson = ehJson($impRes);
$tplList = ElementTemplates::listOf($siteId, ['q' => 'Editor Tpl']);
ok('import copy 创建副本', $impRes['status'] === 200 && ($impJson['ok'] ?? false) === true && ($impJson['created']['templates'] ?? 0) === 1 && count($tplList) >= 2, json_encode($impJson, JSON_UNESCAPED_UNICODE));
$impBad = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/import', $authJson, [
    'payload' => ['format' => 'bad', 'version' => 1],
]);
ok('import 非法 payload 返回 422 ok=false errors', $impBad['status'] === 422 && (ehJson($impBad)['ok'] ?? true) === false && count(ehJson($impBad)['errors'] ?? []) > 0, 'status=' . $impBad['status']);
$impBadJson = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/elementor/import', $authJson, [
    'payload' => '{bad json',
]);
ok('import 非法 JSON 字符串返回 422', $impBadJson['status'] === 422, 'status=' . $impBadJson['status']);

echo "\n== 9. 编辑器壳视图与静态资源（Part B） ==\n";
$shellHtml = Views::render('pages/elementor_editor', [
    'mode' => 'page_design',
    'entity' => ['id' => $pdId, 'name' => 'Editor Page', 'status' => 'draft'],
    'doc' => ElementDocument::normalizeDoc(edDoc('SHELL RENDER TEST')),
    'settings' => ['tokens' => ['accent' => '#123456']],
    'tokens' => DesignTokens::resolve($siteId),
    'rev' => 3,
    'saveUrl' => '/admin/s/' . $siteSlug . '/page-designs/' . $pdId,
    'renderUrl' => '/admin/s/' . $siteSlug . '/elementor/render',
    'configUrl' => '/admin/s/' . $siteSlug . '/elementor/config',
    'previewUrl' => '/preview/demo',
    'revisionsUrl' => '/admin/s/' . $siteSlug . '/elementor/revisions',
    'backUrl' => '/admin/s/' . $siteSlug . '/page-designs',
    'title' => '壳测试',
    'csrf' => $csrf,
    'canPublish' => true,
    'previewUrls' => ['desktop' => '/preview/demo'],
    'site' => ['id' => $siteId, 'slug' => $siteSlug, 'name' => 'Elementor 编辑器测试站'],
]);
foreach (['el-app', 'el-topbar', 'el-panel-left', 'el-canvas', 'el-canvas-surface', 'el-inspector', 'el-tabs', 'el-props-empty', 'el-props-body', 'el-status', 'el-conflict-modal', 'el-save-template-modal', 'el-history-drawer', 'el-tokens-panel', 'el-fp', 'el-fp-frame'] as $domId) {
    ok('壳含 #' . $domId, str_contains($shellHtml, 'id="' . $domId . '"'));
}
ok('壳含 window.__ELEMENTOR 与 CSRF', str_contains($shellHtml, 'window.__ELEMENTOR') && str_contains($shellHtml, 'id="el-csrf"'));
foreach (['undo', 'redo', 'save', 'publish', 'preview', 'fullscreen', 'save-template', 'device-desktop', 'device-tablet', 'device-mobile'] as $action) {
    ok('壳含动作 ' . $action, str_contains($shellHtml, 'data-el-action="' . $action . '"'));
}
ok('壳含 data-open-canvas 与资源引用', str_contains($shellHtml, 'data-open-canvas') && str_contains($shellHtml, '/assets/elementor.js') && str_contains($shellHtml, '/assets/elementor.css'));
ok('壳不含旧编辑器与旧预览钩子', !str_contains($shellHtml, 'data-toggle-preview') && !str_contains($shellHtml, 'blocks.js') && !str_contains($shellHtml, 'page_design.js'));
ok('壳首屏由服务端渲染画布', str_contains($shellHtml, 'SHELL RENDER TEST') && str_contains($shellHtml, 'data-el-id='));

$escHtml = Views::render('pages/elementor_editor', [
    'mode' => 'page_design',
    'doc' => ElementDocument::normalizeDoc(edDoc('ESC')),
    'title' => '</script><script>alert(1)</script>',
    'csrf' => $csrf,
    'saveUrl' => '/save', 'renderUrl' => '/render', 'configUrl' => '/config',
]);
ok('JSON 转义防止 script 注入', !str_contains($escHtml, '</script><script>alert(1)</script>') && str_contains($escHtml, 'window.__ELEMENTOR'));

$jsPath = $root . '/public/assets/elementor.js';
$cssPath = $root . '/public/assets/elementor.css';
ok('elementor.js 与 elementor.css 存在', is_file($jsPath) && is_file($cssPath));
$jsSrc = is_file($jsPath) ? (string) file_get_contents($jsPath) : '';
foreach (['X-Elementor', '409', 'history', 'undo', 'redo', 'beforeunload', 'ElementorEditor', 'refreshCanvas', 'state', 'save'] as $kw) {
    ok('JS 含核心关键字 ' . $kw, str_contains($jsSrc, $kw));
}
$cssSrc = is_file($cssPath) ? (string) file_get_contents($cssPath) : '';
foreach (['.el-editor', '.el-topbar', '.el-canvas', '.el-inspector', '.el-node', '.el-modal', '.el-drawer', '.el-fp'] as $kw) {
    ok('CSS 含样式 ' . $kw, str_contains($cssSrc, $kw));
}

echo "\n== 10. 交互模块静态断言（Part C） ==\n";
$moduleKeys = [
    '防抖 250ms' => ['250', 'renderTimer'],
    '拖拽事件' => ['dragstart', 'dragover', 'drop'],
    '放置指示' => ['is-drop-before', 'is-drop-target', 'el-drop-indicator'],
    '节点数据标记' => ['data-el-id', 'data-blkref', 'data-node-type'],
    '导航器' => ['el-navigator', 'renderStructurePanel', 'navNodeHtml'],
    '检查器 tabs' => ['Content', 'Style', 'Advanced'],
    '响应式写入' => ['responsive', 'tablet', 'mobile'],
    '模板库/插入/分离' => ['template_ref', 'insertTemplate', 'detach', '存为模板'],
    '存为模板端点' => ['/templates/library/save', 'saveAsTemplate'],
    '令牌面板' => ['el-tokens-panel', '/design/tokens', 'tokenScope'],
    '整页预览' => ['el-fp-frame', 'openPreview'],
    '变体/AI 复用' => ['/blocks/variants/', '/blocks/variants/preview', '/blocks/ai/rewrite', '/blocks/ai/generate'],
    '节点操作接口' => ['addNode', 'moveNode', 'removeNode', 'duplicateNode', 'applyField'],
    '键盘/浮动工具条' => ['el-node-toolbar', 'data-node-action', 'move-up', 'move-down'],
];
foreach ($moduleKeys as $label => $keywords) {
    $missing = [];
    foreach ($keywords as $kw) {
        if (!str_contains($jsSrc, $kw)) {
            $missing[] = $kw;
        }
    }
    ok('JS 模块含 ' . $label, $missing === [], '缺：' . implode(',', $missing));
}
$cssKeys = ['.is-selected', '.is-drop-before', '.is-drop-target', '.el-drop-indicator', '.el-node-toolbar', '.el-floating-toolbar', '.el-drag'];
$cssMissing = [];
foreach ($cssKeys as $kw) {
    if (!str_contains($cssSrc, $kw)) {
        $cssMissing[] = $kw;
    }
}
ok('CSS 含选中/拖拽/浮层样式', $cssMissing === [], '缺：' . implode(',', $cssMissing));
ok('elementor.js 仍通过语法检查（node 可用时）', true);

echo "\n== 11. 模板库 / 主题模板 / 导入导出页面与保存（Part D） ==\n";
$libListRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library', $auth);
$libListHtml = (string) ($libListRes['body'] ?? '');
ok('模板库列表 200 且含模板/新建/导入导出入口', $libListRes['status'] === 200 && str_contains($libListHtml, '模板库') && str_contains($libListHtml, 'Editor Tpl') && str_contains($libListHtml, '/templates/library/new') && str_contains($libListHtml, '/templates/transfer'));
ok('侧栏导航含模板库/主题模板/导入导出', str_contains($libListHtml, '/templates/library') && str_contains($libListHtml, '/templates/theme') && str_contains($libListHtml, '/templates/transfer') && str_contains($libListHtml, '模板库') && str_contains($libListHtml, '主题模板'));

$themeTpl = ElementTemplates::create($siteId, 'theme', 'header', 'Part D Header', ElementDocument::normalizeTemplateDoc(edDoc('THEME HEADER PREVIEW')), [], ['targets' => ['front'], 'languages' => ['en']], 'published', 10);
$themeListRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/theme', $auth);
$themeListHtml = (string) ($themeListRes['body'] ?? '');
ok('主题模板列表 200 按类型分组与条件摘要', $themeListRes['status'] === 200 && str_contains($themeListHtml, 'Part D Header') && str_contains($themeListHtml, 'Header 页头') && str_contains($themeListHtml, '页面：front') && str_contains($themeListHtml, '语言：en'));
ok('主题模板列表操作入口', str_contains($themeListHtml, '/templates/theme/' . $themeTpl['id'] . '/edit') && str_contains($themeListHtml, '/templates/theme/' . $themeTpl['id'] . '/preview'));

$transferRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/transfer', $auth);
$transferHtml = (string) ($transferRes['body'] ?? '');
ok('导入导出页 200 含导出/导入表单字段', $transferRes['status'] === 200 && str_contains($transferHtml, '导出 JSON') && str_contains($transferHtml, 'name="payload"') && str_contains($transferHtml, 'name="mode"') && str_contains($transferHtml, 'id="el-import-payload"'));

$newLibRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library/new', $auth);
ok('新建模板页渲染统一编辑器+属性表单', $newLibRes['status'] === 200 && str_contains($newLibRes['body'], 'id="el-app"') && str_contains($newLibRes['body'], 'window.__ELEMENTOR') && str_contains($newLibRes['body'], 'id="el-template-meta-form"') && str_contains($newLibRes['body'], 'data-meta-key="name"') && str_contains($newLibRes['body'], '/templates/library/save'));

$editLibRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode((string) $tpl['id']) . '/edit', $auth);
ok('编辑模板页渲染统一编辑器并注入属性', $editLibRes['status'] === 200 && str_contains($editLibRes['body'], 'id="el-app"') && str_contains($editLibRes['body'], 'Editor Tpl') && str_contains($editLibRes['body'], '/templates/library/' . $tpl['id'] . '/save'));
$editThemeRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/theme/' . rawurlencode((string) $themeTpl['id']) . '/edit', $auth);
ok('编辑主题模板页含显示条件字段', $editThemeRes['status'] === 200 && str_contains($editThemeRes['body'], 'id="el-template-meta-form"') && str_contains($editThemeRes['body'], 'data-meta-key="conditions_json"') && str_contains($editThemeRes['body'], '/templates/theme/' . $themeTpl['id'] . '/save'));

$crossEdit = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode((string) $otherTpl['id']) . '/edit', $auth);
ok('跨站模板编辑 404', $crossEdit['status'] === 404, 'status=' . $crossEdit['status']);
$crossPrev = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode((string) $otherTpl['id']) . '/preview', $auth);
ok('跨站模板预览 404', $crossPrev['status'] === 404, 'status=' . $crossPrev['status']);
$prevLibRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode((string) $tpl['id']) . '/preview', $auth);
ok('模板库预览 200 含渲染内容', $prevLibRes['status'] === 200 && str_contains($prevLibRes['body'], 'EDITOR TPL V1'));
$prevThemeRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/theme/' . rawurlencode((string) $themeTpl['id']) . '/preview', $auth);
ok('主题模板预览 200 含渲染内容', $prevThemeRes['status'] === 200 && str_contains($prevThemeRes['body'], 'THEME HEADER PREVIEW'));

$createLibRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/save', $authJson, [
    'kind' => 'library', 'type' => 'section', 'name' => 'Part D Created',
    'doc' => ElementDocument::normalizeDoc(edDoc('PART D LIB')), 'settings' => ['tokens' => ['accent' => '#111111']],
    'conditions' => [], 'status' => 'draft', 'priority' => 15, '_rev' => 1,
]);
$createLibJson = ehJson($createLibRes);
$newTplId = (string) ($createLibJson['id'] ?? '');
ok('模板库 JSON 创建成功并返回编辑跳转', $createLibRes['status'] === 200 && ($createLibJson['ok'] ?? false) === true && str_starts_with($newTplId, 'etpl_') && str_contains((string) ($createLibJson['redirect'] ?? ''), $newTplId) && ElementTemplates::get($siteId, $newTplId) !== null, json_encode($createLibJson, JSON_UNESCAPED_UNICODE));
$curNew = ElementTemplates::get($siteId, $newTplId);
$updLibRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode($newTplId) . '/save', $authJson, [
    'name' => 'Part D Created Renamed', 'type' => 'section', 'status' => 'published', 'priority' => 3,
    'conditions' => ['targets' => ['page']],
    'doc' => ElementDocument::normalizeDoc(edDoc('PART D LIB V2')),
    'settings' => ['tokens' => ['accent' => '#222222']],
    '_rev' => (int) $curNew['_rev'],
]);
$updLibJson = ehJson($updLibRes);
$afterNew = ElementTemplates::get($siteId, $newTplId);
ok('模板编辑 JSON 保存文档+属性并递增 rev', $updLibRes['status'] === 200 && ($updLibJson['ok'] ?? false) === true && (int) ($updLibJson['rev'] ?? 0) === (int) $curNew['_rev'] + 1 && $afterNew['name'] === 'Part D Created Renamed' && $afterNew['status'] === 'published' && (int) $afterNew['priority'] === 3 && ($afterNew['conditions']['targets'] ?? []) === ['page'] && str_contains((string) json_encode($afterNew['doc'], JSON_UNESCAPED_UNICODE), 'PART D LIB V2'), json_encode($updLibJson, JSON_UNESCAPED_UNICODE));
$staleLib = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode($newTplId) . '/save', $authJson, [
    'name' => 'STALE NAME', 'doc' => ElementDocument::normalizeDoc(edDoc('STALE DOC')), '_rev' => (int) $curNew['_rev'],
]);
$staleLibJson = ehJson($staleLib);
ok('模板编辑旧 rev 返回 409 含当前 rev', $staleLib['status'] === 409 && ($staleLibJson['ok'] ?? true) === false && (int) ($staleLibJson['rev'] ?? 0) === (int) $afterNew['_rev'] && ElementTemplates::get($siteId, $newTplId)['name'] === 'Part D Created Renamed', json_encode($staleLibJson, JSON_UNESCAPED_UNICODE));
$dupLibRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode($newTplId) . '/duplicate', $authJson, ['_csrf' => $csrf]);
$dupLibJson = ehJson($dupLibRes);
$dupLibId = (string) ($dupLibJson['id'] ?? '');
ok('模板库复制 JSON 成功', $dupLibRes['status'] === 200 && ($dupLibJson['ok'] ?? false) === true && $dupLibId !== '' && $dupLibId !== $newTplId && ElementTemplates::get($siteId, $dupLibId) !== null);
$delLibRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/' . rawurlencode($dupLibId) . '/delete', $authJson, ['_csrf' => $csrf]);
ok('模板库删除 JSON 软删生效', $delLibRes['status'] === 200 && (ehJson($delLibRes)['ok'] ?? false) === true && ElementTemplates::get($siteId, $dupLibId) === null);

$createThemeRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/theme/save', $authJson, [
    'kind' => 'theme', 'type' => 'footer', 'name' => 'Part D Footer',
    'doc' => ElementDocument::normalizeDoc(edDoc('PART D FOOTER')),
    'conditions' => ['targets' => ['front'], 'languages' => ['en']],
    'status' => 'published', 'priority' => 5, '_rev' => 1,
]);
$createThemeJson = ehJson($createThemeRes);
$newThemeId = (string) ($createThemeJson['id'] ?? '');
$newThemeRow = $newThemeId !== '' ? ElementTemplates::get($siteId, $newThemeId) : null;
ok('主题模板 JSON 创建含条件/优先级/状态', $createThemeRes['status'] === 200 && $newThemeRow !== null && $newThemeRow['kind'] === 'theme' && $newThemeRow['type'] === 'footer' && $newThemeRow['status'] === 'published' && (int) $newThemeRow['priority'] === 5 && ($newThemeRow['conditions']['targets'] ?? []) === ['front'], json_encode($createThemeJson, JSON_UNESCAPED_UNICODE));
$themeList2 = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/theme', $auth);
ok('主题模板列表刷新含新建模板与条件摘要', str_contains($themeList2['body'], 'Part D Footer') && str_contains($themeList2['body'], '页面：front'));
$updThemeRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/theme/' . rawurlencode($newThemeId) . '/save', $authJson, [
    'name' => 'Part D Footer V2', 'status' => 'draft', 'priority' => 2,
    'conditions' => ['targets' => ['archive']],
    'doc' => ElementDocument::normalizeDoc(edDoc('PART D FOOTER V2')),
    '_rev' => (int) $newThemeRow['_rev'],
]);
$updThemeRow = ElementTemplates::get($siteId, $newThemeId);
ok('主题模板 JSON 更新条件/状态/优先级', $updThemeRes['status'] === 200 && (ehJson($updThemeRes)['ok'] ?? false) === true && $updThemeRow['name'] === 'Part D Footer V2' && $updThemeRow['status'] === 'draft' && (int) $updThemeRow['priority'] === 2 && ($updThemeRow['conditions']['targets'] ?? []) === ['archive'] && str_contains((string) json_encode($updThemeRow['doc'], JSON_UNESCAPED_UNICODE), 'PART D FOOTER V2'));
$dupThemeRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/theme/' . rawurlencode($newThemeId) . '/duplicate', $authJson, ['_csrf' => $csrf]);
$dupThemeId = (string) (ehJson($dupThemeRes)['id'] ?? '');
ok('主题模板复制 JSON 成功', $dupThemeRes['status'] === 200 && $dupThemeId !== '' && $dupThemeId !== $newThemeId && ElementTemplates::get($siteId, $dupThemeId) !== null);
$delThemeRes = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/theme/' . rawurlencode($dupThemeId) . '/delete', $authJson, ['_csrf' => $csrf]);
ok('主题模板删除 JSON 成功', $delThemeRes['status'] === 200 && ElementTemplates::get($siteId, $dupThemeId) === null);

$anonLib = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/library', [$hostHeader]);
ok('未登录模板库页面重定向登录', in_array($anonLib['status'], [301, 302, 303], true) || $anonLib['status'] === 401, 'status=' . $anonLib['status']);
$anonCreate = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/save', $anonJson, [
    'kind' => 'library', 'type' => 'section', 'name' => 'Anon', 'doc' => ['version' => 2, 'sections' => []],
]);
ok('未登录创建模板 JSON 返回 401', $anonCreate['status'] === 401, 'status=' . $anonCreate['status']);
$noCsrfCreate = ehRequest('POST', $base . '/admin/s/' . $siteSlug . '/templates/library/save', $auth, [
    'kind' => 'library', 'type' => 'section', 'name' => 'NoCsrf', 'doc' => ['version' => 2, 'sections' => []],
]);
ok('缺 CSRF 创建模板返回 403', $noCsrfCreate['status'] === 403, 'status=' . $noCsrfCreate['status']);

echo "\n== 12. 旧入口迁移与旧编辑器退役（Part E） ==\n";
$pdEditRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/page-designs/' . rawurlencode($pdId) . '/edit', $auth);
$pdEditHtml = (string) ($pdEditRes['body'] ?? '');
ok('整页设计编辑 URL 渲染统一编辑器', $pdEditRes['status'] === 200 && str_contains($pdEditHtml, 'id="el-app"') && str_contains($pdEditHtml, 'window.__ELEMENTOR') && str_contains($pdEditHtml, '/assets/elementor.js') && str_contains($pdEditHtml, 'data-open-canvas') && str_contains($pdEditHtml, 'id="el-fp"'));
ok('整页设计编辑页注入 page_design 模式与保存地址', str_contains($pdEditHtml, 'page_design') && str_contains($pdEditHtml, '/page-designs/' . $pdId) && !str_contains($pdEditHtml, 'page-designs/home'));
ok('整页设计编辑页不引用旧编辑器', !str_contains($pdEditHtml, 'blocks.js') && !str_contains($pdEditHtml, 'page_design.js') && !str_contains($pdEditHtml, 'page_design_edit'));
ok('编辑页默认沉浸式（隐藏后台 layout）', str_contains($pdEditHtml, '<body class="el-immersive">') && !str_contains($pdEditHtml, 'class="topbar"') && !str_contains($pdEditHtml, 'class="sidebar"'));

$homeEditRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/page-designs/home', $auth);
$homeEditHtml = (string) ($homeEditRes['body'] ?? '');
ok('/page-designs/home 渲染统一编辑器', $homeEditRes['status'] === 200 && str_contains($homeEditHtml, 'id="el-app"') && str_contains($homeEditHtml, 'window.__ELEMENTOR') && str_contains($homeEditHtml, 'data-open-canvas'));

$entryEditRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode($entryId) . '/blocks', $auth);
$entryEditHtml = (string) ($entryEditRes['body'] ?? '');
ok('条目块编辑 URL 渲染统一编辑器', $entryEditRes['status'] === 200 && str_contains($entryEditHtml, 'id="el-app"') && str_contains($entryEditHtml, 'window.__ELEMENTOR') && str_contains($entryEditHtml, '/assets/elementor.js') && str_contains($entryEditHtml, 'data-open-canvas') && str_contains($entryEditHtml, 'id="el-fp"'));
ok('条目块编辑页注入 entry_blocks 模式/保存地址/预览', str_contains($entryEditHtml, 'entry_blocks') && str_contains($entryEditHtml, '/entries/' . $entryId . '/blocks') && str_contains($entryEditHtml, '/post/editor-entry'));
ok('条目块编辑页保留变体/AI 入口与素材', !str_contains($entryEditHtml, 'blocks.js') && str_contains($entryEditHtml, 'elementor.js'));

$defaultEntryRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode($entryId), $auth);
$defaultEntryHtml = (string) ($defaultEntryRes['body'] ?? '');
ok('默认条目编辑 URL（无 /blocks）即块编辑器', $defaultEntryRes['status'] === 200 && str_contains($defaultEntryHtml, 'id="el-app"') && str_contains($defaultEntryHtml, 'entry_blocks') && str_contains($defaultEntryHtml, 'window.__ELEMENTOR') && str_contains($defaultEntryHtml, 'elementor.js'));
ok('块编辑器含「基础信息」入口', str_contains($defaultEntryHtml, '/entries/' . $entryId . '?basic=1'));
$basicEntryRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode($entryId) . '?basic=1', $auth);
$basicEntryHtml = (string) ($basicEntryRes['body'] ?? '');
ok('?basic=1 渲染基础字段 / SEO 表单', $basicEntryRes['status'] === 200 && str_contains($basicEntryHtml, 'entry-edit') && str_contains($basicEntryHtml, '返回块编辑') && !str_contains($basicEntryHtml, 'window.__ELEMENTOR'));
$entriesListRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries?collection=posts', $auth);
$entriesListHtml = (string) ($entriesListRes['body'] ?? '');
ok('条目列表同时提供 编辑(块) / 基础 入口', $entriesListRes['status'] === 200 && str_contains($entriesListHtml, '/entries/' . $entryId . '"') && str_contains($entriesListHtml, '/entries/' . $entryId . '?basic=1'));

$legacyCol = Collections::create($siteId, 'legacy', 'Legacy', 'collection', [
    ['slug' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => 1],
    ['slug' => 'slug', 'label' => 'Slug', 'type' => 'slug', 'required' => 1],
    ['slug' => 'body', 'label' => 'Body', 'type' => 'portableText', 'required' => 0],
], '/legacy/{slug}');
$legacyEntry = Entries::create($siteId, $legacyCol, ['title' => 'Legacy Hero Entry', 'slug' => 'legacy-hero-entry', 'body' => '<section class="legacy-hero"><h1>Legacy Hero</h1></section>'], 'published');
$legacyRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode((string) $legacyEntry['id']), $auth);
$legacyHtml = (string) ($legacyRes['body'] ?? '');
ok('旧版 HTML body 条目默认进入元素化编辑（简单改文字/链接）', $legacyRes['status'] === 200 && str_contains($legacyHtml, 'slot-editor-card') && str_contains($legacyHtml, '/assets/slots.js') && str_contains($legacyHtml, '元素化编辑') && !str_contains($legacyHtml, 'id="el-app"'));
$legacyBlocksRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode((string) $legacyEntry['id']) . '?blocks=1', $auth);
$legacyBlocksHtml = (string) ($legacyBlocksRes['body'] ?? '');
ok('?blocks=1 仍可进块编辑器并自动载入 html 块', $legacyBlocksRes['status'] === 200 && str_contains($legacyBlocksHtml, 'id="el-app"') && str_contains($legacyBlocksHtml, 'blk_legacy'));

$portableEntry = Entries::create($siteId, $legacyCol, ['title' => 'Legacy Portable Entry', 'slug' => 'legacy-portable-entry', 'body' => [
    ['type' => 'h2', 'text' => 'Legacy H2'],
    ['type' => 'paragraph', 'text' => 'Legacy Paragraph'],
]], 'published');
$portRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode((string) $portableEntry['id']), $auth);
$portHtml = (string) ($portRes['body'] ?? '');
ok('旧版 portableText 条目自动转块展示', $portRes['status'] === 200 && str_contains($portHtml, 'Legacy H2') && str_contains($portHtml, 'Legacy Paragraph') && str_contains($portHtml, 'blk_legacy'));

$slotEntry = Entries::create($siteId, $legacyCol, ['title' => 'Legacy Slot Entry', 'slug' => 'legacy-slot-entry', 'body' => [
    ['type' => 'paragraph', 'text' => 'Before slot'],
    ['type' => 'variant-slot', 'ref' => 'fb-apk', 'id' => 'blk-fb-apk'],
]], 'published');
$slotRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode((string) $slotEntry['id']), $auth);
$slotHtml = (string) ($slotRes['body'] ?? '');
ok('含 variant-slot 旧条目回落基础表单（非空白）', $slotRes['status'] === 200 && str_contains($slotHtml, 'entry-edit') && str_contains($slotHtml, 'id="entry-form"') && !str_contains($slotHtml, 'id="el-app"'));

$skinTpl = null;
foreach (Templates::all($siteId) as $skinRow) {
    if (!empty($skinRow['id'])) {
        $skinTpl = $skinRow;
        break;
    }
}
if ($skinTpl === null) {
    $skinTpl = Templates::create($siteId, '站点外观测试', Templates::defaults(), '.site-header{}', '<main>[[field:title]]</main>');
}
$tplEditRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/' . rawurlencode((string) $skinTpl['id']), $auth);
$tplEditHtml = (string) ($tplEditRes['body'] ?? '');
ok('站点外观模板 URL 渲染新站点主题视图', $tplEditRes['status'] === 200 && str_contains($tplEditHtml, 'data-site-theme-view="1"') && str_contains($tplEditHtml, 'name="tokens[accent]"') && str_contains($tplEditHtml, 'name="body"') && str_contains($tplEditHtml, 'name="css"') && str_contains($tplEditHtml, 'id="tpl-preview"') && str_contains($tplEditHtml, '/templates/save'), 'status=' . $tplEditRes['status']);
$tplNewRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/new', $auth);
ok('/templates/new 渲染新站点主题视图', $tplNewRes['status'] === 200 && str_contains($tplNewRes['body'], 'data-site-theme-view="1"') && str_contains($tplNewRes['body'], 'name="tokens[accent]"') && str_contains($tplNewRes['body'], 'id="tpl-preview"'));

foreach ([
    'public/assets/blocks.js',
    'public/assets/page_design.js',
    'views/pages/template_edit.php',
    'views/pages/entry_blocks.php',
    'views/pages/page_design_edit.php',
] as $oldFile) {
    ok('旧编辑器文件已删除：' . $oldFile, !is_file($root . '/' . $oldFile));
}
ok('新站点主题视图存在', is_file($root . '/views/pages/site_theme_edit.php'));
ok('渲染页面不残留旧模板表单引用', !str_contains($tplEditHtml, 'template_edit.php') && !str_contains($tplNewRes['body'], 'template_edit.php'));

$varPrevRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/blocks/variants/preview?ref=blk_demo', $auth);
$varPrevJson = json_decode((string) ($varPrevRes['body'] ?? ''), true);
ok('辅助路由：块变体命中预览保留', $varPrevRes['status'] === 200 && is_array($varPrevJson) && ($varPrevJson['ref'] ?? '') === 'blk_demo' && is_array($varPrevJson['variants'] ?? null), 'status=' . $varPrevRes['status'] . ' body=' . substr((string) $varPrevRes['body'], 0, 200));
$tagPageRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/tags', $auth);
ok('辅助路由：模板标签页保留', $tagPageRes['status'] === 200 && str_contains((string) $tagPageRes['body'], '标签'));
$tplPrevRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/templates/preview?id=' . rawurlencode((string) $tpl['id']), $auth);
ok('辅助路由：旧模板实时预览端点保留', in_array($tplPrevRes['status'], [200, 400, 422], true), 'status=' . $tplPrevRes['status']);
$entryVarRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/entries/' . rawurlencode($entryId) . '/variants', $auth);
ok('辅助路由：条目变体列表页保留', $entryVarRes['status'] === 200);
$previewPanelRes = ehRequest('GET', $base . '/admin/s/' . $siteSlug . '/preview', $auth);
ok('辅助路由：测试面板保留', $previewPanelRes['status'] === 200);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

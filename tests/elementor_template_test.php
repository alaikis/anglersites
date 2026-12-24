<?php
/**
 * 模板服务与通用修订测试（ElementTemplates / ElementRevisions）
 * 用法：php tests/elementor_template_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Auth.php';
require $root . '/app/Repo.php';
require $root . '/app/Blocks.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Templates.php';
require $root . '/app/ElementDocument.php';
require $root . '/app/DesignTokens.php';
require_once $root . '/app/ElementTemplates.php';
if (!is_file($root . '/app/ElementRevisions.php')) {
    fwrite(STDERR, "缺少 app/ElementRevisions.php（尚未实现）\n");
    exit(1);
}
require_once $root . '/app/ElementRevisions.php';
require_once $root . '/app/PageDesign.php';

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
require_once $root . '/app/Controllers/PublicSite.php';

Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/elementor_template_test.sqlite';
$src = $root . '/data/app.sqlite';
if (!is_file($src)) {
    fwrite(STDERR, "缺少开发库 {$src}，先跑迁移\n");
    exit(1);
}
copy($src, $dbCopy);
Db::init($dbCopy);

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
    } else {
        $fail++;
        $failures[] = $label;
        echo "  FAIL  {$label}" . ($hint !== '' ? "  [{$hint}]" : '') . "\n";
    }
}

function expectStatus(callable $fn, int $status, string $label): void
{
    try {
        $fn();
        ok($label, false, '未抛出 HttpError ' . $status);
    } catch (HttpError $e) {
        ok($label, $e->status === $status, 'status=' . $e->status . ' msg=' . $e->getMessage());
    }
}

function miniDoc(string $text): array
{
    return [
        'sections' => [[
            'id' => 'sec_doc00001',
            'settings' => [],
            'columns' => [[
                'id' => 'col_doc00001',
                'width' => 1,
                'blocks' => [[
                    'id' => 'blk_doc00001',
                    'type' => 'heading',
                    'data' => ['text' => $text],
                ]],
            ]],
        ]],
    ];
}

echo "== 1. library 四类型创建 + 字段规范化 ==\n";
$siteId = 'et_site_' . bin2hex(random_bytes(4));
$libTypes = ['page', 'section', 'container', 'widget'];
$libIds = [];
foreach ($libTypes as $i => $type) {
    $tpl = ElementTemplates::create(
        $siteId,
        'library',
        $type,
        'Lib ' . $type,
        miniDoc('LIB ' . $type),
        ['tokens' => ['accent' => '#112233']]
    );
    $libIds[$type] = $tpl['id'];
    ok("library/{$type} 创建", str_starts_with((string) $tpl['id'], 'etpl_') && $tpl['kind'] === 'library' && $tpl['type'] === $type && $tpl['name'] === 'Lib ' . $type);
    ok("library/{$type} doc 规范化", ($tpl['doc']['version'] ?? 0) === 2 && ($tpl['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'LIB ' . $type);
    ok("library/{$type} settings 清洗", ($tpl['settings']['tokens']['accent'] ?? '') === '#112233');
    ok("library/{$type} 默认 draft/priority 100/conditions 数组", $tpl['status'] === 'draft' && (int) $tpl['priority'] === 100 && $tpl['conditions'] === []);
}

echo "\n== 2. theme 六类型创建 + 条件/状态/优先级 ==\n";
$themeTypes = ['header', 'footer', 'single', 'archive', 'page', '404'];
$themeIds = [];
foreach ($themeTypes as $i => $type) {
    $tpl = ElementTemplates::create(
        $siteId,
        'theme',
        $type,
        'Theme ' . $type,
        miniDoc('THEME ' . $type),
        [],
        ['targets' => ['front', 'page'], 'languages' => ['en']],
        'published',
        10 + $i
    );
    $themeIds[$type] = $tpl['id'];
    ok("theme/{$type} 创建", $tpl['kind'] === 'theme' && $tpl['type'] === $type && $tpl['status'] === 'published' && (int) $tpl['priority'] === 10 + $i);
    ok("theme/{$type} 条件保留", ($tpl['conditions']['targets'] ?? []) === ['front', 'page'] && ($tpl['conditions']['languages'] ?? []) === ['en']);
}

echo "\n== 3. 列表/搜索/筛选 ==\n";
ok('listOf 返回全部 10 条', count(ElementTemplates::listOf($siteId)) === 10);
ok('按 kind=library 筛选 4 条', count(ElementTemplates::listOf($siteId, ['kind' => 'library'])) === 4);
ok('按 kind+type 筛选 1 条', count(ElementTemplates::listOf($siteId, ['kind' => 'theme', 'type' => 'single'])) === 1);
ok('按 status=published 筛选 6 条', count(ElementTemplates::listOf($siteId, ['status' => 'published'])) === 6);
ok('按搜索词筛选', count(ElementTemplates::listOf($siteId, ['q' => 'Lib section'])) === 1 && (ElementTemplates::listOf($siteId, ['q' => 'Lib section'])[0]['type'] ?? '') === 'section');

echo "\n== 4. 非法类型/状态 422 ==\n";
expectStatus(fn() => ElementTemplates::create($siteId, 'evil', 'section', 'x', miniDoc('x')), 422, '非法 kind 抛 422');
expectStatus(fn() => ElementTemplates::create($siteId, 'theme', 'section', 'x', miniDoc('x')), 422, '非法 kind/type 组合抛 422');
expectStatus(fn() => ElementTemplates::create($siteId, 'library', 'section', 'x', miniDoc('x'), [], [], 'live'), 422, '非法 status 抛 422');
expectStatus(fn() => ElementTemplates::create($siteId, 'library', 'section', 'x', ['sections' => array_fill(0, 101, ['id' => 'sec_over001', 'columns' => [['id' => 'col_over001', 'width' => 1, 'blocks' => []]]])]), 422, '超限 doc 抛 422');

echo "\n== 5. 站点隔离 ==\n";
$otherSite = 'et_other_' . bin2hex(random_bytes(4));
$sectionId = $libIds['section'];
ok('跨站 get 返回 null', ElementTemplates::get($otherSite, $sectionId) === null);
ok('跨站列表为空', ElementTemplates::listOf($otherSite) === []);
expectStatus(fn() => ElementTemplates::update($otherSite, $sectionId, ['name' => 'hack'], 1), 404, '跨站 update 抛 404');
expectStatus(fn() => ElementTemplates::remove($otherSite, $sectionId), 404, '跨站 remove 抛 404');
expectStatus(fn() => ElementTemplates::duplicate($otherSite, $sectionId), 404, '跨站 duplicate 抛 404');

echo "\n== 6. CAS 更新与冲突 ==\n";
$cur = ElementTemplates::get($siteId, $sectionId);
$upd = ElementTemplates::update($siteId, $sectionId, [
    'name' => 'Section Renamed',
    'doc' => miniDoc('UPDATED DOC'),
    'settings' => ['tokens' => ['accent' => '#445566'], 'noindex' => true],
    'conditions' => ['targets' => ['page'], 'collections' => ['posts']],
    'priority' => 42,
], (int) $cur['_rev']);
ok('update 递增 _rev 并更新字段', (int) $upd['_rev'] === (int) $cur['_rev'] + 1 && $upd['name'] === 'Section Renamed' && ($upd['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'UPDATED DOC');
ok('update 清洗 settings/conditions', ($upd['settings']['tokens']['accent'] ?? '') === '#445566' && ($upd['settings']['noindex'] ?? false) === true && ($upd['conditions']['targets'] ?? []) === ['page']);
expectStatus(fn() => ElementTemplates::update($siteId, $sectionId, ['name' => 'Stale'], (int) $cur['_rev']), 409, '旧 rev 更新抛 409');
ok('冲突后内容未被覆盖', ElementTemplates::get($siteId, $sectionId)['name'] === 'Section Renamed');

echo "\n== 7. 复制与存为模板 ==\n";
$dup = ElementTemplates::duplicate($siteId, $sectionId);
ok('duplicate 生成新 id', $dup['id'] !== $sectionId && str_starts_with((string) $dup['id'], 'etpl_'));
ok('duplicate 复制 doc/settings/conditions 且状态 draft', ($dup['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'UPDATED DOC' && ($dup['settings']['tokens']['accent'] ?? '') === '#445566' && ($dup['conditions']['collections'] ?? []) === ['posts'] && $dup['status'] === 'draft');
$saved = ElementTemplates::saveAsTemplate($siteId, 'library', 'widget', 'Saved Widget', miniDoc('SAVED WIDGET'), ['tokens' => ['bg' => '#ffffff']]);
ok('saveAsTemplate 创建 draft library 模板', $saved['kind'] === 'library' && $saved['type'] === 'widget' && $saved['status'] === 'draft' && ($saved['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'SAVED WIDGET');

echo "\n== 8. 修订快照/列表/恢复 ==\n";
$revs = ElementRevisions::listFor($siteId, 'template', $sectionId);
ok('模板 create/update 产生快照', count($revs) >= 2);
ok('修订列表按版本倒序含 doc/settings', (int) $revs[0]['rev'] === (int) ElementTemplates::get($siteId, $sectionId)['_rev'] && ($revs[0]['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'UPDATED DOC' && is_array($revs[0]['settings']));
$createSnap = null;
foreach ($revs as $r) {
    if (($r['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'LIB section') {
        $createSnap = $r;
        break;
    }
}
ok('可找到初始创建快照', $createSnap !== null);
$beforeRestore = ElementTemplates::get($siteId, $sectionId);
$restored = ElementTemplates::restoreRevision($siteId, $sectionId, (string) $createSnap['id']);
ok('恢复修订更新 doc 并递增 _rev', ($restored['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'LIB section' && (int) $restored['_rev'] === (int) $beforeRestore['_rev'] + 1);
$revsAfter = ElementRevisions::listFor($siteId, 'template', $sectionId);
ok('恢复产生新快照', count($revsAfter) === count($revs) + 1 && (int) $revsAfter[0]['rev'] === (int) $restored['_rev']);

echo "\n== 9. PageDesign 快照与恢复 ==\n";
$pageSite = 'et_page_' . bin2hex(random_bytes(4));
$pd = PageDesign::create($pageSite, 'rev-page', 'Rev Page');
$doc1 = PageDesign::normalizeDoc(miniDoc('PAGE DOC 1'));
$doc2 = PageDesign::normalizeDoc(miniDoc('PAGE DOC 2'));
$pd = PageDesign::update((string) $pd['id'], ['blocks_json' => $doc1], (int) $pd['_rev']);
$pd = PageDesign::update((string) $pd['id'], ['blocks_json' => $doc2], (int) $pd['_rev']);
$pdRevs = ElementRevisions::listFor($pageSite, 'page_design', (string) $pd['id']);
ok('PageDesign create/update 写修订快照', count($pdRevs) >= 3 && (int) $pdRevs[0]['rev'] === (int) $pd['_rev']);
$doc1Snap = null;
foreach ($pdRevs as $r) {
    if (($r['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'PAGE DOC 1') {
        $doc1Snap = $r;
        break;
    }
}
ok('找到 PAGE DOC 1 快照', $doc1Snap !== null);
$pdBefore = PageDesign::get((string) $pd['id']);
$pdRestored = PageDesign::restoreRevision($pageSite, (string) $pd['id'], (string) $doc1Snap['id']);
ok('PageDesign::restoreRevision 恢复文档并递增 rev', str_contains((string) $pdRestored['blocks_json'], 'PAGE DOC 1') && (int) $pdRestored['_rev'] === (int) $pdBefore['_rev'] + 1);
expectStatus(fn() => PageDesign::restoreRevision($otherSite, (string) $pd['id'], (string) $doc1Snap['id']), 404, '跨站恢复 PageDesign 修订被拒');

echo "\n== 10. 修订保留上限 20 条 ==\n";
$keepSite = 'et_keep_' . bin2hex(random_bytes(4));
$keep = ElementTemplates::create($keepSite, 'library', 'section', 'Keep', miniDoc('KEEP 0'));
$rev = (int) $keep['_rev'];
$keepId = (string) $keep['id'];
for ($i = 1; $i <= 21; $i++) {
    $keep = ElementTemplates::update($keepSite, $keepId, ['doc' => miniDoc('KEEP ' . $i)], (int) $keep['_rev']);
    $rev = (int) $keep['_rev'];
}
$keepRevs = ElementRevisions::listFor($keepSite, 'template', $keepId);
ok('每目标只保留最近 20 条修订', count($keepRevs) === 20);
ok('最旧修订被清理', (int) $keepRevs[count($keepRevs) - 1]['rev'] === $rev - 19, 'last=' . (int) $keepRevs[count($keepRevs) - 1]['rev'] . ' expected=' . ($rev - 19));
ok('最新快照为最新文档', ($keepRevs[0]['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'KEEP 21');
expectStatus(fn() => ElementTemplates::restoreRevision($otherSite, $keepId, (string) $keepRevs[0]['id']), 404, '跨站恢复模板修订被拒');

echo "\n== 11. 软删与恢复不可见 ==\n";
$del = ElementTemplates::create($siteId, 'library', 'page', 'To Delete', miniDoc('DEL'));
$delId = (string) $del['id'];
$delRev = ElementRevisions::listFor($siteId, 'template', $delId);
ElementTemplates::remove($siteId, $delId);
ok('软删后 get 为 null', ElementTemplates::get($siteId, $delId) === null);
ok('软删后列表排除', !in_array($delId, array_column(ElementTemplates::listOf($siteId), 'id'), true));
ok('软删保留修订', count(ElementRevisions::listFor($siteId, 'template', $delId)) === count($delRev));
$rawDel = Db::one('SELECT deleted_at FROM element_templates WHERE id = ?', [$delId]);
ok('数据库行仍存在且 deleted_at 非空', $rawDel !== null && !empty($rawDel['deleted_at']));
expectStatus(fn() => ElementTemplates::update($siteId, $delId, ['name' => 'x'], 1), 404, '软删后 update 404');
expectStatus(fn() => ElementTemplates::duplicate($siteId, $delId), 404, '软删后 duplicate 404');

function etMakeSite(string $tag): array
{
    $site = Sites::create('u_et_' . bin2hex(random_bytes(2)), $tag . '-' . bin2hex(random_bytes(3)), 'ET ' . $tag);
    return Db::one('SELECT * FROM sites WHERE id = ?', [(string) $site['id']]);
}

function etCollection(string $siteId, string $slug, array $fields, string $pattern): array
{
    try {
        return Collections::get($siteId, $slug);
    } catch (Throwable $e) {
        return Collections::create($siteId, $slug, $slug, 'collection', $fields, $pattern);
    }
}

function etTerm(string $siteId, string $slug, string $name): void
{
    Db::insert('terms', [
        'id' => 'term_et_' . bin2hex(random_bytes(4)),
        'site_id' => $siteId,
        'taxonomy' => 'category',
        'parent_id' => null,
        'name' => $name,
        'slug' => $slug,
        'description' => 'ET term',
        'sort' => 0,
        'status' => 'active',
        'entry_count' => 0,
        'created_at' => Str::now(),
        'updated_at' => Str::now(),
        'deleted_at' => null,
    ]);
}

echo "\n== 12. 主题模板条件清洗 ==\n";
$cc = ElementTemplates::cleanConditions([
    'targets' => ['front', 'evil', 'page', 'front'],
    'collections' => ['posts', 'bad slug', 'posts'],
    'entries' => ['about', '<bad>', 'about'],
    'languages' => ['EN', 'bad lang', 'ja-JP'],
    'when' => ['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => true]]],
    'unknown' => true,
]);
ok('targets 白名单去重', ($cc['targets'] ?? []) === ['front', 'page']);
ok('collections/entries 清洗去重', ($cc['collections'] ?? []) === ['posts'] && ($cc['entries'] ?? []) === ['about']);
ok('languages 规范化清洗去重', ($cc['languages'] ?? []) === ['en', 'ja-jp']);
ok('机器字段 when 被拒绝且未知键丢弃', !isset($cc['when']) && !isset($cc['unknown']));
$ccValid = ElementTemplates::cleanConditions(['when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]]]);
ok('合法内联 when 保留', is_array($ccValid['when'] ?? null) && ($ccValid['when']['all'][0]['field'] ?? '') === 'device');
$ccSoul = ElementTemplates::cleanConditions(['when' => 'soul:my-soul']);
ok('soul when 保留', ($ccSoul['when'] ?? '') === 'soul:my-soul');

echo "\n== 13. resolveTheme：priority / 精确度 / updated_at / id 排序 ==\n";
$rSite = etMakeSite('resolve');
$rSiteId = (string) $rSite['id'];
$low = ElementTemplates::create($rSiteId, 'theme', 'page', 'Low', miniDoc('PRIORITY LOW FIVE'), [], ['targets' => ['page']], 'published', 5);
$high = ElementTemplates::create($rSiteId, 'theme', 'page', 'High', miniDoc('PRIORITY HIGH FIFTY'), [], ['targets' => ['page']], 'published', 50);
$hit = ElementTemplates::resolveTheme($rSiteId, 'page', ['page_type' => 'page']);
ok('priority 小者优先', $hit !== null && $hit['id'] === $low['id']);
$gen = ElementTemplates::create($rSiteId, 'theme', 'page', 'General', miniDoc('SPEC GENERAL'), [], ['targets' => ['front']], 'published', 100);
$exact = ElementTemplates::create($rSiteId, 'theme', 'page', 'Exact', miniDoc('SPEC EXACT'), [], ['targets' => ['front'], 'collections' => ['posts']], 'published', 100);
$hitSpec = ElementTemplates::resolveTheme($rSiteId, 'page', ['page_type' => 'front', 'collection_slug' => 'posts']);
ok('priority 相同时条件更精确者优先', $hitSpec !== null && $hitSpec['id'] === $exact['id']);

$tieSite = etMakeSite('tie');
$tieId = (string) $tieSite['id'];
$t1 = ElementTemplates::create($tieId, 'theme', 'page', 'Tie1', miniDoc('TIE ONE'), [], ['targets' => ['page']], 'published', 100);
$t2 = ElementTemplates::create($tieId, 'theme', 'page', 'Tie2', miniDoc('TIE TWO'), [], ['targets' => ['page']], 'published', 100);
Db::q('UPDATE element_templates SET updated_at = ? WHERE id IN (?, ?)', ['2026-01-02 00:00:00', $t1['id'], $t2['id']]);
$expectedTie = strcmp((string) $t1['id'], (string) $t2['id']) < 0 ? $t1['id'] : $t2['id'];
$hitTie = ElementTemplates::resolveTheme($tieId, 'page', ['page_type' => 'page']);
ok('同优先级同精确度按 id ASC 兜底', $hitTie !== null && $hitTie['id'] === $expectedTie);
Db::q('UPDATE element_templates SET updated_at = ? WHERE id = ?', ['2026-01-03 00:00:00', $t1['id']]);
$hitNew = ElementTemplates::resolveTheme($tieId, 'page', ['page_type' => 'page']);
ok('同优先级同精确度 updated_at 新者优先', $hitNew !== null && $hitNew['id'] === $t1['id']);

echo "\n== 14. resolveTheme：条件匹配矩阵（targets/collections/entries/languages/when+soul） ==\n";
$condSite = etMakeSite('cond');
$condId = (string) $condSite['id'];
$m = ElementTemplates::create(
    $condId,
    'theme',
    'page',
    'All Conditions',
    miniDoc('EXACT ALL'),
    [],
    ['targets' => ['page'], 'collections' => ['pages'], 'entries' => ['about'], 'languages' => ['en'], 'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]]],
    'published',
    10
);
$baseCtx = ['page_type' => 'page', 'collection_slug' => 'pages', 'entry_slug' => 'about', 'language' => 'en', 'ctx' => ['device' => 'mobile']];
$hitAll = ElementTemplates::resolveTheme($condId, 'page', $baseCtx);
ok('全部条件命中', $hitAll !== null && $hitAll['id'] === $m['id']);
$mismatches = [
    'targets' => array_merge($baseCtx, ['page_type' => 'post']),
    'collections' => array_merge($baseCtx, ['collection_slug' => 'posts']),
    'entries' => array_merge($baseCtx, ['entry_slug' => 'other']),
    'languages' => array_merge($baseCtx, ['language' => 'ja']),
    'when' => array_merge($baseCtx, ['ctx' => ['device' => 'desktop']]),
];
foreach ($mismatches as $name => $ctxMismatch) {
    ok('条件不匹配：' . $name, ElementTemplates::resolveTheme($condId, 'page', $ctxMismatch) === null);
}

$soulSite = etMakeSite('themesoul');
$soulId = (string) $soulSite['id'];
Db::insert('audience_groups', [
    'id' => 'soul_et_site',
    'site_id' => $soulId,
    'name' => 'et-theme-soul',
    'conditions_json' => json_encode(['all' => [['field' => 'utm_source', 'op' => 'eq', 'value' => 'fb']]]),
    'note' => null,
    'status' => 'active',
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
    'deleted_at' => null,
]);
$soulTpl = ElementTemplates::create($soulId, 'theme', 'page', 'Soul', miniDoc('SOUL THEME TEMPLATE'), [], ['targets' => ['page'], 'when' => 'soul:et-theme-soul'], 'published', 10);
ok('soul 条件命中', (ElementTemplates::resolveTheme($soulId, 'page', ['page_type' => 'page', 'ctx' => ['utm_source' => 'fb']])['id'] ?? '') === $soulTpl['id']);
ok('soul 条件未命中', ElementTemplates::resolveTheme($soulId, 'page', ['page_type' => 'page', 'ctx' => ['utm_source' => 'google']]) === null);
$missingSoulSite = etMakeSite('missingsoul');
ElementTemplates::create((string) $missingSoulSite['id'], 'theme', 'page', 'Missing Soul', miniDoc('MISSING SOUL'), [], ['when' => 'soul:no-such-soul'], 'published', 10);
ok('缺失 soul 条件不命中', ElementTemplates::resolveTheme((string) $missingSoulSite['id'], 'page', ['page_type' => 'page']) === null);

$pubSite = etMakeSite('publish');
$pubId = (string) $pubSite['id'];
$draftTpl = ElementTemplates::create($pubId, 'theme', 'header', 'Draft Header', miniDoc('DRAFT HEADER'), [], [], 'draft', 10);
ok('draft 主题模板不参与解析', ElementTemplates::resolveTheme($pubId, 'header', ['page_type' => 'front']) === null);
$pubTpl = ElementTemplates::create($pubId, 'theme', 'header', 'Published Header', miniDoc('PUBLISHED HEADER'), [], [], 'published', 10);
ok('published 主题模板可解析', (ElementTemplates::resolveTheme($pubId, 'header', ['page_type' => 'front'])['id'] ?? '') === $pubTpl['id']);
ElementTemplates::remove($pubId, (string) $pubTpl['id']);
ok('软删主题模板不参与解析', ElementTemplates::resolveTheme($pubId, 'header', ['page_type' => 'front']) === null);
ok('跨站 resolveTheme 不返回他站模板', ElementTemplates::resolveTheme($otherSite, 'page', $baseCtx) === null);

echo "\n== 15. PublicSite：header/footer 主题模板命中与回退 ==\n";
$hfSite = etMakeSite('hf');
$hfId = (string) $hfSite['id'];
ElementTemplates::create($hfId, 'theme', 'header', 'Custom Header', miniDoc('CUSTOM HEADER TEMPLATE'), [], ['targets' => ['front']], 'published', 10);
ElementTemplates::create($hfId, 'theme', 'footer', 'Custom Footer', miniDoc('CUSTOM FOOTER TEMPLATE'), [], [], 'published', 10);
$outHf = PublicSite::build($hfSite, '/', null, 'en');
$htmlHf = (string) ($outHf['html'] ?? '');
ok('header/footer 命中输出模板 HTML', str_contains($htmlHf, 'CUSTOM HEADER TEMPLATE') && str_contains($htmlHf, 'CUSTOM FOOTER TEMPLATE'));
ok('header/footer 命中替换旧布局', !str_contains($htmlHf, 'class="site-header"') && !str_contains($htmlHf, 'class="site-footer"'));
$plainSite = etMakeSite('plain');
$outPlain = PublicSite::build($plainSite, '/', null, 'en');
$htmlPlain = (string) ($outPlain['html'] ?? '');
ok('未命中回退旧 header/footer', str_contains($htmlPlain, 'class="site-header"') && str_contains($htmlPlain, 'class="site-footer"'));

echo "\n== 16. PublicSite：single 模板命中（entry_field 绑定）与回退 ==\n";
$singleSite = etMakeSite('single');
$singleId = (string) $singleSite['id'];
$postsCol = etCollection($singleId, 'posts', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
], '/post/{slug}');
Entries::create($singleId, $postsCol, ['title' => 'POST SINGLE TITLE', 'slug' => 'single-post'], 'published');
$singleDoc = [
    'sections' => [[
        'id' => 'sec_etsingle1',
        'columns' => [[
            'id' => 'col_etsingle1',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_etsingle1', 'type' => 'paragraph', 'data' => ['text' => 'SINGLE TEMPLATE EXTRA']],
                ['id' => 'blk_etsingle2', 'type' => 'heading', 'data' => ['text' => 'FALLBACK TITLE'], 'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']]],
            ],
        ]],
    ]],
];
$singleTpl = ElementTemplates::create($singleId, 'theme', 'single', 'Single Template', $singleDoc, [], ['targets' => ['post'], 'collections' => ['posts'], 'languages' => ['en']], 'published', 5);
$outSingle = PublicSite::build($singleSite, '/post/single-post', null, 'en');
$htmlSingle = (string) ($outSingle['html'] ?? '');
ok('single 模板命中替换主体', str_contains($htmlSingle, 'SINGLE TEMPLATE EXTRA') && !str_contains($htmlSingle, 'FALLBACK TITLE'));
ok('single 模板绑定当前条目标题', str_contains($htmlSingle, 'POST SINGLE TITLE'));
ElementTemplates::remove($singleId, (string) $singleTpl['id']);
$outSingleFb = PublicSite::build($singleSite, '/post/single-post', null, 'en');
$htmlSingleFb = (string) ($outSingleFb['html'] ?? '');
ok('single 未命中回退旧文章渲染', str_contains($htmlSingleFb, 'POST SINGLE TITLE') && str_contains($htmlSingleFb, 'article-title') && !str_contains($htmlSingleFb, 'SINGLE TEMPLATE EXTRA'));

echo "\n== 17. PublicSite：page 模板命中与回退 ==\n";
$pageSite = etMakeSite('page');
$pageId = (string) $pageSite['id'];
$pagesCol = etCollection($pageId, 'pages', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
], '/{slug}');
Entries::create($pageId, $pagesCol, ['title' => 'ABOUT TITLE', 'slug' => 'about'], 'published');
Entries::create($pageId, $pagesCol, ['title' => 'OTHER TITLE', 'slug' => 'other'], 'published');
ElementTemplates::create($pageId, 'theme', 'page', 'About Page Tpl', miniDoc('PAGE TEMPLATE BODY'), [], ['targets' => ['page'], 'entries' => ['about'], 'languages' => ['en']], 'published', 10);
$outPage = PublicSite::build($pageSite, '/p/about', null, 'en');
$htmlPage = (string) ($outPage['html'] ?? '');
ok('page 模板命中替换主体', str_contains($htmlPage, 'PAGE TEMPLATE BODY') && !str_contains($htmlPage, '<h1 class="article-title"'));
$outPageOther = PublicSite::build($pageSite, '/p/other', null, 'en');
$htmlPageOther = (string) ($outPageOther['html'] ?? '');
ok('page 模板条件不匹配回退旧页面渲染', str_contains($htmlPageOther, 'OTHER TITLE') && str_contains($htmlPageOther, 'article-title') && !str_contains($htmlPageOther, 'PAGE TEMPLATE BODY'));

echo "\n== 18. PublicSite：archive 模板命中与回退 ==\n";
$archSite = etMakeSite('archive');
$archId = (string) $archSite['id'];
etTerm($archId, 'guides', 'Guides');
$archDoc = [
    'sections' => [[
        'id' => 'sec_etarch1',
        'columns' => [[
            'id' => 'col_etarch1',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_etarch1', 'type' => 'paragraph', 'data' => ['text' => 'ARCHIVE TEMPLATE EXTRA']],
                ['id' => 'blk_etarch2', 'type' => 'heading', 'data' => ['text' => 'TERM FALLBACK'], 'bindings' => ['text' => ['source' => 'term_field', 'key' => 'name']]],
            ],
        ]],
    ]],
];
ElementTemplates::create($archId, 'theme', 'archive', 'Archive Tpl', $archDoc, [], ['targets' => ['archive']], 'published', 10);
$outArch = PublicSite::archive($archSite, 'category', 'guides');
$htmlArch = (string) ($outArch['html'] ?? '');
ok('archive 模板命中替换主体并绑定 term 名', ($outArch['status'] ?? 0) === 200 && str_contains($htmlArch, 'ARCHIVE TEMPLATE EXTRA') && str_contains($htmlArch, 'Guides') && !str_contains($htmlArch, 'TERM FALLBACK'));
$archPlain = etMakeSite('archiveplain');
etTerm((string) $archPlain['id'], 'guides2', 'Guides2');
$outArchPlain = PublicSite::archive($archPlain, 'category', 'guides2');
$htmlArchPlain = (string) ($outArchPlain['html'] ?? '');
ok('archive 未命中回退旧归档页', ($outArchPlain['status'] ?? 0) === 200 && str_contains($htmlArchPlain, 'Guides2') && !str_contains($htmlArchPlain, 'ARCHIVE TEMPLATE EXTRA'));

echo "\n== 19. PublicSite：404 模板命中与回退 ==\n";
$nfSite = etMakeSite('nf');
$nfId = (string) $nfSite['id'];
ElementTemplates::create($nfId, 'theme', '404', 'Custom 404', miniDoc('CUSTOM 404 TEMPLATE'), [], ['targets' => ['404']], 'published', 10);
$outNf = PublicSite::build($nfSite, '/post/no-such-post', null, 'en');
$htmlNf = (string) ($outNf['html'] ?? '');
ok('404 模板命中输出模板且 status=404', ($outNf['status'] ?? 0) === 404 && str_contains($htmlNf, 'CUSTOM 404 TEMPLATE') && !str_contains($htmlNf, '这个页面不存在或还没发布。'));
$plainNf = etMakeSite('nfplain');
$outNfPlain = PublicSite::build($plainNf, '/post/no-such-post', null, 'en');
$htmlNfPlain = (string) ($outNfPlain['html'] ?? '');
ok('无 404 模板回退内置 404', ($outNfPlain['status'] ?? 0) === 404 && str_contains($htmlNfPlain, '这个页面不存在或还没发布。') && !str_contains($htmlNfPlain, 'CUSTOM 404 TEMPLATE'));

echo "\n== 20. 首页设计优先 + 主题 header + /design/home 兼容 ==\n";
$homeSite = etMakeSite('homeprio');
$homeId = (string) $homeSite['id'];
ElementTemplates::create($homeId, 'theme', 'header', 'Home Header', miniDoc('HOME CUSTOM HEADER'), [], ['targets' => ['front']], 'published', 10);
ElementTemplates::create($homeId, 'theme', 'page', 'Home Page Tpl', miniDoc('THEME PAGE SHOULD NOT'), [], ['targets' => ['front']], 'published', 10);
$pdHome = PageDesign::create($homeId, 'home', '首页');
$pdHome = PageDesign::update((string) $pdHome['id'], ['blocks_json' => PageDesign::normalizeDoc(miniDoc('HOME DESIGN WINS'))], (int) $pdHome['_rev']);
PageDesign::setStatus($homeId, (string) $pdHome['id'], 'published');
$outHome = PublicSite::build($homeSite, '/', null, 'en');
$htmlHome = (string) ($outHome['html'] ?? '');
ok('首页设计仍优先于主题 page 模板', str_contains($htmlHome, 'HOME DESIGN WINS') && !str_contains($htmlHome, 'THEME PAGE SHOULD NOT'));
ok('首页设计下仍应用 header 主题模板', str_contains($htmlHome, 'HOME CUSTOM HEADER'));
$outDesignHome = PublicSite::build($homeSite, '/design/home', null, 'en');
ok('/design/home 保持 404', ($outDesignHome['status'] ?? 0) === 404);

echo "\n== 21. 模块级快照/恢复（ElementTemplates + PageDesign） ==\n";
$modSite = 'et_mod_' . bin2hex(random_bytes(4));
// 构造一个含 sec/col/blk 三层 ID 的 doc
$modDoc = [
    'sections' => [[
        'id' => 'sec_mod00001',
        'settings' => [],
        'columns' => [[
            'id' => 'col_mod00001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_mod00001', 'type' => 'heading', 'data' => ['text' => 'MOD BLOCK ORIGINAL']],
            ],
        ]],
    ]],
];
$modTpl = ElementTemplates::create($modSite, 'library', 'section', 'Mod Tpl', $modDoc, [], [], 'draft', 10);
$modTplId = (string) $modTpl['id'];
$snap = ElementTemplates::snapshotModule($modSite, $modTplId, 'blk_mod00001', 'first');
ok('snapshotModule 写 target_ref 修订', ($snap['revision']['node_id'] ?? '') === 'blk_mod00001' && !empty($snap['revision']['id']));
// 改 doc 里的块内容
$modTpl2 = ElementTemplates::update($modSite, $modTplId, ['doc' => [
    'sections' => [[
        'id' => 'sec_mod00001',
        'settings' => [],
        'columns' => [[
            'id' => 'col_mod00001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_mod00001', 'type' => 'heading', 'data' => ['text' => 'MOD BLOCK CHANGED']],
            ],
        ]],
    ]],
]], (int) $modTpl['_rev']);
$modTpl3 = ElementTemplates::get($modSite, $modTplId);
ok('doc 已变为 CHANGED', ($modTpl3['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'MOD BLOCK CHANGED');
$revList = ElementTemplates::listModuleRevisions($modSite, $modTplId, 'blk_mod00001');
ok('listModuleRevisions 按节点过滤', count($revList) >= 1 && $revList[0]['target_ref'] === 'blk_mod00001');
$restore = ElementTemplates::restoreModule($modSite, $modTplId, (string) $snap['revision']['id'], 'blk_mod00001');
$modTpl4 = ElementTemplates::get($modSite, $modTplId);
ok('restoreModule 把块还原为 ORIGINAL 且 _rev 递增', ($modTpl4['doc']['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'MOD BLOCK ORIGINAL' && (int) $modTpl4['_rev'] === (int) $restore['_rev'] && (int) $restore['_rev'] === (int) $modTpl3['_rev'] + 1);
// 找不到节点
expectStatus(fn() => ElementTemplates::snapshotModule($modSite, $modTplId, 'blk_doesnotexist00'), 404, 'snapshotModule 节点不存在 404');
// 跨站访问模块快照
expectStatus(fn() => ElementTemplates::snapshotModule($otherSite, $modTplId, 'blk_mod00001'), 404, '跨站 snapshotModule 404');

echo "\n== 22. PageDesign 模块级快照/恢复 ==\n";
$pdSite = 'et_pdmod_' . bin2hex(random_bytes(4));
$pdMod = PageDesign::create($pdSite, 'mod-page', 'Mod Page');
$pdDoc = PageDesign::normalizeDoc([
    'sections' => [[
        'id' => 'sec_pdmod001',
        'settings' => [],
        'columns' => [[
            'id' => 'col_pdmod001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_pdmod001', 'type' => 'heading', 'data' => ['text' => 'PD MOD ORIG']],
            ],
        ]],
    ]],
]);
$pdMod = PageDesign::update((string) $pdMod['id'], ['blocks_json' => $pdDoc], (int) $pdMod['_rev']);
$pdSnap = PageDesign::snapshotModule($pdSite, (string) $pdMod['id'], 'blk_pdmod001', 'first');
ok('PageDesign snapshotModule 写节点修订', ($pdSnap['revision']['node_id'] ?? '') === 'blk_pdmod001');
$pdDoc2 = PageDesign::normalizeDoc([
    'sections' => [[
        'id' => 'sec_pdmod001',
        'settings' => [],
        'columns' => [[
            'id' => 'col_pdmod001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_pdmod001', 'type' => 'heading', 'data' => ['text' => 'PD MOD CHANGED']],
            ],
        ]],
    ]],
]);
$pdMod = PageDesign::update((string) $pdMod['id'], ['blocks_json' => $pdDoc2], (int) $pdMod['_rev']);
$pdRevs = PageDesign::listModuleRevisions($pdSite, (string) $pdMod['id'], 'blk_pdmod001');
ok('PageDesign listModuleRevisions 按节点过滤', count($pdRevs) >= 1 && $pdRevs[0]['target_ref'] === 'blk_pdmod001');
$pdRestored = PageDesign::restoreModule($pdSite, (string) $pdMod['id'], (string) $pdSnap['revision']['id'], 'blk_pdmod001');
$pdAfter = PageDesign::get((string) $pdMod['id']);
ok('PageDesign restoreModule 还原节点且 rev 递增', str_contains((string) $pdAfter['blocks_json'], 'PD MOD ORIG') && (int) $pdAfter['_rev'] === (int) $pdRestored['_rev']);

echo "\n== 23. 条目正文模块级快照/恢复（Blocks + ElementRevisions） ==\n";
$ebSite = 'et_ebmod_' . bin2hex(random_bytes(4));
$ebCol = etCollection($ebSite, 'eb_posts', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
], '/post/{slug}');
$ebEntry = Entries::create($ebSite, $ebCol, ['title' => 'EB MOD', 'slug' => 'eb-mod'], 'published');
$ebId = (string) $ebEntry['id'];
// 写入含 blk_ebmod001 的正文
$ebDoc = ElementDocument::fromEntryBlocks([
    ['id' => 'blk_ebmod001', 'type' => 'heading', 'data' => ['text' => 'EB ORIG']],
]);
$ebBlocks = Blocks::normalizeDocument(ElementDocument::toEntryBlocks($ebDoc));
$ebNewRev = Blocks::saveDocument($ebSite, $ebEntry, $ebBlocks);
ok('Blocks::saveDocument 写入成功', $ebNewRev !== false);
ElementRevisions::record($ebSite, 'entry_blocks', $ebId, (int) $ebNewRev, $ebDoc, [], 'eb-create');
// 模块快照
ElementRevisions::record($ebSite, 'entry_blocks', $ebId, (int) $ebNewRev, ElementDocument::nodePayloadById($ebBlocks, 'blk_ebmod001'), [], 'mod-snap', 'blk_ebmod001');
$modRevs = ElementRevisions::listFor($ebSite, 'entry_blocks', $ebId, 'blk_ebmod001');
ok('entry_blocks 模块快照写入 target_ref', count($modRevs) >= 1 && $modRevs[0]['target_ref'] === 'blk_ebmod001');
// 改正文
$ebEntry2 = Entries::get($ebSite, $ebId);
$ebDoc2 = ElementDocument::fromEntryBlocks([
    ['id' => 'blk_ebmod001', 'type' => 'heading', 'data' => ['text' => 'EB CHANGED']],
]);
$ebBlocks2 = Blocks::normalizeDocument(ElementDocument::toEntryBlocks($ebDoc2));
$ebNewRev2 = Blocks::saveDocument($ebSite, $ebEntry2, $ebBlocks2);
ok('正文改为 CHANGED', $ebNewRev2 !== false && (int) $ebNewRev2 === (int) $ebNewRev + 1);
// 模块恢复：找 target_ref 的 module 快照
$modSnap = null;
foreach (ElementRevisions::listFor($ebSite, 'entry_blocks', $ebId, 'blk_ebmod001') as $r) {
    if (($r['label'] ?? '') === 'mod-snap') {
        $modSnap = $r;
        break;
    }
}
$ebEntry3 = Entries::get($ebSite, $ebId);
$revision = ElementRevisions::find($ebSite, 'entry_blocks', $ebId, (string) $modSnap['id'], 'blk_ebmod001');
$node = is_array($revision['doc']['node'] ?? null) ? $revision['doc']['node'] : null;
ok('entry_blocks 修订 doc 含 node 载荷', is_array($node) && ($node['id'] ?? '') === 'blk_ebmod001');
if ($node !== null) {
    $replaced = array_map(fn($b) => $b['id'] === 'blk_ebmod001' ? $node : $b, Blocks::documentOf($ebEntry3));
    $restored = Blocks::normalizeDocument($replaced);
    $ebNewRev3 = Blocks::saveDocument($ebSite, $ebEntry3, $restored);
    $after = Entries::get($ebSite, $ebId);
    $blocks = Blocks::documentOf($after);
    $foundBlk = null;
    foreach ($blocks as $b) {
        if (($b['id'] ?? '') === 'blk_ebmod001') {
            $foundBlk = $b;
            break;
        }
    }
    ok('entry_blocks 模块恢复还原节点', $ebNewRev3 !== false && ($foundBlk['data']['text'] ?? '') === 'EB ORIG');
} else {
    ok('entry_blocks 模块恢复还原节点', false, '无 node 载荷');
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

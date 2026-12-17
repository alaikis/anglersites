<?php
/**
 * 模板与页设计导入导出测试（ElementPortability）
 * 用法：php tests/elementor_import_export_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
if (!is_file($root . '/app/ElementPortability.php')) {
    fwrite(STDERR, "缺少 app/ElementPortability.php（尚未实现）\n");
    exit(1);
}
require_once $root . '/app/ElementPortability.php';

Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/elementor_import_export_test.sqlite';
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

function ieDoc(string $text, array $extraBlocks = []): array
{
    $blocks = [[
        'id' => 'blk_src_' . substr(md5($text), 0, 6),
        'type' => 'heading',
        'data' => ['text' => $text],
        'style' => ['color' => '#123456', 'font_size' => 26],
        'responsive' => ['mobile' => ['font_size' => 20]],
        'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
    ]];
    foreach ($extraBlocks as $b) {
        $blocks[] = $b;
    }
    return [
        'sections' => [[
            'id' => 'sec_src_' . substr(md5($text), 0, 6),
            'settings' => ['bg' => '#f5f5f5'],
            'columns' => [[
                'id' => 'col_src_' . substr(md5($text), 0, 6),
                'width' => 1,
                'blocks' => $blocks,
            ]],
        ]],
    ];
}

function ieRefBlock(string $id, string $templateId): array
{
    return ['id' => $id, 'type' => 'template_ref', 'template_id' => $templateId];
}

function ieFindTemplate(string $siteId, string $name): ?array
{
    foreach (ElementTemplates::listOf($siteId) as $t) {
        if ((string) $t['name'] === $name) {
            return ElementTemplates::get($siteId, (string) $t['id']);
        }
    }
    return null;
}

function ieBlockText(array $doc): string
{
    return (string) ($doc['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '');
}

function ieFirstBlockId(array $doc): string
{
    return (string) ($doc['sections'][0]['columns'][0]['blocks'][0]['id'] ?? '');
}

function ieHasTemplateRef(array $doc, string $templateId): bool
{
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE);
    return str_contains((string) $json, $templateId);
}

$siteA = 'ie_a_' . bin2hex(random_bytes(4));
$siteB = 'ie_b_' . bin2hex(random_bytes(4));

echo "== 1. 导出结构/筛选/页设计/敏感字段 ==\n";
$tplA = ElementTemplates::create($siteA, 'library', 'section', 'Template A', ieDoc('TEMPLATE A', [
    ['id' => 'blk_img_a', 'type' => 'image', 'data' => ['src' => '/media/media-a-1.jpg', 'alt' => 'A']],
]), ['tokens' => ['accent' => '#112233']], [], 'published', 20);
$tplB = ElementTemplates::create($siteA, 'library', 'section', 'Template B', ieDoc('TEMPLATE B', [
    ieRefBlock('el_ref_b_1', (string) $tplA['id']),
]), ['tokens' => ['accent' => '#223344']], [], 'published', 30);
$tplTheme = ElementTemplates::create($siteA, 'theme', 'header', 'Theme Header', ieDoc('THEME HEADER'), [], ['targets' => ['front']], 'published', 10);
$pd = PageDesign::create($siteA, 'import-page', 'Import Page');
$pd = PageDesign::update((string) $pd['id'], [
    'blocks_json' => PageDesign::normalizeDoc(ieDoc('PAGE DESIGN A', [ieRefBlock('el_ref_pd_1', (string) $tplA['id'])])),
    'settings_json' => ['tokens' => ['accent' => '#334455'], 'noindex' => true],
], (int) $pd['_rev']);

$expOne = ElementPortability::export($siteA, ['template_ids' => [(string) $tplA['id']]]);
ok('导出 envelope 格式字段', ($expOne['format'] ?? '') === 'anglersites.elementor/v1' && (int) ($expOne['version'] ?? 0) === 1 && !empty($expOne['exported_at']));
ok('单模板导出仅 1 条', count($expOne['templates'] ?? []) === 1 && ($expOne['templates'][0]['id'] ?? '') === $tplA['id']);
$itemA = $expOne['templates'][0] ?? [];
ok('导出模板字段完整', ($itemA['kind'] ?? '') === 'library' && ($itemA['type'] ?? '') === 'section' && ($itemA['name'] ?? '') === 'Template A' && is_array($itemA['doc'] ?? null) && ($itemA['status'] ?? '') === 'published' && (int) ($itemA['priority'] ?? 0) === 20);
ok('导出保留 media 引用', str_contains((string) json_encode($itemA['doc'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '/media/media-a-1.jpg'));
$expJson = json_encode($expOne, JSON_UNESCAPED_UNICODE);
ok('导出不含站点敏感字段', !str_contains($expJson, $siteA) && !str_contains($expJson, 'site_id') && !str_contains($expJson, 'deleted_at') && !str_contains($expJson, 'password'));

$expLib = ElementPortability::export($siteA, ['kind' => 'library']);
ok('按 kind 筛选导出 library 2 条', count($expLib['templates'] ?? []) === 2 && count($expLib['page_designs'] ?? []) === 0);
$expTheme = ElementPortability::export($siteA, ['kind' => 'theme', 'type' => 'header']);
ok('按 kind+type 筛选导出 theme header', count($expTheme['templates'] ?? []) === 1 && ($expTheme['templates'][0]['name'] ?? '') === 'Theme Header');
$expPd = ElementPortability::export($siteA, ['page_design_ids' => [(string) $pd['id']]]);
ok('导出页设计文档', count($expPd['templates'] ?? []) === 0 && count($expPd['page_designs'] ?? []) === 1 && ($expPd['page_designs'][0]['slug'] ?? '') === 'import-page' && (int) ($expPd['page_designs'][0]['rev'] ?? 0) === (int) PageDesign::get((string) $pd['id'])['_rev']);
ok('导出页设计带 doc/settings', is_array($expPd['page_designs'][0]['doc'] ?? null) && ($expPd['page_designs'][0]['settings']['tokens']['accent'] ?? '') === '#334455');
ok('未知站点导出为空', ElementPortability::export('ie_none_site')['templates'] === [] && ElementPortability::export('ie_none_site')['page_designs'] === []);

echo "\n== 2. copy 两站 roundtrip（模板/节点新 ID、template_ref 重映射、属性保留、draft） ==\n";
$exportAB = ElementPortability::export($siteA, [
    'template_ids' => [(string) $tplA['id'], (string) $tplB['id']],
    'page_design_ids' => [(string) $pd['id']],
]);
// 目标站预置同 slug 页设计，触发导入后缀
$existingPd = PageDesign::create($siteB, 'import-page', 'Existing B Page');
$res = ElementPortability::importJson($siteB, (string) json_encode($exportAB, JSON_UNESCAPED_UNICODE), 'copy');
ok('copy 导入成功', ($res['ok'] ?? false) === true && ($res['created']['templates'] ?? 0) === 2 && ($res['created']['page_designs'] ?? 0) === 1 && ($res['errors'] ?? []) === [], json_encode($res, JSON_UNESCAPED_UNICODE));
$importedA = ieFindTemplate($siteB, 'Template A');
$importedB = ieFindTemplate($siteB, 'Template B');
ok('模板新 ID', $importedA !== null && $importedB !== null && $importedA['id'] !== $tplA['id'] && $importedB['id'] !== $tplB['id'] && $importedA['id'] !== $importedB['id']);
ok('导入模板状态为 draft', $importedA['status'] === 'draft' && $importedB['status'] === 'draft');
ok('节点 ID 重新生成', ieFirstBlockId($importedA['doc']) !== ieFirstBlockId($tplA['doc']) && !str_contains((string) json_encode($importedA['doc'], JSON_UNESCAPED_UNICODE), ieFirstBlockId($tplA['doc'])));
ok('B 的 template_ref 指向新 A', ieHasTemplateRef($importedB['doc'], (string) $importedA['id']) && !ieHasTemplateRef($importedB['doc'], (string) $tplA['id']));
ok('doc/settings/bindings/responsive 保留', ieBlockText($importedA['doc']) === 'TEMPLATE A' && ($importedA['settings']['tokens']['accent'] ?? '') === '#112233' && ($importedA['doc']['sections'][0]['columns'][0]['blocks'][0]['bindings']['text']['source'] ?? '') === 'entry_field' && ($importedA['doc']['sections'][0]['columns'][0]['blocks'][0]['responsive']['mobile']['font_size'] ?? 0) === 20);
ok('模板 conditions/priority 保留', ($importedA['priority'] ?? 0) === 20 && is_array($importedA['conditions'] ?? null));

$bPages = PageDesign::listOf($siteB);
ok('页设计导入新 ID 且 slug 冲突追加后缀', count($bPages) === 2);
$importedPd = null;
foreach ($bPages as $row) {
    if ((string) $row['id'] !== (string) $existingPd['id']) {
        $importedPd = $row;
    }
}
ok('导入页设计 slug 带后缀且非原 slug', $importedPd !== null && $importedPd['slug'] !== 'import-page' && str_starts_with((string) $importedPd['slug'], 'import-page'));
$importedPdDoc = json_decode((string) ($importedPd['blocks_json'] ?? '{}'), true);
$importedPdSettings = json_decode((string) ($importedPd['settings_json'] ?? '{}'), true);
ok('导入页设计 doc/settings 保留', ieBlockText(is_array($importedPdDoc) ? $importedPdDoc : []) === 'PAGE DESIGN A' && ($importedPdSettings['tokens']['accent'] ?? '') === '#334455' && ($importedPdSettings['noindex'] ?? false) === true);
ok('导入页设计节点 ID 重新生成', ieFirstBlockId(is_array($importedPdDoc) ? $importedPdDoc : []) !== ieFirstBlockId($expPd['page_designs'][0]['doc']));
ok('导入页设计 template_ref 映射到新 A', ieHasTemplateRef(is_array($importedPdDoc) ? $importedPdDoc : [], (string) $importedA['id']) === false ? false : true);
// 页设计文档引用的旧 A 应映射到新 A（若导入页设计 doc 中该引用存在）
$pdDocJson = (string) json_encode($importedPdDoc, JSON_UNESCAPED_UNICODE);
ok('页设计不再引用旧环境模板 ID', !str_contains($pdDocJson, (string) $tplA['id']), $pdDocJson);

echo "\n== 3. overwrite：同 id 更新、rev 冲突、缺失目标 ==\n";
$bTpl = ieFindTemplate($siteB, 'Template A');
$oldRev = (int) $bTpl['_rev'];
$overwriteItem = [
    'id' => (string) $bTpl['id'],
    'rev' => $oldRev,
    'kind' => 'library',
    'type' => 'section',
    'name' => 'Template A Overwritten',
    'doc' => ieDoc('OVERWRITE A V2'),
    'settings' => ['tokens' => ['accent' => '#445566']],
    'conditions' => [],
    'priority' => 7,
];
$overwritePayload = ['format' => 'anglersites.elementor/v1', 'version' => 1, 'templates' => [$overwriteItem], 'page_designs' => []];
$resOver = ElementPortability::import($siteB, $overwritePayload, 'overwrite');
$afterOver = ElementTemplates::get($siteB, (string) $bTpl['id']);
ok('overwrite 更新成功', ($resOver['ok'] ?? false) === true && ($resOver['created']['templates'] ?? 0) === 1, json_encode($resOver, JSON_UNESCAPED_UNICODE));
ok('overwrite 文档/名称/设置/优先级更新', $afterOver !== null && ieBlockText($afterOver['doc']) === 'OVERWRITE A V2' && $afterOver['name'] === 'Template A Overwritten' && ($afterOver['settings']['tokens']['accent'] ?? '') === '#445566' && (int) $afterOver['priority'] === 7);
ok('overwrite 递增 _rev 且节点 ID 重新生成', $afterOver !== null && (int) $afterOver['_rev'] === $oldRev + 1 && ieFirstBlockId($afterOver['doc']) !== ieFirstBlockId($overwriteItem['doc']));
// 旧 rev 冲突
$stalePayload = $overwritePayload;
$stalePayload['templates'][0]['doc'] = ieDoc('STALE OVERWRITE');
$resConflict = ElementPortability::import($siteB, $stalePayload, 'overwrite');
$afterConflict = ElementTemplates::get($siteB, (string) $bTpl['id']);
ok('overwrite 旧 rev 冲突返回错误且不覆盖', ($resConflict['ok'] ?? true) === false && count($resConflict['errors'] ?? []) > 0 && ieBlockText($afterConflict['doc']) === 'OVERWRITE A V2' && (int) $afterConflict['_rev'] === $oldRev + 1);
// 缺失目标 ID
$missingPayload = [
    'format' => 'anglersites.elementor/v1',
    'version' => 1,
    'templates' => [[
        'id' => 'etpl_missing0001',
        'kind' => 'library',
        'type' => 'section',
        'name' => 'Missing',
        'doc' => ieDoc('MISSING TARGET'),
    ]],
    'page_designs' => [],
];
$resMissing = ElementPortability::import($siteB, $missingPayload, 'overwrite');
ok('overwrite 缺失目标返回错误', ($resMissing['ok'] ?? true) === false && count($resMissing['errors'] ?? []) > 0 && ieFindTemplate($siteB, 'Missing') === null);
// kind/type 不一致
$badTypePayload = $overwritePayload;
$badTypePayload['templates'][0]['rev'] = (int) $afterConflict['_rev'];
$badTypePayload['templates'][0]['type'] = 'page';
$resBadType = ElementPortability::import($siteB, $badTypePayload, 'overwrite');
ok('overwrite kind/type 不一致返回错误', ($resBadType['ok'] ?? true) === false && count($resBadType['errors'] ?? []) > 0);

echo "\n== 4. 非法格式/结构/超限/事务回滚 ==\n";
$beforeTplCount = count(ElementTemplates::listOf($siteB));
$beforePdCount = count(PageDesign::listOf($siteB));
$badFormat = ElementPortability::import($siteB, ['format' => 'evil/v1', 'version' => 1, 'templates' => [], 'page_designs' => []]);
ok('非法 format 返回错误', ($badFormat['ok'] ?? true) === false && count($badFormat['errors'] ?? []) > 0);
$badStruct = ElementPortability::import($siteB, ['format' => 'anglersites.elementor/v1', 'version' => 1, 'templates' => 'nope', 'page_designs' => []]);
ok('非法结构返回错误', ($badStruct['ok'] ?? true) === false && count($badStruct['errors'] ?? []) > 0);
$badDoc = ElementPortability::import($siteB, ['format' => 'anglersites.elementor/v1', 'version' => 1, 'templates' => [[
    'kind' => 'library', 'type' => 'section', 'name' => 'Bad Doc', 'doc' => ['sections' => array_fill(0, 101, ['id' => 'sec_badimp', 'columns' => [['id' => 'col_badimp', 'width' => 1, 'blocks' => []]]])],
]], 'page_designs' => []]);
ok('非法文档逐项错误返回', ($badDoc['ok'] ?? true) === false && count($badDoc['errors'] ?? []) > 0 && !empty($badDoc['errors'][0]['target'] ?? ''));
$tooBig = ElementPortability::importJson($siteB, str_repeat(' ', 2097153), 'copy');
ok('超过 2MB 返回错误', ($tooBig['ok'] ?? true) === false && count($tooBig['errors'] ?? []) > 0);
$tooMany = [];
for ($i = 0; $i < 201; $i++) {
    $tooMany[] = ['kind' => 'library', 'type' => 'section', 'name' => 'N' . $i, 'doc' => []];
}
$resMany = ElementPortability::import($siteB, ['format' => 'anglersites.elementor/v1', 'version' => 1, 'templates' => $tooMany, 'page_designs' => []]);
ok('条目数量超限返回错误', ($resMany['ok'] ?? true) === false && count($resMany['errors'] ?? []) > 0);
ok('失败导入不写入任何数据', count(ElementTemplates::listOf($siteB)) === $beforeTplCount && count(PageDesign::listOf($siteB)) === $beforePdCount);
$resInvalidJson = ElementPortability::importJson($siteB, '{bad json', 'copy');
ok('非法 JSON 返回错误', ($resInvalidJson['ok'] ?? true) === false && count($resInvalidJson['errors'] ?? []) > 0);
$badMode = ElementPortability::import($siteB, $exportAB, 'weird');
ok('非法 mode 返回错误', ($badMode['ok'] ?? true) === false && count($badMode['errors'] ?? []) > 0);

echo "\n== 5. 跨站隔离 / 外部 template_ref 警告 / 审计 ==\n";
$siteC = 'ie_c_' . bin2hex(random_bytes(4));
$resCross = ElementPortability::import($siteC, $overwritePayload, 'overwrite');
ok('跨站 overwrite 不修改他站', ($resCross['ok'] ?? true) === false && ElementTemplates::get($siteB, (string) $bTpl['id']) !== null && ElementTemplates::listOf($siteC) === []);
$expC = ElementPortability::export($siteC);
ok('空站点导出为空且不泄露他站', $expC['templates'] === [] && $expC['page_designs'] === [] && !str_contains((string) json_encode($expC), (string) $tplA['id']));

$externalPayload = [
    'format' => 'anglersites.elementor/v1',
    'version' => 1,
    'templates' => [[
        'id' => 'etpl_external0001',
        'kind' => 'library',
        'type' => 'section',
        'name' => 'External Ref Tpl',
        'doc' => ieDoc('EXTERNAL REF', [ieRefBlock('el_ext_ref_1', 'etpl_unimported001')]),
    ]],
    'page_designs' => [],
];
$resExt = ElementPortability::import($siteB, $externalPayload, 'copy');
ok('未在本批的 template_ref 保留并告警', ($resExt['ok'] ?? false) === true && count($resExt['warnings'] ?? []) > 0, json_encode($resExt, JSON_UNESCAPED_UNICODE));
$extTpl = ieFindTemplate($siteB, 'External Ref Tpl');
ok('外部引用原样保留', $extTpl !== null && ieHasTemplateRef($extTpl['doc'], 'etpl_unimported001'));
ok('成功导入写审计日志', (int) Db::val("SELECT COUNT(*) FROM audit_logs WHERE action = 'element.import' AND site_id = ?", [$siteB]) >= 1);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

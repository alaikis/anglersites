<?php
/**
 * 动态绑定与 loop 测试（ElementBindings + ElementRenderer）
 * 用法：php tests/elementor_binding_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Blocks.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Templates.php';
require $root . '/app/ElementDocument.php';
require $root . '/app/DesignTokens.php';
require $root . '/app/ElementTemplates.php';
require $root . '/app/ElementRenderer.php';
require_once $root . '/app/TemplateTags.php';
require $root . '/app/Render.php';
if (!is_file($root . '/app/ElementBindings.php')) {
    fwrite(STDERR, "缺少 app/ElementBindings.php（尚未实现）\n");
    exit(1);
}
require_once $root . '/app/ElementBindings.php';

Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/elementor_binding_test.sqlite';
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

function bctx(string $siteId, array $extra = []): array
{
    $site = ['id' => $siteId, 'name' => 'Binding Site', 'slug' => 'bt', 'locale' => 'en'];
    return array_merge([
        'siteId' => $siteId,
        'site' => $site,
        'ctx' => [],
        'entry' => null,
        'loopItem' => null,
        'term' => null,
        'locale' => 'en',
        'tokens' => ['accent' => '#00aa00'],
    ], $extra);
}

function insCollection(string $siteId, string $slug = 'posts'): string
{
    $id = 'col_bt_' . bin2hex(random_bytes(4));
    Db::insert('collections', [
        'id' => $id,
        'site_id' => $siteId,
        'slug' => $slug,
        'name' => 'BT Posts',
        'kind' => 'collection',
        'url_pattern' => '/blog/{slug}',
        'supports_json' => '{}',
        'draft' => 1,
        'revisions' => 1,
        'sort' => 0,
        'created_at' => Str::now(),
    ]);
    return $id;
}

function insEntry(string $siteId, string $collectionId, string $id, string $slug, string $title, string $status = 'published', ?string $locale = null, string $publishedAt = '2026-01-01 00:00:00'): void
{
    $data = json_encode([
        'title' => $title,
        'summary' => 'Summary ' . $title,
        'published_at' => $publishedAt,
    ], JSON_UNESCAPED_UNICODE);
    Db::insert('entries', [
        'id' => $id,
        'site_id' => $siteId,
        'collection_id' => $collectionId,
        'locale' => $locale,
        'slug' => $slug,
        'status' => $status,
        'data_json' => $data,
        'draft_json' => $data,
        'seo_json' => null,
        'rev' => 1,
        'published_at' => $status === 'published' ? $publishedAt : null,
        'created_at' => $publishedAt,
        'updated_at' => $publishedAt,
        'deleted_at' => null,
    ]);
}

function seedTpl(string $siteId, string $id, array $doc, string $status = 'published'): void
{
    Db::insert('element_templates', [
        'id' => $id,
        'site_id' => $siteId,
        'kind' => 'library',
        'type' => 'section',
        'name' => $id,
        'doc_json' => json_encode(ElementDocument::normalizeTemplateDoc($doc), JSON_UNESCAPED_UNICODE),
        'settings_json' => '{}',
        'conditions_json' => '{}',
        'status' => $status,
        'priority' => 100,
        '_rev' => 1,
        'created_at' => Str::now(),
        'updated_at' => Str::now(),
        'deleted_at' => null,
    ]);
}

function widgetDoc(array $block): array
{
    return ElementDocument::normalizeDoc([
        'sections' => [[
            'id' => 'sec_bt000001',
            'columns' => [[
                'id' => 'col_bt000001',
                'width' => 1,
                'blocks' => [$block],
            ]],
        ]],
    ]);
}

$siteId = 'bt_site_' . bin2hex(random_bytes(3));
$colId = insCollection($siteId, 'posts');
$otherSite = 'bt_other_' . bin2hex(random_bytes(3));
$otherColId = insCollection($otherSite, 'posts');
$terms = ['id' => 'term_bt01', 'name' => 'Guides Term', 'slug' => 'guides', 'description' => 'Term desc'];
$entryA = [
    'id' => 'e_bt_a',
    'site_id' => $siteId,
    'slug' => 'entry-a',
    'status' => 'published',
    'data' => [
        'title' => 'Entry A Title',
        'summary' => 'Entry A Summary',
        'button_url' => 'javascript:alert(1)',
        'rich' => '<img src="/x.png" onerror="alert(1)">SAFE RICH',
    ],
];

echo "== 1. entry_field 绑定（当前条目 / fallback / 标题清洗） ==\n";
$entryBind = widgetDoc([
    'id' => 'blk_bt_head01',
    'type' => 'heading',
    'data' => ['text' => 'FALLBACK TITLE'],
    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
]);
$withEntry = ElementRenderer::render($entryBind, bctx($siteId, ['entry' => $entryA]));
ok('entry_field 取当前条目标题', str_contains($withEntry, 'Entry A Title') && !str_contains($withEntry, 'FALLBACK TITLE'));
$noEntry = ElementRenderer::render($entryBind, bctx($siteId));
ok('无条目上下文时回退字面值', str_contains($noEntry, 'FALLBACK TITLE'));
$missingField = widgetDoc([
    'id' => 'blk_bt_head02',
    'type' => 'heading',
    'data' => ['text' => 'MISSING FIELD FALLBACK'],
    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'not_here']],
]);
$mfHtml = ElementRenderer::render($missingField, bctx($siteId, ['entry' => $entryA]));
ok('绑定字段缺失回退字面值', str_contains($mfHtml, 'MISSING FIELD FALLBACK'));

echo "\n== 2. loop 循环容器（集合/published/站点隔离/locale/排序/上限/空态） ==\n";
insEntry($siteId, $colId, 'e_bt_1', 'loop-one', 'LOOP ONE', 'published', null, '2026-01-03 00:00:00');
insEntry($siteId, $colId, 'e_bt_2', 'loop-two', 'LOOP TWO', 'published', null, '2026-01-04 00:00:00');
insEntry($siteId, $colId, 'e_bt_draft', 'loop-draft', 'LOOP DRAFT', 'draft', null, '2026-01-05 00:00:00');
insEntry($siteId, $colId, 'e_bt_ja', 'loop-ja', 'LOOP JA', 'published', 'ja', '2026-01-06 00:00:00');
insEntry($otherSite, $otherColId, 'e_bt_other', 'loop-other', 'LOOP OTHER SITE', 'published', null, '2026-01-07 00:00:00');
// 跨站但复用当前站点 collection_id 的脏数据也必须被 site_id 隔离
insEntry($otherSite, $colId, 'e_bt_cross', 'loop-cross', 'LOOP CROSS SITE', 'published', null, '2026-01-08 00:00:00');

$loopDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_bt_loop1',
        'columns' => [[
            'id' => 'col_bt_loop1',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_bt_loop1',
                'type' => 'loop',
                'settings' => ['collection' => 'posts', 'limit' => 10, 'offset' => 0, 'order' => 'recent'],
                'blocks' => [[
                    'id' => 'blk_bt_item1',
                    'type' => 'heading',
                    'data' => ['text' => 'ITEM FALLBACK'],
                    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
                ]],
                'empty_blocks' => [[
                    'id' => 'blk_bt_empty1',
                    'type' => 'paragraph',
                    'data' => ['text' => 'EMPTY STATE TEXT'],
                ]],
            ]],
        ]],
    ]],
]);
$loopHtml = ElementRenderer::render($loopDoc, bctx($siteId));
ok('loop 渲染已发布条目并绑定 loopItem 标题', str_contains($loopHtml, 'LOOP TWO') && str_contains($loopHtml, 'LOOP ONE'));
ok('loop 排除草稿/跨站/其他语言条目', !str_contains($loopHtml, 'LOOP DRAFT') && !str_contains($loopHtml, 'LOOP OTHER SITE') && !str_contains($loopHtml, 'LOOP CROSS SITE') && !str_contains($loopHtml, 'LOOP JA'));
$posTwo = strpos($loopHtml, 'LOOP TWO');
$posOne = strpos($loopHtml, 'LOOP ONE');
ok('loop recent 排序（新→旧）', $posTwo !== false && $posOne !== false && $posTwo < $posOne);
ok('loop 每项生成项包装', substr_count($loopHtml, 'el-loop-item') === 2);

$limitOneDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_bt_loop2',
        'columns' => [[
            'id' => 'col_bt_loop2',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_bt_loop2',
                'type' => 'loop',
                'settings' => ['collection' => 'posts', 'limit' => 1, 'order' => 'oldest'],
                'blocks' => [[
                    'id' => 'blk_bt_item2',
                    'type' => 'heading',
                    'data' => ['text' => 'X'],
                    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
                ]],
            ]],
        ]],
    ]],
]);
$limitOneHtml = ElementRenderer::render($limitOneDoc, bctx($siteId));
ok('loop limit=1 + oldest 仅渲染最早一条', str_contains($limitOneHtml, 'LOOP ONE') && !str_contains($limitOneHtml, 'LOOP TWO'));

$clampDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_bt_loop3',
        'columns' => [[
            'id' => 'col_bt_loop3',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_bt_loop3',
                'type' => 'loop',
                'settings' => ['collection' => 'posts', 'limit' => 999, 'offset' => 99999],
                'blocks' => [],
            ]],
        ]],
    ]],
]);
$loopSettings = $clampDoc['sections'][0]['columns'][0]['blocks'][0]['settings'] ?? [];
ok('loop limit/offset 超出被钳制', ($loopSettings['limit'] ?? 0) === 50 && ($loopSettings['offset'] ?? -1) === 1000);

$emptyColId = insCollection($siteId, 'emptycol');
$emptyDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_bt_loop4',
        'columns' => [[
            'id' => 'col_bt_loop4',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_bt_loop4',
                'type' => 'loop',
                'settings' => ['collection' => 'emptycol', 'limit' => 5],
                'blocks' => [[
                    'id' => 'blk_bt_item4',
                    'type' => 'paragraph',
                    'data' => ['text' => 'SHOULD NOT SHOW'],
                ]],
                'empty_blocks' => [[
                    'id' => 'blk_bt_empty4',
                    'type' => 'paragraph',
                    'data' => ['text' => 'EMPTY BLOCKS CONTENT'],
                ]],
            ]],
        ]],
    ]],
]);
$emptyHtml = ElementRenderer::render($emptyDoc, bctx($siteId));
ok('loop 空结果渲染 empty_blocks', str_contains($emptyHtml, 'EMPTY BLOCKS CONTENT') && !str_contains($emptyHtml, 'SHOULD NOT SHOW'));

$nestedLoopRaw = [
    'sections' => [[
        'id' => 'sec_bt_loop5',
        'columns' => [[
            'id' => 'col_bt_loop5',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_bt_loop5',
                'type' => 'loop',
                'settings' => ['collection' => 'posts', 'limit' => 2],
                'blocks' => [[
                    'id' => 'el_bt_loopinner',
                    'type' => 'loop',
                    'settings' => ['collection' => 'posts', 'limit' => 2],
                    'blocks' => [['id' => 'blk_bt_inner', 'type' => 'paragraph', 'data' => ['text' => 'INNER LOOP CONTENT']]],
                ]],
            ]],
        ]],
    ]],
];
$nestedLoopDoc = ElementDocument::normalizeDoc($nestedLoopRaw);
$innerBlocks = $nestedLoopDoc['sections'][0]['columns'][0]['blocks'][0]['blocks'] ?? [];
ok('loop 嵌套 loop 在规范化阶段丢弃', $innerBlocks === []);
$nestedHtml = ElementRenderer::render($nestedLoopDoc, bctx($siteId));
ok('被拒绝的内层 loop 不渲染', !str_contains($nestedHtml, 'INNER LOOP CONTENT'));

echo "\n== 3. 其他数据源：site_field / term_field / token / template_tag ==\n";
$siteBind = widgetDoc([
    'id' => 'blk_bt_site01',
    'type' => 'heading',
    'data' => ['text' => 'SITE FALLBACK'],
    'bindings' => ['text' => ['source' => 'site_field', 'key' => 'name']],
]);
$siteHtml = ElementRenderer::render($siteBind, bctx($siteId));
ok('site_field:name 绑定', str_contains($siteHtml, 'Binding Site') && !str_contains($siteHtml, 'SITE FALLBACK'));
$termBind = widgetDoc([
    'id' => 'blk_bt_term01',
    'type' => 'heading',
    'data' => ['text' => 'TERM FALLBACK'],
    'bindings' => ['text' => ['source' => 'term_field', 'key' => 'name']],
]);
$termHtml = ElementRenderer::render($termBind, bctx($siteId, ['term' => $terms]));
ok('term_field:name 绑定', str_contains($termHtml, 'Guides Term'));
$tokenBind = widgetDoc([
    'id' => 'blk_bt_tok01',
    'type' => 'heading',
    'data' => ['text' => 'TOKEN FALLBACK'],
    'bindings' => ['text' => ['source' => 'token', 'key' => 'accent']],
]);
$tokenHtml = ElementRenderer::render($tokenBind, bctx($siteId));
ok('token 绑定读取解析后的令牌', str_contains($tokenHtml, '#00aa00'));
$ttSite = widgetDoc([
    'id' => 'blk_bt_tt01',
    'type' => 'heading',
    'data' => ['text' => 'TAG FALLBACK'],
    'bindings' => ['text' => ['source' => 'template_tag', 'key' => 'site:name']],
]);
$ttHtml = ElementRenderer::render($ttSite, bctx($siteId));
ok('template_tag site:name 绑定', str_contains($ttHtml, 'Binding Site'));
$ttField = widgetDoc([
    'id' => 'blk_bt_tt02',
    'type' => 'heading',
    'data' => ['text' => 'TAG FIELD FALLBACK'],
    'bindings' => ['text' => ['source' => 'template_tag', 'key' => 'field:summary limit=40']],
]);
$ttFieldHtml = ElementRenderer::render($ttField, bctx($siteId, ['entry' => $entryA]));
ok('template_tag field:summary 绑定', str_contains($ttFieldHtml, 'Entry A Summary'));

$bindCtx = [
    'siteId' => $siteId,
    'site' => ['id' => $siteId, 'name' => 'Binding Site', 'slug' => 'bt'],
    'entry' => $entryA,
    'loopItem' => null,
    'term' => $terms,
    'tokens' => DesignTokens::sanitize(['accent' => '#00aa00']),
    'ctx' => [],
    'locale' => 'en',
];
ok('非法 source 返回 fallback', ElementBindings::resolveBinding(['source' => 'evil', 'key' => 'title'], $bindCtx, 'FB') === 'FB');
ok('保留键 entry_field 返回 fallback', ElementBindings::resolveBinding(['source' => 'entry_field', 'key' => '_blocks'], $bindCtx, 'FB') === 'FB');
ok('未知 token 返回 fallback', ElementBindings::resolveBinding(['source' => 'token', 'key' => 'nope'], $bindCtx, 'FB') === 'FB');
ok('敏感 site_field 返回 fallback', ElementBindings::resolveBinding(['source' => 'site_field', 'key' => 'secret'], $bindCtx, 'FB') === 'FB');
ok('非法 template_tag key 返回 fallback', ElementBindings::resolveBinding(['source' => 'template_tag', 'key' => '<script>alert(1)</script>'], $bindCtx, 'FB') === 'FB');

echo "\n== 4. 输出清洗（XSS / 非法 URL） ==\n";
$entryEvil = [
    'id' => 'e_bt_evil',
    'site_id' => $siteId,
    'slug' => 'evil',
    'data' => [
        'title' => '<script>alert(1)</script>EVIL TITLE',
        'button_url' => 'javascript:alert(1)',
        'rich' => '<img src="/x.png" onerror="alert(1)">SAFE RICH',
    ],
];
$evilHead = widgetDoc([
    'id' => 'blk_bt_evil1',
    'type' => 'heading',
    'data' => ['text' => 'SAFE FALLBACK'],
    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
]);
$evilHeadHtml = ElementRenderer::render($evilHead, bctx($siteId, ['entry' => $entryEvil]));
ok('文本绑定剥离脚本/标签', !str_contains($evilHeadHtml, '<script') && !str_contains($evilHeadHtml, '</script>') && str_contains($evilHeadHtml, 'EVIL TITLE'));
$evilCta = widgetDoc([
    'id' => 'blk_bt_evil2',
    'type' => 'cta',
    'data' => ['title' => 'CTA', 'button_text' => 'Go', 'button_url' => 'https://safe.example/'],
    'bindings' => ['button_url' => ['source' => 'entry_field', 'key' => 'button_url']],
]);
$evilCtaHtml = ElementRenderer::render($evilCta, bctx($siteId, ['entry' => $entryEvil]));
ok('URL 绑定拒绝 javascript 协议', !str_contains($evilCtaHtml, 'javascript:') && !str_contains($evilCtaHtml, 'alert(1)'));
$evilRich = widgetDoc([
    'id' => 'blk_bt_evil3',
    'type' => 'richtext',
    'data' => ['html' => '<p>SAFE FALLBACK</p>'],
    'bindings' => ['html' => ['source' => 'entry_field', 'key' => 'rich']],
]);
$evilRichHtml = ElementRenderer::render($evilRich, bctx($siteId, ['entry' => $entryEvil]));
ok('富文本绑定净化事件属性', !str_contains($evilRichHtml, 'onerror') && str_contains($evilRichHtml, 'SAFE RICH'));

echo "\n== 5. 节点级 when（container/template_ref/loop/widget/soul/机器字段拒绝） ==\n";
seedTpl($siteId, 'etpl_btwhen001', [
    'sections' => [[
        'id' => 'sec_bt_tplwhen',
        'columns' => [[
            'id' => 'col_bt_tplwhen',
            'width' => 1,
            'blocks' => [['id' => 'blk_bt_tplwhen', 'type' => 'heading', 'data' => ['text' => 'TPL WHEN TEXT']]],
        ]],
    ]],
]);
Db::insert('audience_groups', [
    'id' => 'soul_bt0001',
    'site_id' => $siteId,
    'name' => 'bt-fb-soul',
    'conditions_json' => json_encode(['all' => [['field' => 'utm_source', 'op' => 'eq', 'value' => 'fb']]]),
    'note' => null,
    'status' => 'active',
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
    'deleted_at' => null,
]);
$whenDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_btwhen001',
        'columns' => [[
            'id' => 'col_btwhen001',
            'width' => 1,
            'blocks' => [
                [
                    'id' => 'el_btcntwhen1',
                    'type' => 'container',
                    'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]],
                    'settings' => ['direction' => 'column'],
                    'blocks' => [['id' => 'blk_btcntwhen1', 'type' => 'heading', 'data' => ['text' => 'CONTAINER MOBILE ONLY']]],
                ],
                [
                    'id' => 'el_btloopwhen1',
                    'type' => 'loop',
                    'when' => ['all' => [['field' => 'utm_source', 'op' => 'eq', 'value' => 'ad']]],
                    'settings' => ['collection' => 'posts', 'limit' => 1],
                    'blocks' => [[
                        'id' => 'blk_btloopwhen1',
                        'type' => 'heading',
                        'data' => ['text' => 'X'],
                        'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
                    ]],
                ],
                [
                    'id' => 'el_bttplwhen1',
                    'type' => 'template_ref',
                    'template_id' => 'etpl_btwhen001',
                    'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]],
                ],
                [
                    'id' => 'blk_btsoulwhen1',
                    'type' => 'heading',
                    'data' => ['text' => 'SOUL WHEN TEXT'],
                    'when' => 'soul:bt-fb-soul',
                ],
                [
                    'id' => 'blk_btmachine01',
                    'type' => 'heading',
                    'data' => ['text' => 'MACHINE FIELD TEXT'],
                    'when' => ['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => true]]],
                ],
            ],
        ]],
    ]],
]);
$desktopHtml = ElementRenderer::render($whenDoc, bctx($siteId, ['ctx' => ['device' => 'desktop', 'utm_source' => 'other']]));
ok('container/template_ref when 不命中隐藏', !str_contains($desktopHtml, 'CONTAINER MOBILE ONLY') && !str_contains($desktopHtml, 'TPL WHEN TEXT'));
ok('loop/soul when 不命中隐藏', !str_contains($desktopHtml, 'LOOP ONE') && !str_contains($desktopHtml, 'SOUL WHEN TEXT'));
$mobileHtml = ElementRenderer::render($whenDoc, bctx($siteId, ['ctx' => ['device' => 'mobile', 'utm_source' => 'fb']]));
ok('container/template_ref when 命中显示', str_contains($mobileHtml, 'CONTAINER MOBILE ONLY') && str_contains($mobileHtml, 'TPL WHEN TEXT'));
$adHtml = ElementRenderer::render($whenDoc, bctx($siteId, ['ctx' => ['device' => 'mobile', 'utm_source' => 'ad']]));
ok('loop when 命中渲染条目', str_contains($adHtml, 'LOOP TWO') && !str_contains($adHtml, 'LOOP ONE'));
ok('soul when 命中显示', str_contains($mobileHtml, 'SOUL WHEN TEXT'));
$machineHtml = ElementRenderer::render($whenDoc, bctx($siteId, ['ctx' => ['device' => 'desktop', 'utm_source' => 'other']]));
ok('when 中机器判定字段被拒绝（节点不被分流隐藏）', str_contains($machineHtml, 'MACHINE FIELD TEXT'));

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

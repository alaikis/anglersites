<?php
/**
 * 统一渲染器测试（ElementRenderer + PageDesign/Render 接入）
 * 用法：php tests/elementor_render_test.php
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
if (!is_file($root . '/app/ElementTemplates.php') || !is_file($root . '/app/ElementRenderer.php')) {
    fwrite(STDERR, "缺少 app/ElementTemplates.php 或 app/ElementRenderer.php（尚未实现）\n");
    exit(1);
}
require $root . '/app/ElementTemplates.php';
require $root . '/app/ElementRenderer.php';
require $root . '/app/Render.php';
require $root . '/app/PageDesign.php';

Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/elementor_render_test.sqlite';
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

/** 构造渲染上下文包 */
function rctx(string $siteId = '', array $conditions = [], array $extra = []): array
{
    return array_merge([
        'siteId' => $siteId,
        'site' => $siteId !== '' ? ['id' => $siteId, 'name' => '测试站', 'slug' => 'rt'] : null,
        'ctx' => $conditions,
        'entry' => null,
        'loopItem' => null,
        'term' => null,
        'locale' => 'en',
        'tokens' => null,
    ], $extra);
}

function seedTpl(string $siteId, string $id, array $doc, string $status = 'published', string $type = 'section'): void
{
    Db::insert('element_templates', [
        'id' => $id,
        'site_id' => $siteId,
        'kind' => 'library',
        'type' => $type,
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

echo "== 1. page 模式：section/column/container 嵌套 + 响应式 CSS ==\n";
$pageDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rt000001',
        'settings' => ['bg' => '#111111'],
        'columns' => [[
            'id' => 'col_rt000001',
            'width' => 1,
            'blocks' => [
                [
                    'id' => 'blk_rt_head01',
                    'type' => 'heading',
                    'data' => ['text' => 'Hello Render'],
                    'style' => ['font_size' => 28],
                    'responsive' => ['tablet' => ['font_size' => 24], 'mobile' => ['font_size' => 20]],
                ],
                [
                    'id' => 'el_rt_cont01',
                    'type' => 'container',
                    'settings' => ['direction' => 'row', 'gap' => 24, 'align' => 'center', 'justify' => 'space-between'],
                    'style' => ['padding' => 8],
                    'blocks' => [
                        ['id' => 'blk_rt_para01', 'type' => 'paragraph', 'data' => ['text' => 'Inside Container']],
                        [
                            'id' => 'el_rt_cont02',
                            'type' => 'container',
                            'settings' => ['direction' => 'column', 'gap' => 6],
                            'blocks' => [
                                ['id' => 'blk_rt_deep01', 'type' => 'paragraph', 'data' => ['text' => 'Deep Nested']],
                            ],
                        ],
                    ],
                ],
            ],
        ]],
    ]],
]);
$html = ElementRenderer::render($pageDoc, rctx('', ['device' => 'desktop']));
ok('section/column 包装与 data-el-id', str_contains($html, '<section class="pd-section"') && str_contains($html, 'data-el-id="sec_rt000001"') && str_contains($html, 'pd-col') && str_contains($html, 'data-el-id="col_rt000001"'));
ok('section 背景保留', str_contains($html, 'background:#111111'));
ok('组件内容与基础样式输出', str_contains($html, 'Hello Render') && str_contains($html, 'font-size:28px'));
ok('container 嵌套渲染与 flex 样式', str_contains($html, 'class="el-container"') && str_contains($html, 'data-el-id="el_rt_cont01"') && str_contains($html, 'display:flex') && str_contains($html, 'flex-direction:row') && str_contains($html, 'gap:24px') && str_contains($html, 'justify-content:space-between') && str_contains($html, 'padding:8px'));
ok('container 内组件渲染', str_contains($html, 'Inside Container') && str_contains($html, 'Deep Nested') && str_contains($html, 'data-el-id="el_rt_cont02"'));

ok('tablet 响应式媒体查询', str_contains($html, '@media (max-width:1024px)') && str_contains($html, '[data-blkref="blk_rt_head01"]{font-size:24px !important'));
ok('mobile 响应式媒体查询', str_contains($html, '@media (max-width:640px)') && str_contains($html, '[data-blkref="blk_rt_head01"]{font-size:20px !important'));

echo "\n== 2. when 条件门控（内联 + soul） ==\n";
$soulSite = 'rt_soul_' . bin2hex(random_bytes(3));
Db::insert('audience_groups', [
    'id' => 'soul_rt0001',
    'site_id' => $soulSite,
    'name' => 'rt-mobile-soul',
    'conditions_json' => json_encode(['all' => [['field' => 'utm_source', 'op' => 'eq', 'value' => 'fb']]]),
    'note' => null,
    'status' => 'active',
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
    'deleted_at' => null,
]);
$whenDoc = ElementDocument::normalizeDoc([
    'sections' => [
        [
            'id' => 'sec_rtwhen01',
            'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]],
            'columns' => [[
                'id' => 'col_rtwhen01',
                'width' => 1,
                'blocks' => [['id' => 'blk_rtwhen01', 'type' => 'heading', 'data' => ['text' => 'MOBILE ONLY']]],
            ]],
        ],
        [
            'id' => 'sec_rtwhen02',
            'columns' => [[
                'id' => 'col_rtwhen02',
                'width' => 1,
                'blocks' => [[
                    'id' => 'blk_rtwhen02',
                    'type' => 'heading',
                    'data' => ['text' => 'SOUL HIT'],
                    'when' => 'soul:rt-mobile-soul',
                ]],
            ]],
        ],
    ],
]);
$desktop = ElementRenderer::render($whenDoc, rctx($soulSite, ['device' => 'desktop', 'utm_source' => 'google']));
ok('条件不命中跳过 section/block', !str_contains($desktop, 'MOBILE ONLY') && !str_contains($desktop, 'SOUL HIT'));
$mobile = ElementRenderer::render($whenDoc, rctx($soulSite, ['device' => 'mobile', 'utm_source' => 'fb']));
ok('条件命中渲染 section 与 soul block', str_contains($mobile, 'MOBILE ONLY') && str_contains($mobile, 'SOUL HIT'));

echo "\n== 3. 16 组件在容器内渲染（hero/heading/paragraph/image） ==\n";
$widgetsDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rtwid001',
        'columns' => [[
            'id' => 'col_rtwid001',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_rtwidbox1',
                'type' => 'container',
                'settings' => ['direction' => 'column', 'gap' => 12],
                'blocks' => [
                    ['id' => 'blk_rt_hero1', 'type' => 'hero', 'data' => ['title' => 'Hero Title RT', 'button_text' => 'Go']],
                    ['id' => 'blk_rt_head2', 'type' => 'heading', 'data' => ['text' => 'Heading Title RT']],
                    ['id' => 'blk_rt_para2', 'type' => 'paragraph', 'data' => ['text' => 'Paragraph Text RT']],
                    ['id' => 'blk_rt_imag1', 'type' => 'image', 'data' => ['src' => '/media/rt-image.jpg', 'alt' => 'RT Alt']],
                ],
            ]],
        ]],
    ]],
]);
$widgetsHtml = ElementRenderer::render($widgetsDoc, rctx());
ok('四类组件在容器内渲染', str_contains($widgetsHtml, 'Hero Title RT') && str_contains($widgetsHtml, 'Heading Title RT') && str_contains($widgetsHtml, 'Paragraph Text RT') && str_contains($widgetsHtml, 'RT Alt'));
ok('组件节点标记完整', str_contains($widgetsHtml, 'data-blk="blk_rt_hero1"') && str_contains($widgetsHtml, 'data-blk="blk_rt_head2"') && str_contains($widgetsHtml, 'data-blk="blk_rt_para2"') && str_contains($widgetsHtml, 'data-blk="blk_rt_imag1"') && str_contains($widgetsHtml, '<img'));

echo "\n== 4. entry 模式旧 _blocks 兼容（字节级一致） ==\n";
$legacyBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_rtlg0001', 'type' => 'heading', 'data' => ['text' => 'Entry Legacy 1']],
    ['id' => 'blk_rtlg0002', 'type' => 'paragraph', 'data' => ['text' => 'Entry Legacy 2']],
]);
$expectedEntry = Blocks::renderDocument($legacyBlocks, ['device' => 'desktop']);
$entryHtml = ElementRenderer::render(ElementDocument::fromEntryBlocks($legacyBlocks), rctx('', ['device' => 'desktop']), ['mode' => 'entry']);
ok('entry 旧块与 Blocks::renderDocument 字节一致', $entryHtml === $expectedEntry, substr($entryHtml, 0, 120) . ' VS ' . substr($expectedEntry, 0, 120));
ok('entry 旧块无额外样式/响应式', !str_contains($entryHtml, '@media') && str_contains($entryHtml, '<div class="blk-doc">'));

$freeBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_rtfr0001', 'type' => 'heading', 'data' => ['text' => 'Free Entry'], 'layout' => ['mode' => 'free', 'x' => 100, 'y' => 200, 'w' => 600, 'h' => 80, 'z' => 5]],
]);
$expectedFree = Blocks::renderDocument($freeBlocks, []);
$freeHtml = ElementRenderer::render(ElementDocument::fromEntryBlocks($freeBlocks), rctx(), ['mode' => 'entry']);
ok('entry 自由画布输出兼容', $freeHtml === $expectedFree && str_contains($freeHtml, 'blk-doc--free'));

$entryRow = ['id' => 'e_rt00001', 'site_id' => '', 'slug' => 'rt-entry', 'collection_id' => 'c1', 'data' => ['title' => 'RT Entry', '_blocks' => $legacyBlocks]];
$viaRender = Render::entryBody($entryRow, ['device' => 'desktop'], false);
ok('Render::entryBody 优先走统一渲染器', $viaRender === $expectedEntry, substr($viaRender, 0, 120));

echo "\n== 5. template_ref 内联 / 缺失 / 草稿 / 循环 ==\n";
$tplSite = 'rt_tpl_' . bin2hex(random_bytes(3));
seedTpl($tplSite, 'etpl_rtinline01', [
    'sections' => [[
        'id' => 'sec_tplinline',
        'columns' => [[
            'id' => 'col_tplinline',
            'width' => 1,
            'blocks' => [['id' => 'blk_tplinline', 'type' => 'heading', 'data' => ['text' => 'FROM TEMPLATE A']]],
        ]],
    ]],
]);
$refDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rtref001',
        'columns' => [[
            'id' => 'col_rtref001',
            'width' => 1,
            'blocks' => [['id' => 'el_rt_ref01', 'type' => 'template_ref', 'template_id' => 'etpl_rtinline01']],
        ]],
    ]],
]);
$refHtml = ElementRenderer::render($refDoc, rctx($tplSite));
ok('template_ref 内联渲染模板内容', str_contains($refHtml, 'FROM TEMPLATE A') && str_contains($refHtml, 'class="el-template-ref"') && str_contains($refHtml, 'data-el-id="el_rt_ref01"'));

$missingDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rtmiss01',
        'columns' => [[
            'id' => 'col_rtmiss01',
            'width' => 1,
            'blocks' => [['id' => 'el_rt_ref02', 'type' => 'template_ref', 'template_id' => 'etpl_rtmissing1']],
        ]],
    ]],
]);
$missingResult = ElementRenderer::renderResult($missingDoc, rctx($tplSite));
ok('缺失模板安全空输出', $missingResult['html'] === '');
ok('缺失模板返回诊断', count($missingResult['diagnostics'] ?? []) > 0 && str_contains(json_encode($missingResult['diagnostics'], JSON_UNESCAPED_UNICODE), 'template_missing'));

seedTpl($tplSite, 'etpl_rtdraft001', [
    'sections' => [[
        'id' => 'sec_tpldraft1',
        'columns' => [[
            'id' => 'col_tpldraft1',
            'width' => 1,
            'blocks' => [['id' => 'blk_tpldraft1', 'type' => 'heading', 'data' => ['text' => 'DRAFT TEMPLATE SECRET']]],
        ]],
    ]],
], 'draft');
$draftDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rtdraft01',
        'columns' => [[
            'id' => 'col_rtdraft01',
            'width' => 1,
            'blocks' => [['id' => 'el_rt_ref03', 'type' => 'template_ref', 'template_id' => 'etpl_rtdraft001']],
        ]],
    ]],
]);
$draftFront = ElementRenderer::renderResult($draftDoc, rctx($tplSite));
ok('前台不渲染未发布模板', !str_contains($draftFront['html'], 'DRAFT TEMPLATE SECRET'));
ok('未发布模板诊断', str_contains(json_encode($draftFront['diagnostics'], JSON_UNESCAPED_UNICODE), 'template_unpublished'));
$draftEditor = ElementRenderer::render($draftDoc, rctx($tplSite), ['editor' => true]);
ok('编辑器模式可见草稿模板', str_contains($draftEditor, 'DRAFT TEMPLATE SECRET'));

seedTpl($tplSite, 'etpl_rtcycle001', [
    'sections' => [[
        'id' => 'sec_tplc1',
        'columns' => [[
            'id' => 'col_tplc1',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_tplc1', 'type' => 'heading', 'data' => ['text' => 'CYCLE C CONTENT']],
                ['id' => 'el_tplc1ref', 'type' => 'template_ref', 'template_id' => 'etpl_rtcycle002'],
            ],
        ]],
    ]],
]);
seedTpl($tplSite, 'etpl_rtcycle002', [
    'sections' => [[
        'id' => 'sec_tplc2',
        'columns' => [[
            'id' => 'col_tplc2',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_tplc2', 'type' => 'heading', 'data' => ['text' => 'CYCLE D CONTENT']],
                ['id' => 'el_tplc2ref', 'type' => 'template_ref', 'template_id' => 'etpl_rtcycle001'],
            ],
        ]],
    ]],
]);
$cycleDoc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_rtcycle0',
        'columns' => [[
            'id' => 'col_rtcycle0',
            'width' => 1,
            'blocks' => [['id' => 'el_rt_ref04', 'type' => 'template_ref', 'template_id' => 'etpl_rtcycle001']],
        ]],
    ]],
]);
$cycleResult = ElementRenderer::renderResult($cycleDoc, rctx($tplSite));
$cycleJson = json_encode($cycleResult, JSON_UNESCAPED_UNICODE);
ok('模板循环引用安全降级有诊断', is_string($cycleResult['html']) && str_contains($cycleResult['html'], 'CYCLE C CONTENT') && str_contains($cycleJson, 'template_cycle'));

echo "\n== 6. PageDesign 旧文档接入兼容 ==\n";
$renderDoc = PageDesign::normalizeDoc([
    'sections' => [[
        'id' => 'sec_a',
        'settings' => ['bg' => '#111'],
        'columns' => [[
            'id' => 'col_a',
            'width' => 1,
            'blocks' => [['type' => 'heading', 'data' => ['text' => 'Test']]],
        ]],
    ]],
]);
$phtml = PageDesign::render($renderDoc);
ok('PageDesign::render 保留结构/样式/内容', str_contains($phtml, '<section class="pd-section"') && str_contains($phtml, 'background:#111') && str_contains($phtml, 'Test') && str_contains($phtml, 'pd-col') && str_contains($phtml, 'pd-doc'));
ok('PageDesign 空文档返回空串', PageDesign::render(PageDesign::normalizeDoc([])) === '');
$freeDesign = PageDesign::normalizeDoc([
    'sections' => [[
        'id' => 'sec_f',
        'columns' => [[
            'id' => 'col_f',
            'width' => 1,
            'blocks' => [['type' => 'heading', 'data' => ['text' => 'Free'], 'layout' => ['mode' => 'free', 'x' => 100, 'y' => 200, 'w' => 300, 'h' => 50]]],
        ]],
    ]],
]);
$fhtml = PageDesign::render($freeDesign);
ok('PageDesign 自由画布兼容', str_contains($fhtml, 'blk-doc--free') || str_contains($fhtml, 'position:absolute'));
$pcss = PageDesign::css(['tokens' => ['accent' => '#ff0000', 'bg' => '#fff', 'radius' => 8]]);
ok('PageDesign::css 令牌输出', str_contains($pcss, '--t-accent') && str_contains($pcss, '--t-radius:8px'));
ok('PageDesign::css 空 tokens 返回空串', PageDesign::css([]) === '');

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

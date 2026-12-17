<?php
/**
 * Elementor 统一文档模型测试（ElementDocument）
 * 用法：php tests/elementor_document_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Blocks.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
if (!is_file($root . '/app/ElementDocument.php')) {
    fwrite(STDERR, "缺少 app/ElementDocument.php（尚未实现）\n");
    exit(1);
}
require $root . '/app/ElementDocument.php';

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

function expect422(callable $fn, string $label): void
{
    try {
        $fn();
        ok($label, false, '未抛出 422');
    } catch (HttpError $e) {
        ok($label, $e->status === 422, 'status=' . $e->status);
    }
}

echo "== 1. 规范化 v2 文档（容器/结构节点/样式/响应式/条件/绑定） ==\n";
$doc = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_test0001',
        'settings' => ['bg' => '#112233', 'padding' => '40 0', 'max_width' => 1100, 'gap' => 12, 'evil' => 'x'],
        'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]],
        'columns' => [[
            'id' => 'col_test0001',
            'width' => 2,
            'blocks' => [
                [
                    'id' => 'blk_heading01',
                    'type' => 'heading',
                    'data' => ['text' => 'Hello', 'level' => '2'],
                    'style' => ['color' => '#ff0000', 'font_size' => 28],
                    'responsive' => ['mobile' => ['font_size' => 20]],
                    'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]],
                    'bindings' => ['text' => ['source' => 'entry_field', 'key' => 'title']],
                ],
                [
                    'id' => 'el_container1',
                    'type' => 'container',
                    'settings' => ['direction' => 'row', 'gap' => 24, 'align' => 'center', 'justify' => 'space-between', 'wrap' => true, 'max_width' => 1000],
                    'style' => ['padding' => 16],
                    'blocks' => [[
                        'id' => 'el_container2',
                        'type' => 'container',
                        'settings' => ['direction' => 'column'],
                        'blocks' => [[
                            'id' => 'el_container3',
                            'type' => 'container',
                            'settings' => ['direction' => 'row'],
                            'blocks' => [
                                ['id' => 'blk_para0001', 'type' => 'paragraph', 'data' => ['text' => 'Deep']],
                                ['id' => 'el_container4', 'type' => 'container', 'settings' => [], 'blocks' => []],
                            ],
                        ]],
                    ]],
                ],
                ['id' => 'el_ref000001', 'type' => 'template_ref', 'template_id' => 'etpl_abcdef123456'],
                [
                    'id' => 'el_loop00001',
                    'type' => 'loop',
                    'settings' => ['collection' => 'posts', 'limit' => 10, 'offset' => 0, 'order' => 'recent'],
                    'blocks' => [['id' => 'blk_head0002', 'type' => 'heading', 'data' => ['text' => 'Item']]],
                    'empty_blocks' => [['id' => 'blk_empty001', 'type' => 'paragraph', 'data' => ['text' => 'Empty']]],
                ],
            ],
        ]],
    ]],
]);

ok('version=2', ($doc['version'] ?? 0) === 2);
$sec = $doc['sections'][0] ?? [];
ok('section 设置白名单保留，未知名丢弃', ($sec['settings']['bg'] ?? '') === '#112233' && ($sec['settings']['gap'] ?? 0) === 12 && !isset($sec['settings']['evil']));
ok('section when 保留', is_array($sec['when'] ?? null));
$col = $sec['columns'][0] ?? [];
$blocks = $col['blocks'] ?? [];
ok('column width 保留', ($col['width'] ?? 0) === 2);
$heading = $blocks[0] ?? [];
ok('组件基础字段清洗', ($heading['data']['text'] ?? '') === 'Hello' && ($heading['style']['color'] ?? '') === '#ff0000' && ($heading['style']['font_size'] ?? 0) === 28);
ok('组件 responsive 保留', ($heading['responsive']['mobile']['font_size'] ?? 0) === 20);
ok('组件 when 保留', is_array($heading['when'] ?? null));
ok('组件 bindings 保留', ($heading['bindings']['text']['source'] ?? '') === 'entry_field' && ($heading['bindings']['text']['key'] ?? '') === 'title');
$c1 = $blocks[1] ?? [];
ok('container 设置清洗保留', ($c1['type'] ?? '') === 'container' && ($c1['settings']['direction'] ?? '') === 'row' && ($c1['settings']['gap'] ?? 0) === 24 && ($c1['settings']['justify'] ?? '') === 'space-between');
$c2 = $c1['blocks'][0] ?? [];
$c3 = $c2['blocks'][0] ?? [];
ok('container 嵌套 3 层保留', ($c2['type'] ?? '') === 'container' && ($c3['type'] ?? '') === 'container' && count($c3['blocks'] ?? []) === 1);
$c3types = array_column($c3['blocks'] ?? [], 'type');
ok('container 第 4 层被丢弃', !in_array('container', $c3types, true), implode(',', $c3types));
$para = $c3['blocks'][0] ?? [];
ok('深层组件保留', ($para['type'] ?? '') === 'paragraph' && ($para['data']['text'] ?? '') === 'Deep');
$ref = $blocks[2] ?? [];
ok('template_ref 保留', ($ref['type'] ?? '') === 'template_ref' && ($ref['template_id'] ?? '') === 'etpl_abcdef123456');
$loop = $blocks[3] ?? [];
ok('loop 保留与设置清洗', ($loop['type'] ?? '') === 'loop' && ($loop['settings']['collection'] ?? '') === 'posts' && ($loop['settings']['limit'] ?? 0) === 10 && ($loop['settings']['order'] ?? '') === 'recent');
ok('loop 子节点与空态保留', count($loop['blocks'] ?? []) === 1 && count($loop['empty_blocks'] ?? []) === 1);

echo "\n== 2. 兼容旧 page_designs 文档与未知节点/循环嵌套 ==\n";
$legacy = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_legacy01',
        'settings' => [],
        'columns' => [[
            'id' => 'col_legacy01',
            'width' => 1,
            'blocks' => [['id' => 'blk_legacy01', 'type' => 'paragraph', 'data' => ['text' => 'old']]],
        ]],
    ]],
]);
ok('旧文档补 version=2 且结构保留', ($legacy['version'] ?? 0) === 2 && count($legacy['sections'] ?? []) === 1 && ($legacy['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'old');

$unknown = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_unk00001',
        'columns' => [[
            'id' => 'col_unk00001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_unknown1', 'type' => 'evil', 'data' => ['text' => 'x']],
                ['id' => 'el_ref_bad1', 'type' => 'template_ref', 'template_id' => 'javascript:alert(1)'],
                ['id' => 'blk_para0002', 'type' => 'paragraph', 'data' => ['text' => 'ok']],
            ],
        ]],
    ]],
]);
$unkTypes = array_column($unknown['sections'][0]['columns'][0]['blocks'] ?? [], 'type');
ok('未知组件与非法 template_ref 丢弃', $unkTypes === ['paragraph'], implode(',', $unkTypes));

$nestedLoop = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_loopnest',
        'columns' => [[
            'id' => 'col_loopnest',
            'width' => 1,
            'blocks' => [[
                'id' => 'el_loop_outer',
                'type' => 'loop',
                'settings' => ['collection' => 'posts'],
                'blocks' => [
                    ['id' => 'el_loop_inner', 'type' => 'loop', 'settings' => ['collection' => 'posts'], 'blocks' => []],
                    ['id' => 'blk_loop_ok01', 'type' => 'paragraph', 'data' => ['text' => 'x']],
                ],
            ]],
        ]],
    ]],
]);
$outer = $nestedLoop['sections'][0]['columns'][0]['blocks'][0] ?? [];
$outerTypes = array_column($outer['blocks'] ?? [], 'type');
ok('loop 内嵌套 loop 被丢弃', !in_array('loop', $outerTypes, true) && in_array('paragraph', $outerTypes, true), implode(',', $outerTypes));

echo "\n== 3. entry 适配器（fromEntryBlocks/toEntryBlocks） ==\n";
$entryBlocks = [
    ['id' => 'blk_entry001', 'type' => 'paragraph', 'data' => ['text' => 'entry body']],
    ['id' => 'el_entry_loop', 'type' => 'loop', 'settings' => ['collection' => 'posts', 'limit' => 3], 'blocks' => [
        ['id' => 'blk_entry002', 'type' => 'heading', 'data' => ['text' => 'card']],
    ]],
];
$entryDoc = ElementDocument::fromEntryBlocks($entryBlocks);
ok('entry 文档包装单 section 单 column', ($entryDoc['version'] ?? 0) === 2 && count($entryDoc['sections'] ?? []) === 1 && count($entryDoc['sections'][0]['columns'] ?? []) === 1);
$backBlocks = ElementDocument::toEntryBlocks($entryDoc);
ok('entry 块往返保持数量/类型/数据', count($backBlocks) === 2 && ($backBlocks[0]['id'] ?? '') === 'blk_entry001' && ($backBlocks[0]['data']['text'] ?? '') === 'entry body' && ($backBlocks[1]['type'] ?? '') === 'loop' && count($backBlocks[1]['blocks'] ?? []) === 1);
$emptyEntry = ElementDocument::normalizeDoc([], true);
ok('entry 空文档合法', ($emptyEntry['version'] ?? 0) === 2 && ($emptyEntry['sections'] ?? null) === []);
expect422(static function (): void {
    ElementDocument::normalizeDoc([
        'sections' => [
            ['id' => 'sec_multi001', 'columns' => [['id' => 'col_multi001', 'width' => 1, 'blocks' => []]]],
            ['id' => 'sec_multi002', 'columns' => [['id' => 'col_multi002', 'width' => 1, 'blocks' => []]]],
        ],
    ], true);
}, 'entry 模式限制单 section');
expect422(static function (): void {
    $d = ElementDocument::normalizeDoc([
        'sections' => [[
            'id' => 'sec_multi003',
            'columns' => [
                ['id' => 'col_multi003', 'width' => 1, 'blocks' => []],
                ['id' => 'col_multi004', 'width' => 1, 'blocks' => []],
            ],
        ]],
    ]);
    ElementDocument::toEntryBlocks($d);
}, 'toEntryBlocks 拒绝多 column');

echo "\n== 4. 样式/响应式清洗 ==\n";
$styled = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_style001',
        'columns' => [[
            'id' => 'col_style001',
            'width' => 1,
            'style' => ['bg' => 'red', 'color' => '#AABBCC', 'font_size' => 9999, 'radius' => -5, 'align' => 'evil'],
            'responsive' => ['tablet' => ['font_size' => 18, 'bg' => 'bad'], 'mobile' => ['padding' => 999], 'desktop' => ['font_size' => 99]],
            'blocks' => [],
        ]],
    ]],
]);
$sc = $styled['sections'][0]['columns'][0] ?? [];
ok('非法 hex 丢弃并保留合法颜色小写', !isset($sc['style']['bg']) && ($sc['style']['color'] ?? '') === '#aabbcc');
ok('越界字号裁剪到 72', ($sc['style']['font_size'] ?? 0) === 72);
ok('radius 裁剪在 [0,48]', ($sc['style']['radius'] ?? -1) >= 0 && ($sc['style']['radius'] ?? 99) <= 48);
ok('非法 align 丢弃', !isset($sc['style']['align']));
ok('responsive tablet 清洗', ($sc['responsive']['tablet']['font_size'] ?? 0) === 18 && !isset($sc['responsive']['tablet']['bg']));
ok('responsive mobile padding 裁剪到 120', ($sc['responsive']['mobile']['padding'] ?? 0) === 120);
ok('responsive 忽略 desktop/未知键', !isset($sc['responsive']['desktop']));

$badResponsive = ElementDocument::cleanResponsive('not-array');
ok('cleanResponsive 非法输入返回空数组', $badResponsive === []);

echo "\n== 5. 绑定与 when 条件清洗 ==\n";
$bound = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_bind0001',
        'columns' => [[
            'id' => 'col_bind0001',
            'width' => 1,
            'blocks' => [[
                'id' => 'blk_bind0001',
                'type' => 'heading',
                'data' => ['text' => 'fallback'],
                'bindings' => [
                    'text' => ['source' => 'entry_field', 'key' => 'title'],
                    'level' => ['source' => 'evil', 'key' => 'x'],
                    'unknown_field' => ['source' => 'entry_field', 'key' => 'x'],
                    'anchor' => ['source' => 'entry_field', 'key' => '_blocks'],
                ],
            ]],
        ]],
    ]],
]);
$bt = $bound['sections'][0]['columns'][0]['blocks'][0]['bindings'] ?? [];
ok('合法绑定保留', ($bt['text']['source'] ?? '') === 'entry_field' && ($bt['text']['key'] ?? '') === 'title');
ok('非法 source/未知字段/保留键绑定丢弃', !isset($bt['level']) && !isset($bt['unknown_field']) && !isset($bt['anchor']));
ok('cleanBindings 未知组件返回空', ElementDocument::cleanBindings('nope', ['text' => ['source' => 'entry_field', 'key' => 'title']]) === []);
$tt = ElementDocument::cleanBindings('heading', ['text' => ['source' => 'template_tag', 'key' => 'field:excerpt limit=80']]);
ok('template_tag 绑定合法 key 保留', ($tt['text']['key'] ?? '') === 'field:excerpt limit=80');
$badtt = ElementDocument::cleanBindings('heading', ['text' => ['source' => 'template_tag', 'key' => '<script>alert(1)</script>']]);
ok('template_tag 绑定非法 key 丢弃', $badtt === []);

$when = ElementDocument::normalizeDoc([
    'sections' => [[
        'id' => 'sec_when0001',
        'when' => 'soul:fb-ad-target',
        'columns' => [[
            'id' => 'col_when0001',
            'width' => 1,
            'blocks' => [
                ['id' => 'blk_when0001', 'type' => 'paragraph', 'data' => ['text' => 'ok'], 'when' => ['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => true]]]],
                ['id' => 'blk_when0002', 'type' => 'paragraph', 'data' => ['text' => 'ok2'], 'when' => ['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]]],
            ],
        ]],
    ]],
]);
ok('soul when 字符串保留', ($when['sections'][0]['when'] ?? '') === 'soul:fb-ad-target');
$w1 = $when['sections'][0]['columns'][0]['blocks'][0] ?? [];
$w2 = $when['sections'][0]['columns'][0]['blocks'][1] ?? [];
ok('含机器判定字段 when 被丢弃', ($w1['when'] ?? null) === null);
ok('合法内联 when 保留', is_array($w2['when'] ?? null) && ($w2['when']['all'][0]['field'] ?? '') === 'device');
ok('cleanWhen 非法值返回 null', ElementDocument::cleanWhen('soul:') === null && ElementDocument::cleanWhen('not-json') === null);

echo "\n== 6. 节点 ID 与上限 ==\n";
$noId = ElementDocument::normalizeDoc([
    'sections' => [[
        'columns' => [[
            'width' => 1,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'x']]],
        ]],
    ]],
]);
$sid = (string) ($noId['sections'][0]['id'] ?? '');
$cid = (string) ($noId['sections'][0]['columns'][0]['id'] ?? '');
$bid = (string) ($noId['sections'][0]['columns'][0]['blocks'][0]['id'] ?? '');
ok('缺省 ID 生成带前缀且合法', preg_match('/^sec_[a-f0-9]{8,20}$/', $sid) === 1 && preg_match('/^col_[a-f0-9]{8,20}$/', $cid) === 1 && preg_match('/^blk_[a-f0-9]{8,20}$/', $bid) === 1, "$sid|$cid|$bid");
ok('newId 使用指定前缀', preg_match('/^etpl_[a-f0-9]{8,20}$/', ElementDocument::newId('etpl')) === 1);

$bigSections = [];
for ($i = 0; $i < 101; $i++) {
    $bigSections[] = ['id' => 'sec_big' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'columns' => [['id' => 'col_big' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'width' => 1, 'blocks' => []]]];
}
expect422(static fn() => ElementDocument::normalizeDoc(['sections' => $bigSections]), 'section 数 101 抛 422');

$manyBlocks = [];
for ($i = 0; $i < 301; $i++) {
    $manyBlocks[] = ['id' => 'blk_many' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'type' => 'paragraph', 'data' => ['text' => 'x']];
}
expect422(static fn() => ElementDocument::normalizeDoc(['sections' => [['id' => 'sec_many0001', 'columns' => [['id' => 'col_many0001', 'width' => 1, 'blocks' => $manyBlocks]]]]]), '单列表块数 301 抛 422');

$hugeBlocks = [];
for ($i = 0; $i < 100; $i++) {
    $hugeBlocks[] = ['id' => 'blk_huge' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'type' => 'paragraph', 'data' => ['text' => str_repeat('长', 1000)]];
}
expect422(static fn() => ElementDocument::fromEntryBlocks($hugeBlocks), 'entry 文档超过 240000 字节抛 422');

echo "\n== 7. 模板文档规范化 ==\n";
$tpl = ElementDocument::normalizeTemplateDoc(['sections' => [['id' => 'sec_tpl00001', 'columns' => [['id' => 'col_tpl00001', 'width' => 1, 'blocks' => [['id' => 'blk_tpl00001', 'type' => 'heading', 'data' => ['text' => 'T']]]]]]]]);
ok('normalizeTemplateDoc 返回 v2', ($tpl['version'] ?? 0) === 2 && ($tpl['sections'][0]['columns'][0]['blocks'][0]['data']['text'] ?? '') === 'T');

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

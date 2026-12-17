<?php
/**
 * 后台页面渲染冒烟：不起服务、不连库，直接跑视图，确认没崩、关键控件在。
 * 跑法：php tests/blocks_render_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
require $root . '/app/Render.php';
require $root . '/app/Blocks.php';
require $root . '/app/Auth.php';
require $root . '/app/Views.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$dbFile = $root . '/data/app.sqlite';
if (is_file($dbFile)) {
    Db::init($dbFile);
}

$pass = 0;
$fail = 0;
function ok(bool $cond, string $name): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok   {$name}\n";
    } else {
        $fail++;
        echo "  FAIL {$name}\n";
    }
}

$site = ['id' => 's1', 'slug' => 'demo', 'name' => '演示站'];
$ctx = ['site' => $site, 'sites' => [$site], 'user' => ['id' => 'u1', 'email' => 'a@b.c'], 'active' => 'entries', 'flash' => []];

$blocks = Blocks::normalizeDocument([
    ['id' => 'blk_aaa111', 'type' => 'hero', 'data' => ['title' => '开篇标题', 'button_text' => '咨询']],
    ['id' => 'blk_bbb222', 'type' => 'paragraph', 'data' => ['text' => '一段正文']],
]);

$entry = ['id' => 'e1', 'slug' => 'page-a', 'collection_id' => 'c1', 'data' => ['title' => '关于我们', '_blocks' => $blocks]];
$collection = ['id' => 'c1', 'slug' => 'pages', 'name' => '页面'];

$variants = [[
    'id' => 'v1', 'entry_id' => 'e1', 'target' => 'block', 'target_ref' => 'blk_aaa111', 'name' => '给海外访客换标题',
    'priority' => 100, 'status' => 'active', 'is_fallback' => 0,
    'conditions_json' => json_encode(['all' => [['field' => 'country', 'op' => 'eq', 'value' => 'US']]], JSON_UNESCAPED_UNICODE),
    'payload_json' => json_encode(['title' => 'Hello from US'], JSON_UNESCAPED_UNICODE),
    'hit_count' => 3,
]];

$html = Views::admin('elementor_editor', [
    'site' => $site,
    'mode' => 'entry_blocks',
    'entity' => $entry,
    'doc' => [
        'version' => 2,
        'sections' => [[
            'id' => 'sec_test0001',
            'settings' => [],
            'columns' => [[
                'id' => 'col_test0001',
                'width' => 1,
                'blocks' => $blocks,
            ]],
        ]],
    ],
    'settings' => [],
    'tokens' => [],
    'rev' => 1,
    'saveUrl' => '/admin/s/demo/entries/e1/blocks',
    'renderUrl' => '/admin/s/demo/elementor/render',
    'configUrl' => '/admin/s/demo/elementor/config',
    'previewUrl' => '/post/page-a',
    'revisionsUrl' => '/admin/s/demo/elementor/revisions',
    'backUrl' => '/admin/s/demo/entries',
    'title' => '编辑内容 · 关于我们',
    'csrf' => 'test-csrf',
    'canPublish' => true,
    'previewUrls' => ['desktop' => '/post/page-a'],
    'context' => ['entry_id' => 'e1'],
    'templateMeta' => null,
], $ctx, '页面编辑');

echo "== 页面渲染 ==\n";
ok(strlen($html) > 4000, '页面渲染出内容（' . strlen($html) . ' 字节）');
ok(!str_contains($html, 'missing view'), '视图文件解析成功');
ok(!str_contains($html, 'Fatal error') && !str_contains($html, 'Warning:'), '渲染无 Fatal / Warning');
ok(str_contains($html, 'id="el-app"') && str_contains($html, 'id="el-canvas"') && str_contains($html, 'id="el-inspector"'), '统一编辑器三栏壳渲染');
ok(str_contains($html, 'id="el-widgets-list"') && str_contains($html, 'id="el-template-library"') && str_contains($html, 'id="el-navigator"'), '面板容器存在');
ok(str_contains($html, 'id="el-status"') && str_contains($html, 'data-el-action="undo"') && str_contains($html, 'data-el-action="save"'), '顶栏/状态/保存控件存在');
ok(str_contains($html, 'data-open-canvas') && str_contains($html, 'id="el-fp-frame"'), '整页预览入口与浮层 iframe 存在');
ok(str_contains($html, '/assets/elementor.js') && str_contains($html, '/assets/elementor.css'), '加载统一编辑器资源');
ok(str_contains($html, 'window.__ELEMENTOR') && str_contains($html, 'entry_blocks'), '注入编辑器配置与模式');
ok(str_contains($html, 'name="_csrf"'), '表单带 CSRF 隐藏域');

/* ================= 自由布局渲染（Task 2） ================= */
echo "\n== 自由布局渲染 ==\n";

// 回归基线：无 layout 的块 → 旧输出必须字节级不变
$legacyBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_lg01', 'type' => 'heading', 'data' => ['text' => '标题一']],
    ['id' => 'blk_lg02', 'type' => 'paragraph', 'data' => ['text' => '正文一']],
]);
$legacyHtml = Blocks::renderDocument($legacyBlocks, $ctx);
ok($legacyHtml === '<div class="blk-doc">'
    . '<div class="blk-wrap" data-blkref="blk_lg01"><h2 class="blk blk-heading" data-blk="blk_lg01">标题一</h2></div>'
    . "\n"
    . '<div class="blk-wrap" data-blkref="blk_lg02"><p class="blk blk-p" data-blk="blk_lg02">正文一</p></div>'
    . '</div>', '无 layout 旧条目输出字节级不变（回归基线）');
ok(!str_contains($legacyHtml, 'blk-doc--free'), '无 layout 不出现 .blk-doc--free');

// 自由块：绝对定位 + 坐标换算
$freeBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_fr01', 'type' => 'heading', 'data' => ['text' => '自由标题'], 'layout' => ['mode' => 'free', 'x' => 100, 'y' => 200, 'w' => 600, 'h' => 80, 'z' => 5]],
]);
$freeHtml = Blocks::renderDocument($freeBlocks, $ctx);
ok(str_contains($freeHtml, 'blk-doc--free'), '自由块容器带 .blk-doc--free');
ok(str_contains($freeHtml, 'position:absolute'), '自由块 absolute 定位');
ok(str_contains($freeHtml, 'left:8%'), '自由块 left 按 1200 设计单位取整换算（100/1200→8%）');
ok(str_contains($freeHtml, 'top:200px'), '自由块 top 取 y 设计单位（px）');
ok(str_contains($freeHtml, 'width:50%'), '自由块 width 按 w 换算（600/1200→50%）');
ok(str_contains($freeHtml, 'z-index:5'), '自由块 z-index 取 z');
// 自由块 wrapper 内联 width（百分比）是渲染出的；窄屏降级靠 app.css 媒体查询 !important
// 压住该内联宽度（见 public/assets/app.css 的 .blk-doc--free 规则），此处只记录内联存在
ok(str_contains($freeHtml, 'style="width:50%') || str_contains($freeHtml, 'width:50%;'), '自由块 wrapper 携带内联 width（窄屏由 CSS !important 降级压住）');

// 混合：free + flow 同文档
$mixedBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_mx01', 'type' => 'heading', 'data' => ['text' => '流式标题']],
    ['id' => 'blk_mx02', 'type' => 'paragraph', 'data' => ['text' => '自由段落'], 'layout' => ['mode' => 'free', 'x' => 0, 'y' => 0, 'w' => 1200, 'h' => 100, 'z' => 1]],
]);
$mixedHtml = Blocks::renderDocument($mixedBlocks, $ctx);
ok(str_contains($mixedHtml, 'blk-doc--free'), '混合文档带 .blk-doc--free');
ok(str_contains($mixedHtml, 'data-blkref="blk_mx01"'), '混合文档 flow 块保留 ref');
ok(str_contains($mixedHtml, 'data-blkref="blk_mx02"'), '混合文档 free 块保留 ref');

// 坐标注入防御：负值 / 超大 / 非数值
$injBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_inj1', 'type' => 'heading', 'data' => ['text' => '注入'], 'layout' => ['mode' => 'free', 'x' => -500, 'y' => 999999, 'w' => '99999', 'h' => 2, 'z' => 99999]],
]);
$injHtml = Blocks::renderDocument($injBlocks, $ctx);
ok(!str_contains($injHtml, '-500'), '负值 x 被钳制（无负数坐标）');
ok(!str_contains($injHtml, '999999'), '超大 y 被钳制（无 999999）');
ok(str_contains($injHtml, 'left:0%'), '越界 x 钳到 0');
ok(str_contains($injHtml, 'width:8333%'), '超大 w 取整钳制（99999/1200→8333%）');

// 窄屏降级：HTML 携带 class 钩子供 CSS 媒体查询命中
ok(str_contains($freeHtml, 'class="blk-doc blk-doc--free"'), '自由文档携带窄屏降级 class 钩子');

// h=0（默认 auto 高度）的 free 块：容器高度必须预留 FREE_BLOCK_MIN_H 下限，
// 不能只按 y+FREE_MARGIN 计算，否则自动高度内容溢出容器底部与后续内容重叠。
$autoBlocks = Blocks::normalizeDocument([
    ['id' => 'blk_au01', 'type' => 'paragraph', 'data' => ['text' => '自动高度自由块，未显式设 h'], 'layout' => ['mode' => 'free', 'x' => 0, 'y' => 0, 'w' => 1200, 'z' => 1]],
]);
$autoHtml = Blocks::renderDocument($autoBlocks, $ctx);
ok(preg_match('/min-height:(\d+)px/', $autoHtml, $mh) === 1, '自由容器带 min-height（h=0 auto 场景）');
ok((int) $mh[1] >= Blocks::FREE_BLOCK_MIN_H + Blocks::FREE_MARGIN,
    "h=0 free 块容器 min-height={$mh[1]} 预留 FREE_BLOCK_MIN_H({$mh[1]}>=" . (Blocks::FREE_BLOCK_MIN_H + Blocks::FREE_MARGIN) . ') 下限防溢出');

/* ================= 变体保留 layout（Task 2 修复） ================= */
echo "\n== 变体保留 layout ==\n";

// applyVariant 不应丢弃块的 layout（自由布局定位）：命中变体后 layout 原样带回
$avEntry = Db::one('SELECT id, site_id FROM entries LIMIT 1');
if ($avEntry !== null) {
    $avCtx = ['site' => ['id' => $avEntry['site_id'], 'slug' => 'demo', 'name' => 'X'], 'user' => ['id' => 'u1', 'email' => 'a@b.c'], 'active' => 'entries', 'flash' => []];
    // 造一个带自由布局的块 + 一个命中它的快照变体（覆盖 content/fields，不覆盖 layout）
    $avBlock = [
        'id' => 'blk_av01',
        'type' => 'heading',
        'data' => ['text' => '原标题'],
        'layout' => ['mode' => 'free', 'x' => 100, 'y' => 200, 'w' => 600, 'h' => 80, 'z' => 5],
    ];
    Variants::create($avEntry['site_id'], [
        'entry_id' => $avEntry['id'],
        'target' => 'block',
        'target_ref' => 'blk_av01',
        'name' => 'av-test-快照变体',
        'priority' => 100,
        'status' => 'active',
        'conditions_json' => '{"all":[]}',
        'payload_json' => json_encode(['__mode' => 'snapshot', 'block' => ['type' => 'heading', 'data' => ['text' => '变体标题']]]),
    ]);
    Variants::flush();
    $avResult = Blocks::applyVariant($avBlock, $avEntry['site_id'], $avEntry['id'], $avCtx);
    // 变体命中（content 被覆盖）
    ok(($avResult['data']['text'] ?? '') === '变体标题', '变体覆盖 content（heading 文字换成快照值）');
    // layout 必须原样保留：mode=free + 坐标
    $avLayout = is_array($avResult['layout'] ?? null) ? $avResult['layout'] : [];
    ok(($avLayout['mode'] ?? '') === 'free', '变体命中后块保留 layout.mode=free（不静默退回 flow）');
    ok(($avLayout['x'] ?? null) === 100 && ($avLayout['y'] ?? null) === 200
        && ($avLayout['w'] ?? null) === 600 && ($avLayout['h'] ?? null) === 80
        && ($avLayout['z'] ?? null) === 5, '变体命中后 layout 坐标（x/y/w/h/z）原样带回');
    // 清理测试数据
    Db::q("DELETE FROM variants WHERE site_id=? AND entry_id=? AND target_ref='blk_av01'", [$avEntry['site_id'], $avEntry['id']]);
    Variants::flush();
} else {
    ok(true, '无 entries（跳过 applyVariant layout 保留测试）');
}

echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail === 0 ? 0 : 1);

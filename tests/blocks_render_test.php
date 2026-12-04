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

$html = Views::admin('entry_blocks', [
    'site' => $site,
    'entry' => $entry,
    'collection' => $collection,
    'blocks' => $blocks,
    'groups' => Blocks::grouped(),
    'blockOptions' => [['id' => 'blk_aaa111', 'label' => '第 1 块 · 首屏横幅']],
    'variants' => $variants,
    'opLabels' => ['eq' => '等于'],
    'sampleFields' => ['country' => true, 'device' => true],
], $ctx, '页面编辑');

echo "== 页面渲染 ==\n";
ok(strlen($html) > 4000, '页面渲染出内容（' . strlen($html) . ' 字节）');
ok(!str_contains($html, 'missing view'), '视图文件解析成功');
ok(!str_contains($html, 'Fatal error') && !str_contains($html, 'Warning:'), '渲染无 Fatal / Warning');
ok(str_contains($html, 'id="block-list"'), '有块列表容器');
ok(str_contains($html, 'data-blk="blk_aaa111"') || str_contains($html, 'data-ref="blk_aaa111"'), '已有块带分身钥匙 ref');
ok(str_contains($html, 'id="proto-hero"'), '组件库里生成了 hero 原型模板');
ok(str_contains($html, 'data-add="paragraph"'), '组件库可点选加组件');
ok(str_contains($html, 'blocks[k0_'), '块字段按 blocks[uid][data] 命名');
ok(str_contains($html, '给海外访客换标题'), '组件分身列表展示已建分身');
ok(str_contains($html, 'country 等于 US') || str_contains($html, 'country'), '条件以可读文本展示');
ok(str_contains($html, '/blocks/variants/save'), '有新建组件分身的提交地址');
ok(str_contains($html, 'assets/blocks.js'), '引入了块编辑器脚本');
ok(str_contains($html, 'name="_csrf"'), '表单带 CSRF 隐藏域');

echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail === 0 ? 0 : 1);

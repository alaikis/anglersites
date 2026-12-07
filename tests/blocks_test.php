<?php
/**
 * 块编辑器（blocks）单元自检：不连库、不起服务，只测纯逻辑。
 * 跑法：php tests/blocks_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
require $root . '/app/Render.php';
require $root . '/app/Blocks.php';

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

echo "== 组件库 ==\n";
$defs = Blocks::defs();
ok(count($defs) >= 12, '组件数量 >= 12（当前 ' . count($defs) . '）');
ok(Blocks::def('hero') !== null, 'hero 组件存在');
ok(Blocks::def('nope_not_exist') === null, '未知组件返回 null');
$groups = Blocks::grouped();
ok(count($groups) >= 3, '组件分组 >= 3（当前 ' . count($groups) . '）');
$allHaveFields = true;
foreach ($defs as $t => $d) {
    if (!isset($d['fields']) || !is_array($d['fields']) || $d['fields'] === []) {
        $allHaveFields = false;
    }
    foreach ($d['fields'] as $f) {
        if (!isset($f['key'], $f['label'], $f['type'])) {
            $allHaveFields = false;
        }
    }
}
ok($allHaveFields, '每个组件都有字段定义且字段含 key/label/type');

echo "== 规范化 ==\n";
ok(Blocks::normalize('not-an-array') === null, '非数组块被丢弃');
ok(Blocks::normalize(['type' => 'evil']) === null, '白名单外类型被丢弃');
$b = Blocks::normalize([
    'id' => 'blk_keep01',
    'type' => 'hero',
    'data' => ['title' => '<script>alert(1)</script>限时五折', 'align' => 'center', 'hack_key' => 'x'],
]);
ok(is_array($b) && $b['id'] === 'blk_keep01', '合法块保留原 id（分身钥匙稳定不变）');
ok(is_array($b) && !str_contains((string) $b['data']['title'], '<script'), '标题里的 script 被清掉');
ok(is_array($b) && !isset($b['data']['hack_key']), '组件不认识的字段被丢弃');
$b2 = Blocks::normalize(['type' => 'paragraph', 'data' => ['text' => 'hi']]);
ok(is_array($b2) && str_starts_with((string) $b2['id'], 'blk_'), '缺 id 时自动生成 blk_ 前缀 id');

$doc = Blocks::normalizeDocument([
    ['type' => 'heading', 'data' => ['text' => 'A']],
    ['type' => 'bad', 'data' => []],
    ['type' => 'paragraph', 'data' => ['text' => 'B']],
]);
ok(count($doc) === 2, '整份文档里非法块被跳过');

echo "== layout 清洗 ==\n";
$l1 = Blocks::cleanLayout(['mode' => 'free', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 40, 'z' => 5, 'unknown_key' => 'drop']);
ok($l1 === ['mode' => 'free', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 40, 'z' => 5], 'cleanLayout 合法值全保留且丢弃未知键');
$l2 = Blocks::cleanLayout(['mode' => 'free', 'x' => 99999, 'y' => -5, 'w' => 0, 'h' => 100000, 'z' => 999]);
ok($l2['x'] === 99999 && $l2['y'] === 0 && $l2['w'] === 0 && $l2['h'] === 99999 && $l2['z'] === 999, 'cleanLayout 越界值被裁剪到 [0,99999]（z 上限 999）');
$l3 = Blocks::cleanLayout(['mode' => 'weird', 'x' => 3]);
ok($l3['mode'] === 'flow', 'cleanLayout 非法 mode 归 flow');
$l4 = Blocks::cleanLayout([]);
ok($l4 === [], 'cleanLayout 空输入返回空数组');
// 全默认/空输入（编辑器无条件提交的空字符串 → 归零 + flow）视为无布局，必须返回空数组，
// 保证 legacy 块保存后 normalize 不写 layout 键（无 layout 不写 / 旧数据字节级不变）
$l5a = Blocks::cleanLayout(['mode' => '', 'x' => '', 'y' => '', 'w' => '', 'h' => '', 'z' => '']);
ok($l5a === [], 'cleanLayout 全默认/空输入返回空数组（无布局，legacy 块保持无该键）');
// 缺键的零值 flow 输入（等价于编辑器未填写任何坐标）同样视为无布局
$l5b = Blocks::cleanLayout(['x' => 0, 'y' => 0, 'w' => 0, 'h' => 0, 'z' => 0]);
ok($l5b === [], 'cleanLayout flow + 全零坐标视为无布局');
// free 模式（即使坐标全零）是真实布局意图，必须保留 layout（非空）
$l5c = Blocks::cleanLayout(['mode' => 'free']);
ok($l5c === ['mode' => 'free', 'x' => 0, 'y' => 0, 'w' => 0, 'h' => 0, 'z' => 0], 'cleanLayout free 模式（含全零坐标）保留为真实布局');
// 任一非零坐标（即便 mode=flow）携带定位信息 → 保留 layout
$l5d = Blocks::cleanLayout(['mode' => 'flow', 'x' => 100]);
ok(is_array($l5d) && $l5d !== [], 'cleanLayout 非零坐标（flow 亦）保留 layout');
// 真实 free 块（合法值全保留）：与 l1 同一断言，确认「合法保留」基线不回归
ok(Blocks::cleanLayout(['mode' => 'free', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 40, 'z' => 5, 'unknown_key' => 'drop'])
    === ['mode' => 'free', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 40, 'z' => 5], 'cleanLayout 真实 free 块坐标全保留且丢弃未知键');
$bl = Blocks::normalize(['id' => 'blk_lay01', 'type' => 'heading', 'data' => ['text' => 'A'], 'layout' => ['mode' => 'free', 'x' => 1, 'y' => 2]]);
ok(is_array($bl) && $bl['layout'] === ['mode' => 'free', 'x' => 1, 'y' => 2, 'w' => 0, 'h' => 0, 'z' => 0], 'normalize 带 layout 时写入清洗后的坐标');
$bl2 = Blocks::normalize(['id' => 'blk_lay02', 'type' => 'heading', 'data' => ['text' => 'A']]);
ok(is_array($bl2) && !isset($bl2['layout']), 'normalize 无 layout 时不写该键（legacy 数据字节不变）');

echo "== 渲染 ==\n";
$entry = ['id' => 'e1', 'site_id' => 's1', 'data' => ['_blocks' => $doc]];
ok(count(Blocks::documentOf($entry)) === 2, 'documentOf 从 data._blocks 读出块');
ok(Blocks::documentOf(['data' => []]) === [], '没有块时返回空数组');

$html = Blocks::renderDocument($doc, [], null, null);
ok(str_contains($html, 'data-blk="' . (string) $doc[0]['id'] . '"'), '渲染结果带 data-blk 钥匙');
ok(str_contains($html, 'blk-doc'), '渲染结果带 blk-doc 容器');

$danger = Blocks::normalizeDocument([
    ['type' => 'html', 'data' => ['html' => '<img src=x onerror=alert(1)>']],
]);
$dangerHtml = Blocks::renderDocument($danger, [], null, null);
ok(!str_contains($dangerHtml, 'onerror'), '自定义 HTML 组件里的 onerror 被清');

$listBlock = Blocks::normalizeDocument([
    ['type' => 'list', 'data' => ['items' => "第一项\n第二项"]],
]);
$listHtml = Blocks::renderDocument($listBlock, [], null, null);
ok(substr_count($listHtml, '<li') === 2, '列表支持「一行一条」文本输入');

echo "== 分身 payload ==\n";
$p = Blocks::cleanPayload(['title' => '换个标题', 'type' => 'hero', 'bogus' => 'x'], 'heading');
ok(isset($p['title']) && $p['title'] === '换个标题', 'payload 中组件认识的字段保留');
ok(!isset($p['bogus']), 'payload 中越界字段被丢弃');
ok(($p['type'] ?? '') === 'hero', 'payload 可用 type 换组件');
$p2 = Blocks::cleanPayload(['title' => 'x'], 'heading');
ok(!isset($p2['type']), '不指定 type 时不写入 type');

echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail === 0 ? 0 : 1);

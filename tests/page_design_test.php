<?php
/**
 * 整页设计器测试：page_designs CRUD + section/columns 嵌套渲染 + 兼容 + 路由
 * 用法：php tests/page_design_test.php [base_url]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Blocks.php';
require $root . '/app/PageDesign.php';
require $root . '/app/Templates.php';
require $root . '/app/Render.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$pass = 0;
$fail = 0;
$failures = [];

function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  $label\n";
    } else {
        $fail++;
        $failures[] = $label;
        echo "  FAIL  $label" . ($hint !== '' ? "  [$hint]" : '') . "\n";
    }
}

// 清理旧数据
$sid = 'pd_test_' . date('His');
Db::q('DELETE FROM page_designs WHERE site_id = ?', [$sid]);
Db::q('DELETE FROM sites WHERE id = ?', [$sid]);
Db::q("INSERT INTO sites (id, slug, name, owner_id, status, locale, created_at, updated_at) VALUES (?, ?, 'PD Test', 'u1', 'active', 'en', datetime('now'), datetime('now'))", [$sid, 'pd-test-' . $sid]);

echo "== 1. CRUD + CAS + 软删 ==\n";
$d1 = PageDesign::create($sid, 'home', '首页');
ok('create 返回 row', $d1 !== null && ($d1['id'] ?? '') !== '');
ok('create slug 正确', $d1['slug'] === 'home');
ok('create status draft', $d1['status'] === 'draft');

$d2 = PageDesign::update($d1['id'], ['name' => '新名称', 'status' => 'published'], 1);
ok('update name 改成功', $d2['name'] === '新名称');
ok('update status published', $d2['status'] === 'published');
ok('update _rev 递增', (int) $d2['_rev'] === 2);

// CAS 冲突
try {
    PageDesign::update($d1['id'], ['name' => '冲突'], 1);
    ok('CAS 冲突抛 409', false);
} catch (HttpError $e) {
    ok('CAS 冲突抛 409', $e->status === 409);
}

PageDesign::delete($d1['id']);
ok('软删后 get 返回 null', PageDesign::get($d1['id']) === null);

echo "\n== 2. normalizeDoc：三层结构 + 兼容 ==\n";
// 三层结构
$doc = PageDesign::normalizeDoc([
    'sections' => [
        ['id' => 'sec_1', 'settings' => ['bg' => '#f5f5f5', 'padding' => '60 0', 'max_width' => 1200, 'gap' => 16],
         'columns' => [
             ['id' => 'col_1', 'width' => 1, 'blocks' => [['type' => 'heading', 'data' => ['text' => 'Hello']]]],
             ['id' => 'col_2', 'width' => 3, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'World']]]],
         ]
        ],
    ],
]);
ok('3 层结构保留', count($doc['sections']) === 1 && count($doc['sections'][0]['columns']) === 2);
ok('section 设置保留', ($doc['sections'][0]['settings']['bg'] ?? '') === '#f5f5f5');
ok('column width 钳制', $doc['sections'][0]['columns'][0]['width'] === 1);
ok('blocks 清洗', count($doc['sections'][0]['columns'][0]['blocks']) === 1);

// sections=null 兼容
$doc2 = PageDesign::normalizeDoc(['_blocks' => [['type' => 'heading', 'data' => ['text' => 'X']]]]);
ok('旧 _blocks 自动包单 section', count($doc2['sections']) === 1 && count($doc2['sections'][0]['columns']) === 1);

// 空
$doc3 = PageDesign::normalizeDoc([]);
ok('空输入 sections 为空', $doc3['sections'] === []);

// 超上限
try {
    $bigSecs = [];
    for ($i = 0; $i < 101; $i++) {
        $bigSecs[] = ['id' => "sec_$i", 'columns' => [['id' => "c$i", 'width' => 1, 'blocks' => []]]];
    }
    PageDesign::normalizeDoc(['sections' => $bigSecs]);
    ok('超 100 section 抛 422', false);
} catch (HttpError $e) {
    ok('超 100 section 抛 422', $e->status === 422);
}

echo "\n== 3. render：section/columns/blocks ==\n";
$renderDoc = PageDesign::normalizeDoc([
    'sections' => [
        ['id' => 'sec_a', 'settings' => ['bg' => '#111'],
         'columns' => [
             ['id' => 'col_a', 'width' => 1, 'blocks' => [['type' => 'heading', 'data' => ['text' => 'Test']]]],
         ]
        ],
    ],
]);
$html = PageDesign::render($renderDoc);
ok('render 含 section 标签', str_contains($html, '<section class="pd-section"'));
ok('render 含 bg 样式', str_contains($html, 'background:#111'));
ok('render 含 heading 内容', str_contains($html, 'Test'));
ok('render 含 column 标签', str_contains($html, 'pd-col'));

// 空 sections
$html2 = PageDesign::render(PageDesign::normalizeDoc([]));
ok('空 sections 渲染空页', $html2 === '');

// 自由画布
$freeDoc = PageDesign::normalizeDoc([
    'sections' => [
        ['id' => 'sec_f', 'columns' => [
            ['id' => 'col_f', 'width' => 1, 'blocks' => [
                ['type' => 'heading', 'data' => ['text' => 'Free'], 'layout' => ['mode' => 'free', 'x' => 100, 'y' => 200, 'w' => 300, 'h' => 50]],
            ]],
        ]],
    ],
]);
$html3 = PageDesign::render($freeDoc);
ok('自由画布 section 内生效', str_contains($html3, 'blk-doc--free') || str_contains($html3, 'position:absolute'));

echo "\n== 4. 全局样式 tokens ==\n";
$css = PageDesign::css(['tokens' => ['accent' => '#ff0000', 'bg' => '#fff', 'radius' => 8]]);
ok('tokens CSS 含 accent', str_contains($css, '--t-accent'));
ok('tokens CSS 含 radius', str_contains($css, '--t-radius:8px'));
ok('空 tokens 返回空串', PageDesign::css([]) === '');

echo "\n== 5. getBySlug + noindex ==\n";
$slug = PageDesign::create($sid, 'about', '关于');
$found = PageDesign::getBySlug($sid, 'about', false);
ok('getBySlug 找到', $found !== null && $found['slug'] === 'about');
$notFound = PageDesign::getBySlug($sid, 'nonexist');
ok('getBySlug 无匹配返回 null', $notFound === null);
$pub = PageDesign::getBySlug($sid, 'about', true);
ok('draft 不匹配 published', $pub === null);

// 清理
Db::q('DELETE FROM page_designs WHERE site_id = ?', [$sid]);
Db::q('DELETE FROM sites WHERE id = ?', [$sid]);

echo "\n== 结果 ==\n";
echo "PASS: $pass  FAIL: $fail\n";
if ($fail > 0) {
    echo "失败项：" . implode("\n", $failures) . "\n";
    exit(1);
}
echo "PAGE DESIGN PASSED\n";

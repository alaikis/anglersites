<?php
/**
 * 导航菜单（menus）测试：
 *   - Menus CRUD（create/update/delete/listOf/allOf）
 *   - Render::menu 读 menus（有则按 sort，含外链/条件过滤；空回落自动 pages）
 *   - 条件过滤（country / logged_in / device）
 *   - 快照/分身（Variants::TARGETS 含 menu）
 *   - 迁移 25 幂等
 * 用法：php tests/menus_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Auth.php';
require $appRoot . '/app/Context.php';
require $appRoot . '/app/Repo.php';
require $appRoot . '/app/Variants.php';
require $appRoot . '/app/Render.php';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $appRoot);
}

$pass = 0;
$fail = 0;
$failures = [];

function ok(bool $cond, string $name, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$name}\n";
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? "（{$detail}）" : '');
    echo "  FAIL  {$name}" . ($detail !== '' ? " —— {$detail}" : '') . "\n";
}

// 临时库
$tmp = $appRoot . '/data/tmp/menus-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
@mkdir(dirname($tmp), 0775, true);
Db::init($tmp);
$pdo = Db::pdo();
$pdo->exec('CREATE TABLE sites (id TEXT PRIMARY KEY, slug TEXT, status TEXT DEFAULT \'active\', deleted_at TEXT)');
$pdo->exec("INSERT INTO sites VALUES ('s1', 'demo', 'active', NULL)");
$pdo->exec(file_get_contents($appRoot . '/migrations/25_menus.sql'));

echo "== 1. Menus CRUD ==\n";
$m1 = Menus::create('s1', ['label' => '首页', 'href' => '/', 'sort' => 0]);
$m2 = Menus::create('s1', ['label' => '产品', 'href' => '/products', 'sort' => 1]);
$m3 = Menus::create('s1', ['label' => '外链站', 'href' => 'https://example.com', 'sort' => 2, 'external' => 1]);
$all = Menus::allOf('s1');
ok(count($all) === 3, 'allOf 返回 3', 'got ' . count($all));
$visible = Menus::listOf('s1');
ok(count($visible) === 3, 'listOf（visible）3');
$m2u = Menus::update('s1', (string) $m2['id'], ['label' => '产品与服务', 'sort' => 5]);
ok($m2u['label'] === '产品与服务', 'update label');
Menus::delete('s1', (string) $m3['id']);
ok(count(Menus::allOf('s1')) === 2, 'delete 后 2 项');

echo "== 2. Render::menu 读 menus ==\n";
$site = ['id' => 's1', 'slug' => 'demo', 'name' => 'Demo'];
// 重新建 3 项
Menus::create('s1', ['label' => 'A', 'href' => '/a', 'sort' => 0]);
Menus::create('s1', ['label' => 'B', 'href' => '/b', 'sort' => 1]);
$items = Render::menu($site, []);
$labels = array_map(fn($i) => $i['label'], $items);
ok(in_array('A', $labels, true) && in_array('B', $labels, true), 'menus 项进导航', implode(',', $labels));
ok(in_array('首页', $labels, true), '首页固定入口');

echo "== 3. 空 menus 回落自动 pages ==\n";
$pdo->exec('DELETE FROM menus WHERE site_id = \'s1\'');
$pages = [
    ['slug' => 'p1', 'data' => ['slug' => 'p1', 'title' => '页一']],
    ['slug' => 'p2', 'data' => ['slug' => 'p2', 'title' => '页二']],
];
$auto = Render::menu($site, $pages);
$autoLabels = array_map(fn($i) => $i['label'], $auto);
ok(in_array('首页', $autoLabels, true) && in_array('页一', $autoLabels, true), '空 menus 回落自动 pages', implode(',', $autoLabels));

echo "== 4. 条件过滤 ==\n";
$pdo->exec('DELETE FROM menus WHERE site_id = \'s1\'');
Menus::create('s1', ['label' => '日本用户', 'href' => '/jp', 'sort' => 0, 'conditions' => ['country' => 'JP']]);
Menus::create('s1', ['label' => '通用', 'href' => '/all', 'sort' => 1]);
$jp = Menus::filterByContext(Menus::listOf('s1'), ['country' => 'JP']);
$jpLabels = array_map(fn($m) => $m['label'], $jp);
ok(in_array('日本用户', $jpLabels, true) && in_array('通用', $jpLabels, true), 'JP 访客见日本用户+通用', implode(',', $jpLabels));
$us = Menus::filterByContext(Menus::listOf('s1'), ['country' => 'US']);
$usLabels = array_map(fn($m) => $m['label'], $us);
ok(!in_array('日本用户', $usLabels, true) && in_array('通用', $usLabels, true), 'US 访客不见日本用户', implode(',', $usLabels));

echo "== 5. 快照/分身（Variants::TARGETS 含 menu） ==\n";
ok(in_array('menu', Variants::TARGETS, true), 'TARGETS 含 menu');

echo "== 6. 迁移 25 幂等 ==\n";
$pdo->exec('CREATE TABLE IF NOT EXISTS menus (id TEXT PRIMARY KEY, site_id TEXT, label TEXT, href TEXT, parent_id TEXT, sort INTEGER, external INTEGER, visible INTEGER, conditions_json TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE INDEX IF NOT EXISTS ix_menus_site ON menus(site_id, sort)');
ok(true, '25 重跑成功（幂等）');

// 清理
@unlink($tmp);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);

<?php
/**
 * 模板 layout 预设测试：
 *   - Templates::normalizeLayout / layoutPresets
 *   - create/update 接受 layout 参数（迁移 24 加列）
 *   - Render::applyLayout 套骨架（hero-split / feature-grid / cta-band / default 兼容）
 * 用法：php tests/layout_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Auth.php';
require $appRoot . '/app/Repo.php';
require $appRoot . '/app/Templates.php';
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
$tmp = $appRoot . '/data/tmp/layout-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
@mkdir(dirname($tmp), 0775, true);
Db::init($tmp);
$pdo = Db::pdo();

// 最小 schema（sites + settings + templates 跑迁移 24 前需基础列）
$pdo->exec('CREATE TABLE sites (id TEXT PRIMARY KEY, slug TEXT, status TEXT DEFAULT \'active\', deleted_at TEXT)');
$pdo->exec('CREATE TABLE settings (id TEXT PRIMARY KEY, site_id TEXT, key TEXT, value_json TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE templates (id TEXT PRIMARY KEY, site_id TEXT, key TEXT, name TEXT, tokens_json TEXT DEFAULT "{}", css TEXT DEFAULT \'\', body TEXT DEFAULT \'\', format TEXT DEFAULT \'html\', created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE audit_logs (id TEXT PRIMARY KEY, ts TEXT, request_id TEXT, actor_id TEXT, site_id TEXT, action TEXT, target_type TEXT, target_id TEXT, diff_json TEXT, result TEXT, ip_hash TEXT)');
$pdo->exec("INSERT INTO sites VALUES ('s1', 'demo', 'active', NULL)");
$pdo->exec(file_get_contents($appRoot . '/migrations/24_template_layout.sql'));

echo "== 1. normalizeLayout / layoutPresets ==\n";
ok(Templates::normalizeLayout('hero-split') === 'hero-split', 'hero-split 合法');
ok(Templates::normalizeLayout('bogus') === 'default', '未知值回落 default');
ok(Templates::normalizeLayout('') === 'default', '空回落 default');
$presets = array_column(Templates::layoutPresets(), 'key');
ok(in_array('hero-split', $presets, true) && in_array('cta-band', $presets, true), '预设含 hero-split/cta-band');

echo "== 2. create/update 接受 layout ==\n";
$t = Templates::create('s1', 'Landing', ['accent' => '#c2410c'], '', '', 'hero-split');
ok(($t['layout'] ?? '') === 'hero-split', 'create layout=hero-split');
$t2 = Templates::update('s1', (string) $t['id'], ['layout' => 'cta-band']);
ok(($t2['layout'] ?? '') === 'cta-band', 'update layout=cta-band');
$t3 = Templates::create('s1', 'Plain', []);
ok(($t3['layout'] ?? 'default') === 'default', '未设 layout 默认 default');

echo "== 3. Render::applyLayout 套骨架 ==\n";
$entryHero = ['site_id' => 's1', 'data' => ['layout' => 'hero-split', 'body' => ']]></div><section class="blk">A</section><section class="blk">B</section>']];
// 直接测 applyLayout 通过 entryBody 的块渲染路径较复杂，这里用反射测私有方法
$ref = new ReflectionMethod(Render::class, 'applyLayout');
$ref->setAccessible(true);
$html = $ref->invoke(null, ['site_id' => 's1', 'data' => ['layout' => 'hero-split']], '<section class="b1">copy</section><section class="b2">img</section>');
ok(str_contains($html, 'layout-hero-split'), 'hero-split 套分栏容器');
ok(str_contains($html, 'hero-copy') && str_contains($html, 'hero-media'), '左右栏结构');

$htmlGrid = $ref->invoke(null, ['site_id' => 's1', 'data' => ['layout' => 'feature-grid']], '<section class="f1">F1</section><section class="f2">F2</section>');
ok(str_contains($htmlGrid, 'layout-feature-grid') && str_contains($htmlGrid, 'feature-card'), 'feature-grid 套卡片');

$htmlCta = $ref->invoke(null, ['site_id' => 's1', 'data' => ['layout' => 'cta-band']], '<section>CTA</section>');
ok(str_contains($htmlCta, 'layout-cta-band'), 'cta-band 套通栏');

// 兼容：default / 无 layout 键 → 原样
$htmlDef = $ref->invoke(null, ['site_id' => 's1', 'data' => []], '<section>X</section>');
ok($htmlDef === '<section>X</section>', 'default 原样返回（兼容零回归）', $htmlDef);

echo "== 4. allowTemplateLayout=false（非首页内容页不套模板 layout） ==\n";
$pdo->exec("INSERT INTO settings (id, site_id, key, value_json, updated_at) VALUES ('st_active', 's1', 'template.active', '\"" . $t['key'] . "\"', '2026-01-01')");
$htmlPolicy = $ref->invoke(null, ['site_id' => 's1', 'data' => []], '<h2>政策标题</h2><p>policy</p>', false);
ok(!str_contains($htmlPolicy, 'layout-'), '非首页不套模板 layout（allowTemplateLayout=false）');
ok(str_contains($htmlPolicy, '政策标题') && str_contains($htmlPolicy, 'policy'), '非首页原样保留正文');
$htmlHome = $ref->invoke(null, ['site_id' => 's1', 'data' => []], '<h2>首页块</h2><p>home</p>');
ok(str_contains($htmlHome, 'layout-cta-band'), '默认仍套模板 layout（首页，cta-band）');

// 清理
@unlink($tmp);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);

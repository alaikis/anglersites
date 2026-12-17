<?php
/**
 * 全局样式令牌测试（DesignTokens）
 * 用法：php tests/elementor_tokens_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Templates.php';
if (!is_file($root . '/app/DesignTokens.php')) {
    fwrite(STDERR, "缺少 app/DesignTokens.php（尚未实现）\n");
    exit(1);
}
require $root . '/app/DesignTokens.php';

Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/elementor_tokens_test.sqlite';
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

echo "== 1. 令牌注册表 ==\n";
$slots = DesignTokens::slots();
foreach (array_keys(Templates::SLOTS) as $k) {
    ok("保留原令牌 {$k}", isset($slots[$k]) && $slots[$k] == Templates::SLOTS[$k]);
}
foreach (['space', 'heading_font_size', 'small_font_size', 'shadow'] as $k) {
    ok("新增令牌 {$k}", isset($slots[$k]) && isset($slots[$k]['type'], $slots[$k]['default']));
}
$defaults = DesignTokens::defaults();
ok('defaults 键完整', count($defaults) === count($slots) && $defaults['accent'] === '#4f46e5' && $defaults['space'] === 16 && $defaults['heading_font_size'] === 36 && $defaults['small_font_size'] === 13 && $defaults['shadow'] === 'soft');
ok('新令牌类型正确', $slots['space']['type'] === 'range' && $slots['heading_font_size']['type'] === 'range' && $slots['small_font_size']['type'] === 'range' && $slots['shadow']['type'] === 'choice');

echo "\n== 2. sanitize 清洗 ==\n";
$clean = DesignTokens::sanitize([
    'accent' => 'not-color',
    'bg' => '#ABCDEF',
    'space' => 999,
    'heading_font_size' => -5,
    'shadow' => 'evil',
    'font_family' => 'mono',
    'unknown' => 'x',
]);
ok('非法颜色回落默认', $clean['accent'] === '#4f46e5', (string) $clean['accent']);
ok('合法颜色小写保留', $clean['bg'] === '#abcdef');
ok('越界数值裁剪', $clean['space'] === 64 && $clean['heading_font_size'] === 20);
ok('未知枚举回落默认', $clean['shadow'] === 'soft');
ok('未知键丢弃且合法 choice 保留', $clean['font_family'] === 'mono' && !isset($clean['unknown']));
$based = DesignTokens::sanitize(['space' => 30], ['space' => 10, 'accent' => '#112233']);
ok('base 合并与覆盖', $based['space'] === 30 && $based['accent'] === '#112233');

echo "\n== 3. resolve 优先级 ==\n";
$sid = 'tok_test_' . bin2hex(random_bytes(4));
$theme = Templates::defaults();
$theme['accent'] = '#111111';
$theme['space'] = 20;
Settings::set($sid, 'design.tokens', ['accent' => '#222222', 'heading_font_size' => 40]);

$doc = ['tokens' => ['accent' => '#333333']];
$r = DesignTokens::resolve($sid, $doc, $theme);
ok('文档覆盖最高', $r['accent'] === '#333333');
ok('站点全局覆盖主题', $r['heading_font_size'] === 40);
ok('主题值在未全局覆盖时保留', $r['space'] === 20);
ok('默认值兜底其余键', $r['bg'] === '#ffffff' && $r['shadow'] === 'soft');

$r2 = DesignTokens::resolve($sid, [], $theme);
ok('无文档覆盖时取站点全局', $r2['accent'] === '#222222');

$sid2 = 'tok_default_' . bin2hex(random_bytes(4));
$r3 = DesignTokens::resolve($sid2, [], null);
$active = Templates::active($sid2);
$activeTokens = Templates::sanitize(is_array($active['tokens'] ?? null) ? $active['tokens'] : []);
$sameOld = true;
foreach (array_keys(Templates::SLOTS) as $k) {
    if (($r3[$k] ?? null) !== ($activeTokens[$k] ?? null)) {
        $sameOld = false;
        break;
    }
}
ok('未配置 design.tokens 时原令牌与当前主题一致', $sameOld);
ok('未配置时新令牌取默认', $r3['space'] === 16 && $r3['heading_font_size'] === 36 && $r3['shadow'] === 'soft');

echo "\n== 4. css 输出与安全 ==\n";
$css = DesignTokens::css(['accent' => '#123456', 'space' => 24, 'heading_font_size' => 44, 'small_font_size' => 14, 'shadow' => 'strong']);
ok('输出 :root', str_starts_with($css, ':root{') && str_ends_with($css, '}'));
ok('输出既有与新变量', str_contains($css, '--t-accent:#123456') && str_contains($css, '--t-space:24px') && str_contains($css, '--t-heading-size:44px') && str_contains($css, '--t-small-size:14px') && str_contains($css, '--t-shadow:strong') && str_contains($css, '--t-wrap:1040px') && str_contains($css, '--t-radius:14px'));
$badCss = DesignTokens::css(['accent' => 'javascript:alert(1)', 'heading_font_size' => '9999', 'shadow' => '</style><script>alert(1)</script>']);
ok('非法令牌被清洗不输出注入', !str_contains($badCss, 'javascript') && !str_contains($badCss, 'script') && !str_contains($badCss, 'alert'));
ok('非法值回落默认/裁剪后输出', str_contains($badCss, '--t-accent:#4f46e5') && str_contains($badCss, '--t-heading-size:72px') && str_contains($badCss, '--t-shadow:soft'));

$legacyCss = Templates::css(Templates::defaults());
ok('Templates::css 旧输出仍含原有变量', str_contains($legacyCss, '--t-accent:#4f46e5') && str_contains($legacyCss, '--t-bg:#ffffff') && str_contains($legacyCss, '--t-radius:14px') && str_contains($legacyCss, '--t-wrap:1040px'));

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
if ($fail > 0) {
    echo "失败项：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}

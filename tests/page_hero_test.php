<?php
/**
 * [[page:slug]] 标签 + when="soul:xxx" / ! 取反 + 发布快照 单元测试：php tests/page_hero_test.php
 * 覆盖：pages 条目 body 动态引用、soul 条件切换 Hero、默认 Hero 回落、常规 when/取反、
 *       当前条目上下文（[[field:title]]）展开、缺失页为空、草稿不影响发布快照。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Shortcodes', 'Render', 'Blocks', 'Templates', 'TemplateTags', 'Migrator', 'Auth', 'Access'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: 'data/tmp';
if (!str_starts_with($tmpDir, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $tmpDir)) {
    $tmpDir = $root . '/' . ltrim($tmpDir, './');
}
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/pagehero_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
(new Migrator($root, $tmp))->run();

$site = Sites::create('u_pagehero', 'pagehero-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
$siteRow = Db::one('SELECT * FROM sites WHERE id = ?', [$sid]);
$pages = null;
foreach (Collections::listOf($sid) as $c) {
    if ((string) $c['slug'] === 'pages') { $pages = $c; break; }
}
$home = Entries::create($sid, $pages, ['title' => 'Home Title Default', 'slug' => 'home', 'body' => '<p>home body</p>'], 'published');
$heroHome = Entries::create($sid, $pages, [
    'title' => 'Hero Home', 'slug' => 'hero-home',
    'body' => '<section class="h5l-hero"><h1>DEFAULT HERO</h1><span class="t">[[field:title]]</span></section>',
], 'published');
$heroFb = Entries::create($sid, $pages, [
    'title' => 'Hero FB', 'slug' => 'hero-fb',
    'body' => '<section class="h5l-hero"><h1>FB HERO</h1><span class="n">[[site:name]]</span></section>',
], 'published');
$soul = Souls::create($sid, [
    'name' => 'fb-ad-target',
    'conditions_json' => ['all' => [['field' => 'country', 'op' => 'eq', 'value' => 'GB']]],
    'status' => 'active',
]);

$body = '<div class="tpl">[[page:hero-fb when="soul:fb-ad-target"]][[page:hero-home when="!soul:fb-ad-target"]]</div>';
$tokens = Templates::defaults();

$render = static function (array $ctx) use ($body, $siteRow, $home, $tokens): string {
    return TemplateTags::renderBody($body, $siteRow, $ctx, $home, null, $tokens, 'en');
};

echo "== 1. 默认（非 fb-ad-target）显示默认 Hero ==\n";
$outFr = $render(['country' => 'FR', 'device' => 'desktop']);
ok('默认 Hero 输出', str_contains($outFr, 'DEFAULT HERO'));
ok('FB Hero 不输出', !str_contains($outFr, 'FB HERO'));
ok('body 内 [[field:title]] 按当前条目展开', str_contains($outFr, 'Home Title Default'));

echo "== 2. fb-ad-target 命中（GB）替换为 FB Hero ==\n";
$outGb = $render(['country' => 'GB', 'device' => 'mobile']);
ok('FB Hero 输出', str_contains($outGb, 'FB HERO'));
ok('默认 Hero 不输出', !str_contains($outGb, 'DEFAULT HERO'));
ok('body 内 [[site:name]] 展开', str_contains($outGb, (string) $siteRow['name']));

echo "== 3. 缺失页 / 常规 when / 取反 / 机器字段 ==\n";
ok('缺失页输出空', trim(TemplateTags::renderBody('[[page:no-such-page]]', $siteRow, [], $home, null, $tokens, 'en')) === '');
$w1 = TemplateTags::renderBody('[[page:hero-home when="device=mobile"]]', $siteRow, ['device' => 'mobile'], $home, null, $tokens, 'en');
ok('when device=mobile 命中', str_contains($w1, 'DEFAULT HERO'));
$w2 = TemplateTags::renderBody('[[page:hero-home when="device=mobile"]]', $siteRow, ['device' => 'desktop'], $home, null, $tokens, 'en');
ok('when device=mobile 不命中 → 空', trim($w2) === '');
$w3 = TemplateTags::renderBody('[[page:hero-home when="!device=mobile"]]', $siteRow, ['device' => 'desktop'], $home, null, $tokens, 'en');
ok('! 取反命中', str_contains($w3, 'DEFAULT HERO'));
$w4 = TemplateTags::renderBody('[[page:hero-home when="is_bot=human"]]', $siteRow, ['is_bot' => 'human'], $home, null, $tokens, 'en');
ok('机器字段 when 仍被拒（空）', trim($w4) === '');

echo "== 4. 动态快照：草稿改动不影响线上，publish 后生效 ==\n";
$curFb = Entries::get($sid, (string) $heroFb['id']);
Entries::update($sid, $pages, (string) $heroFb['id'], [
    'title' => 'Hero FB', 'slug' => 'hero-fb',
    'body' => '<section class="h5l-hero"><h1>FB HERO V2 DRAFT</h1></section>',
], (int) ($curFb['rev'] ?? 1));
$outDraft = $render(['country' => 'GB']);
ok('草稿未发布：仍输出旧快照 FB HERO', str_contains($outDraft, 'FB HERO') && !str_contains($outDraft, 'V2 DRAFT'));
Entries::publish($sid, (string) $heroFb['id']);
$outPub = $render(['country' => 'GB']);
ok('发布后：输出 FB HERO V2 DRAFT', str_contains($outPub, 'FB HERO V2 DRAFT'));

@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) { fwrite(STDOUT, "  x {$f}\n"); }
    exit(1);
}
exit(0);

<?php
/**
 * [[page:x]] 也要认条目级内容变体：php tests/page_tag_variant_test.php
 *
 * 场景：模板里只写 [[page:hero-home]]，hero-home 挂了 fb 受众条件组的内容变体；
 * 命中受众时输出变体 body，不命中输出本体 body。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/pagetag_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmp);
(new Migrator($root, $tmp))->run();

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' | ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

$siteId = 'sPageTag';
$site = ['id' => $siteId, 'slug' => 'pt', 'name' => 'PT'];
$pages = Collections::create($siteId, 'pages', '页面', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 0, 'indexed' => 0],
], '/{slug}');
Db::insert('entries', [
    'id' => 'p1', 'site_id' => $siteId, 'collection_id' => (string) $pages['id'], 'slug' => 'hero-home',
    'status' => 'published', 'data_json' => json_encode(['title' => 'Hero Home', 'body' => '<p>本体正文</p>'], JSON_UNESCAPED_UNICODE),
    'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
]);

$soul = Souls::create($siteId, ['name' => 'fb-ad-target', 'conditions_json' => ['all' => [['field' => 'language', 'op' => 'eq', 'value' => 'es']]]]);
Variants::create($siteId, [
    'entry_id' => 'p1', 'collection_id' => (string) $pages['id'], 'target' => 'entry',
    'name' => 'FB 版 Hero', 'soul_id' => (string) $soul['id'],
    'payload_json' => ['body' => '<p>变体正文</p>'], 'conditions_json' => ['all' => []],
    'priority' => 200, 'status' => 'active',
]);

$ctxEs = ['language' => 'es', 'device' => 'mobile', 'os' => 'android', 'country' => 'ES'];
$ctxEn = ['language' => 'en', 'device' => 'mobile', 'os' => 'android', 'country' => 'US'];

$es = TemplateTags::expand('[[page:hero-home]]', $site, $ctxEs);
$en = TemplateTags::expand('[[page:hero-home]]', $site, $ctxEn);

ok('命中受众输出变体正文', str_contains($es, '变体正文'), 'out=' . $es);
ok('命中受众不再输出本体正文', !str_contains($es, '本体正文'));
ok('未命中输出本体正文', str_contains($en, '本体正文'), 'out=' . $en);
ok('未命中不输出变体正文', !str_contains($en, '变体正文'));

$hit = (int) Db::val("SELECT hit_count FROM variants WHERE entry_id = 'p1' AND target = 'entry' LIMIT 1");
ok('变体命中计数会累加', $hit >= 1, 'hit=' . $hit);

/* 没有变体时原样输出本体 */
Variants::remove($siteId, (string) Db::val("SELECT id FROM variants WHERE entry_id = 'p1' LIMIT 1"));
$none = TemplateTags::expand('[[page:hero-home]]', $site, $ctxEs);
ok('变体删除后回落本体', str_contains($none, '本体正文'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);

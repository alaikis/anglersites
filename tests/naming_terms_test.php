<?php
/**
 * 术语统一回归：php tests/naming_terms_test.php
 *
 * 统一口径：投放位 slot → 响应组 group → 响应 response（本体 origin / 分身 derivative）
 *           受众条件组 audience group（原"灵魂" variant_souls）
 *           分身粘性绑定 response_sticky（原 doppel_sticky）
 *
 * 覆盖：
 *   1) 迁移 37：新表落地，旧表名保留为可读写视图（INSTEAD OF 触发器）
 *   2) 服务层走新表：Souls / Doppelganger 读写正常
 *   3) 报错文案用统一叫法（受众条件组），不再出现"灵魂"
 *   4) MCP skills 有术语表，工具入参接受英文别名（audience_group_id / origin_id / pool_key / role）
 *   5) 后台与视图文案统一：动态响应 / 响应组 / 受众条件组 / 本体 / 分身 / 内容变体
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Context', 'Conditions', 'Variants', 'Souls', 'Doppelganger'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/naming_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();

$pass = 0; $fail = 0; $fails = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $fails;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $fails[] = $n . ($d !== '' ? "  — {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}
function objType(string $name): string
{
    return (string) (Db::val("SELECT type FROM sqlite_master WHERE name = ?", [$name]) ?? '');
}

$site = 'sNaming';

/* ---------- 1. 迁移：新表 + 兼容视图 ---------- */
ok('新表 audience_groups 存在', objType('audience_groups') === 'table', 'type=' . objType('audience_groups'));
ok('新表 response_sticky 存在', objType('response_sticky') === 'table', 'type=' . objType('response_sticky'));
ok('旧名 variant_souls 保留为视图', objType('variant_souls') === 'view', 'type=' . objType('variant_souls'));
ok('旧名 doppel_sticky 保留为视图', objType('doppel_sticky') === 'view', 'type=' . objType('doppel_sticky'));

$now = Str::now();
Db::insert('variant_souls', [
    'id' => 'legacy-soul', 'site_id' => $site, 'name' => '旧名写入', 'conditions_json' => '{"all":[]}',
    'note' => '', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
]);
ok('旧视图可写：INSERT 落到 audience_groups', Db::val('SELECT name FROM audience_groups WHERE id = ?', ['legacy-soul']) === '旧名写入');
Db::q('UPDATE variant_souls SET name = ? WHERE id = ?', ['旧名更新', 'legacy-soul']);
ok('旧视图可写：UPDATE 落到 audience_groups', Db::val('SELECT name FROM audience_groups WHERE id = ?', ['legacy-soul']) === '旧名更新');
Db::q('DELETE FROM variant_souls WHERE id = ?', ['legacy-soul']);
ok('旧视图可写：DELETE 落到 audience_groups', Db::val('SELECT COUNT(*) FROM audience_groups WHERE id = ?', ['legacy-soul']) === 0);

Db::insert('doppel_sticky', [
    'id' => 'legacy-stick', 'site_id' => $site, 'slot_id' => 'slot-1', 'sticky_key' => 'k1',
    'response_id' => 'r1', 'created_at' => $now, 'updated_at' => $now,
]);
ok('旧视图可写：doppel_sticky → response_sticky', Db::val('SELECT response_id FROM response_sticky WHERE id = ?', ['legacy-stick']) === 'r1');

/* ---------- 2. 服务层 ---------- */
$soul = Souls::create($site, ['name' => '西语受众', 'conditions_json' => ['all' => [['field' => 'language', 'op' => 'starts_with', 'value' => 'es']]]]);
ok('Souls 创建落到 audience_groups', Db::val('SELECT name FROM audience_groups WHERE id = ?', [(string) $soul['id']]) === '西语受众');
ok('Souls::listOf 读新表', count(Souls::listOf($site)) === 1);

Doppelganger::bind($site, 'slot-2', 'dfid-1', 'resp-1');
ok('Doppelganger::bind 写 response_sticky', Doppelganger::recall('slot-2', 'dfid-1') === 'resp-1');

/* ---------- 3. 文案：统一叫法 ---------- */
$soulSrc = (string) file_get_contents($root . '/app/Souls.php');
ok('Souls 报错文案统一为受众条件组', str_contains($soulSrc, '受众条件组名称不能为空') && str_contains($soulSrc, '受众条件组不存在'));
ok('Souls 源码不再出现"灵魂"', !str_contains($soulSrc, '灵魂'));

try {
    Souls::create($site, ['name' => '']);
    ok('空名被拒', false);
} catch (HttpError $e) {
    ok('空名被拒且文案统一', str_contains($e->getMessage(), '受众条件组'));
}

/* ---------- 4. MCP：术语表 + 英文别名 ---------- */
$mcp = (string) file_get_contents($root . '/app/Controllers/Mcp.php');
ok('skills 有术语表章节', str_contains($mcp, '## 0.1 术语表'));
ok('术语表给出 audience group 标识', str_contains($mcp, 'audience group') && str_contains($mcp, 'audience_group_id'));
ok('术语表覆盖 slot/group/response/origin/derivative', str_contains($mcp, 'derivative') && str_contains($mcp, 'origin'));
ok('soul 工具接受 audience_group_id 别名', str_contains($mcp, "['audience_group_id', 'audience_id', 'soul_id']"));
ok('响应工具接受 origin_id / derivative_of 别名', str_contains($mcp, "['origin_id', 'derivative_of', 'parent']"));
ok('响应工具接受 group / pool_key 别名', str_contains($mcp, "['group', 'pool_key', 'pool']"));
ok('响应输出同时给 derivatives 与 doppelgangers', str_contains($mcp, "'derivatives' => \$dopps") && str_contains($mcp, "'doppelgangers' => \$dopps"));
ok('响应输出带 role（origin/derivative）', str_contains($mcp, "'role' => \$parentId === '' ? 'origin' : 'derivative'"));
ok('skills 5.14 用本体/分身口径', str_contains($mcp, '编辑本体还是哪个分身') && !str_contains($mcp, '编辑原体'));

/* ---------- 5. 后台与视图文案 ---------- */
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
ok('后台接受 origin_id 别名', str_contains($admin, "\$in['origin_id']"));
ok('后台接受 audience_group_id 别名', str_contains($admin, "\$in['audience_group_id']"));
ok('后台提示用内容变体', str_contains($admin, '内容变体已创建'));

$checks = [
    'views/_nav.php' => ['动态响应', '受众条件组'],
    'views/pages/responses.php' => ['动态响应', '响应组'],
    'views/pages/souls.php' => ['受众条件组'],
    'views/pages/entry_variants.php' => ['内容变体'],
    'views/pages/response_docs.php' => ['响应组怎么用'],
    'bin/response.php' => ['响应组'],
];
foreach ($checks as $file => $words) {
    $src = (string) file_get_contents($root . '/' . $file);
    foreach ($words as $w) {
        ok($file . ' 含「' . $w . '」', str_contains($src, $w));
    }
}
$legacyViews = ['views/pages/responses.php', 'views/pages/souls.php', 'views/pages/entry_variants.php', 'views/pages/response_docs.php', 'views/_nav.php'];
foreach ($legacyViews as $file) {
    $src = (string) file_get_contents($root . '/' . $file);
    ok($file . ' 不再出现旧称', !preg_match('/灵魂|替身|影分身|分身池|原体/u', $src));
}

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);

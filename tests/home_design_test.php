<?php
/**
 * 首页重构（首页独立设计文档）测试：
 *   PageDesign::home / getOrCreateHome / setStatus
 *   首页 `/` 渲染：首页设计优先 → 全出血 + 设计 token + 条件区块（soul:fb-ad-target）
 *   /design/home 保留 → 404
 *   未配置首页设计时回退旧逻辑（模板 body）零回归
 * 用法：php tests/home_design_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $f) {
    require_once $f;
}
require_once $root . '/app/Controllers/PublicSite.php';

Env::load($root . '/.env');

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$tmp = $tmpDir . '/home_design_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
(new Migrator($root, $tmp))->run();

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$label}\n");
        return;
    }
    $fail++;
    $failures[] = $label . ($hint !== '' ? ' — ' . $hint : '');
    fwrite(STDOUT, "FAIL  {$label}" . ($hint !== '' ? "  {$hint}" : '') . "\n");
}

function makeSite(string $owner, string $slug, string $name): array
{
    $site = Sites::create($owner, $slug . '-' . bin2hex(random_bytes(3)), $name);
    return Db::one('SELECT * FROM sites WHERE id = ?', [(string) $site['id']]);
}

function activateTemplate(string $sid, string $body, string $css = ''): void
{
    $tpl = Templates::create($sid, 'Test Template', Templates::defaults(), $css, $body, 'default');
    Templates::apply($sid, (string) $tpl['id']);
}

echo "== 1. 首页设计文档：getOrCreateHome / home / setStatus ==\n";
$site = makeSite('u_home', 'home-design-test', 'Home Site');
$sid = (string) $site['id'];

ok('无首页设计时 home() 为 null', PageDesign::home($sid) === null);

$h = PageDesign::getOrCreateHome($sid);
ok('getOrCreateHome 建出 slug=home', (string) $h['slug'] === PageDesign::HOME_SLUG);
ok('草稿状态 + 默认名', (string) $h['status'] === 'draft' && (string) $h['name'] === '首页');
$h2 = PageDesign::getOrCreateHome($sid);
ok('getOrCreateHome 幂等（同一 id）', (string) $h2['id'] === (string) $h['id']);

ok('草稿不参与前台首页渲染', PageDesign::home($sid) === null);

$pub = PageDesign::setStatus($sid, (string) $h['id'], 'published');
ok('setStatus 发布成功', (string) $pub['status'] === 'published');
ok('发布后 home() 返回该设计', (PageDesign::home($sid)['id'] ?? '') === (string) $h['id']);

try {
    PageDesign::setStatus($sid, (string) $h['id'], 'bogus');
    ok('非法状态抛 422', false);
} catch (HttpError $e) {
    ok('非法状态抛 422', $e->status === 422);
}
$otherSite = makeSite('u_home2', 'home-design-other', 'Other Site');
try {
    PageDesign::setStatus((string) $otherSite['id'], (string) $h['id'], 'published');
    ok('跨站点 setStatus 抛 404', false);
} catch (HttpError $e) {
    ok('跨站点 setStatus 抛 404', $e->status === 404);
}

echo "== 2. 首页 `/` 渲染：首页设计优先 + 全出血 + tokens + when ==\n";
activateTemplate($sid, '<section class="tpl-home"><h1>[[field:title]]</h1>[[field:body]]</section>');

$doc = [
    'sections' => [
        [
            'id' => 'sec_hero', 'settings' => ['bg' => '#111111', 'max_width' => 1200, 'padding' => '40 0'],
            'columns' => [[
                'id' => 'col_hero', 'width' => 1,
                'blocks' => [['id' => 'blk_hero', 'type' => 'heading', 'data' => ['text' => 'POSTER HERO UNIQUE']]],
            ]],
        ],
        [
            'id' => 'sec_fb', 'when' => 'soul:fb-ad-target',
            'columns' => [[
                'id' => 'col_fb', 'width' => 1,
                'blocks' => [['id' => 'blk_fb', 'type' => 'heading', 'data' => ['text' => 'FB APP DOWNLOAD UNIQUE']]],
            ]],
        ],
    ],
];
$upd = PageDesign::update((string) $h['id'], [
    'blocks_json' => $doc,
    'settings_json' => ['noindex' => false, 'tokens' => ['accent' => '#ff0000']],
], (int) $pub['_rev']);
// normalizeDoc 保留 section when 字段
ok('normalizeDoc 保留 section when', str_contains((string) $upd['blocks_json'], 'soul:fb-ad-target'));

$_GET = [];
Context::reset();
$out = PublicSite::build($site, '/');
$html = (string) ($out['html'] ?? '');
ok('首页设计 200', (int) $out['status'] === 200, 'status=' . ($out['status'] ?? ''));
ok('渲染首页设计区块', str_contains($html, 'POSTER HERO UNIQUE'));
ok('渲染 section 背景', str_contains($html, 'background:#111111'));
ok('全出血容器 class', str_contains($html, 'site-body--full'));
ok('不渲染模板 body（旧路径被跳过）', !str_contains($html, 'tpl-home'));
ok('未命中 soul 时条件区块不输出', !str_contains($html, 'FB APP DOWNLOAD UNIQUE'));
ok('设计 tokens 追加到 theme css', str_contains($html, '--t-accent:#ff0000'));

$soul = Souls::create($sid, [
    'name' => 'fb-ad-target',
    'conditions_json' => ['all' => [['field' => 'utm_source', 'op' => 'eq', 'value' => 'facebook']]],
    'status' => 'active',
]);
ok('创建 soul fb-ad-target', $soul !== null);

$_GET = ['utm_source' => 'facebook'];
Context::reset();
$outFb = PublicSite::build($site, '/');
$htmlFb = (string) ($outFb['html'] ?? '');
ok('命中 soul 后条件区块输出', str_contains($htmlFb, 'FB APP DOWNLOAD UNIQUE'));
ok('命中时仍保留主区块', str_contains($htmlFb, 'POSTER HERO UNIQUE'));

$_GET = [];
Context::reset();

echo "== 3. /design/home 保留 → 404 ==\n";
$outDesign = PublicSite::build($site, '/design/home');
ok('/design/home 返回 404', (int) ($outDesign['status'] ?? 0) === 404);

echo "== 4. noindex 控制 ==\n";
$cur = PageDesign::get((string) $h['id']);
$upd2 = PageDesign::update((string) $h['id'], ['settings_json' => ['noindex' => true, 'tokens' => []]], (int) $cur['_rev']);
$outNoindex = PublicSite::build($site, '/');
ok('设计 noindex=true 输出 noindex meta', str_contains((string) $outNoindex['html'], 'noindex'));
// 恢复发布态（update 不改 status，应仍为 published）
ok('更新设置后仍为 published', (string) $upd2['status'] === 'published');

echo "== 5. 回退旧逻辑：未配置/未发布首页设计 → 模板 body 零回归 ==\n";
$fallbackSite = makeSite('u_homefb', 'home-fallback', 'Fallback Site');
$fsid = (string) $fallbackSite['id'];
activateTemplate($fsid, '<section class="tpl-home"><h1>[[field:title]]</h1>[[field:body]]</section>');
$outF = PublicSite::build($fallbackSite, '/');
$htmlF = (string) ($outF['html'] ?? '');
ok('无首页设计时旧模板 body 生效', str_contains($htmlF, 'tpl-home'));
ok('旧路径不标记全出血', !str_contains($htmlF, 'site-body--full'));

// 草稿（未发布）也不接管
$fh = PageDesign::getOrCreateHome($fsid);
$outDraft = PublicSite::build($fallbackSite, '/');
ok('草稿首页设计不接管首页', str_contains((string) $outDraft['html'], 'tpl-home'));

@unlink($tmp);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);

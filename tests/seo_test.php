<?php
/**
 * SEO 测试：php tests/seo_test.php
 * 覆盖：seo 合并/条目覆盖、settingsSave 修复(source)、sitemap/robots、条目 seo 存取、head 关键标签(source)。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Auth', 'Access', 'Render', 'Blocks', 'Templates'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/seo_' . bin2hex(random_bytes(4)) . '.sqlite';
copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);

$site = Sites::create('u_seo', 'seo-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

/* ---------- settingsSave 修复（源码断言） ---------- */
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$s = strpos($admin, 'function settingsSave');
$seg = $s !== false ? substr($admin, $s, 1600) : '';
ok('settingsSave 保存 seo_title', str_contains($seg, "'seo_title' => 'string'"));
ok('settingsSave 保存 seo_description', str_contains($seg, "'seo_description' => 'string'"));
ok('settingsSave 含 canonical_base/default_og_image', str_contains($seg, "'canonical_base'") && str_contains($seg, "'default_og_image'"));

/* ---------- 站点级 seo ---------- */
Settings::set($sid, 'seo_title', '品牌S');
Settings::set($sid, 'seo_description', '站点描述D');
Settings::set($sid, 'canonical_base', 'https://seo.example.com');
Settings::set($sid, 'default_og_image', '/brand/og.png');
$settings = Settings::all($sid);
$seo = Render::seo($site, $settings);
ok('站点 seo title=seo_title', $seo['title'] === '品牌S', $seo['title']);
ok('站点 seo description=seo_description', $seo['description'] === '站点描述D');
ok('canonical 用 canonical_base', str_starts_with((string) $seo['canonical'], 'https://seo.example.com'), $seo['canonical']);
ok('默认社交图转绝对 URL', $seo['og_image'] === 'https://seo.example.com/brand/og.png', $seo['og_image']);
ok('og:type=website（无条目）', $seo['og_type'] === 'website');

/* ---------- 条目覆盖优先 ---------- */
$coll = Collections::get($sid, 'posts');
$entry = Entries::create($sid, $coll, ['title' => '页标题', 'slug' => 'seo-e1'], 'published', [
    'seo_title' => '覆盖标题T', 'seo_description' => '覆盖描述D', 'og_image_ref' => 'https://cdn/e.jpg', 'noindex' => 1, 'canonical' => 'https://seo.example.com/custom',
]);
ok('条目 seo 存取还原', ($entry['seo']['seo_title'] ?? '') === '覆盖标题T');
$seo2 = Render::seo($site, $settings, $entry, 'posts', (array) $entry['seo']);
ok('条目覆盖 SEO 标题优先', str_contains((string) $seo2['title'], '覆盖标题T'));
ok('条目覆盖 SEO 描述优先', $seo2['description'] === '覆盖描述D');
ok('条目 og_image 覆盖（绝对）', $seo2['og_image'] === 'https://cdn/e.jpg');
ok('条目 canonical 覆盖', $seo2['canonical'] === 'https://seo.example.com/custom');
ok('条目 noindex→不可索引', $seo2['indexable'] === false);
ok('og:type=article（条目）', $seo2['og_type'] === 'article');

/* ---------- JSON-LD ---------- */
$ld = Render::jsonld($site, $entry, 'T', 'D', 'https://seo.example.com/custom', 'https://cdn/e.jpg', 'https://seo.example.com', 'article');
$types = array_map(fn($n) => $n['@type'] ?? '', (array) ($ld['@graph'] ?? []));
ok('JSON-LD 含 Organization', in_array('Organization', $types, true));
ok('JSON-LD 含 Article', in_array('Article', $types, true));
ok('JSON-LD 含 BreadcrumbList', in_array('BreadcrumbList', $types, true));

/* ---------- sitemap ---------- */
$sm = Render::sitemap($site);
ok('sitemap 为 urlset XML', str_contains($sm, '<urlset') && str_contains($sm, '</urlset>'));
ok('sitemap 含该条目 URL', str_contains($sm, '/blog/seo-e1'));
ok('sitemap 含 canonical base', str_contains($sm, 'https://seo.example.com'));

/* ---------- robots ---------- */
$rb = Render::robots($site);
ok('robots 可索引含 Allow + Sitemap', str_contains($rb, 'Allow: /') && str_contains($rb, 'Sitemap: https://seo.example.com/sitemap.xml'));
Settings::set($sid, 'indexable', '0');
$rb2 = Render::robots($site);
ok('robots 不可索引含 Disallow', str_contains($rb2, 'Disallow: /'));

/* ---------- head 标签（源码断言） ---------- */
$view = (string) file_get_contents($root . '/views/site.php');
ok('head 含 canonical', str_contains($view, 'rel="canonical"'));
ok('head 含 og:description', str_contains($view, 'og:description'));
ok('head 含 og:image', str_contains($view, 'og:image'));
ok('head 含 twitter:card', str_contains($view, 'twitter:card'));
ok('head 含 JSON-LD script', str_contains($view, 'application/ld+json'));

@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);

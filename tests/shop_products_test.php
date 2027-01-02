<?php
/**
 * 商城（商品目录 / 购物车）回归测试：php tests/shop_products_test.php [base_url]
 *
 * 覆盖（拆分 1/6：数据层 + 商品 CRUD + 后台管理）：
 *   1) 迁移 040_shop.sql 建表成功（6 张 shop_* 表都在）
 *   2) Shop::create / get / bySlug / update / toggle / delete（软删）+ 校验（空名/负价/规格清洗）
 *   3) 后台：未登录跳登录；登录后 /shop/products 列表页 200；新建/编辑/上下架/删除走 PRG
 *   4) 购物车（拆分 2/6 的领域层先验）：ensureCart + add + setQty + 剔除已删商品 + 合计
 *
 * 前置：需要运行中的站点服务（php -S 127.0.0.1:8100 -t public public/index.php）+ 已迁移的 DB。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Auth.php';
require $root . '/app/Shortcodes.php';
require $root . '/app/Templates.php';
require $root . '/app/DesignTokens.php';
require $root . '/app/Render.php';
require $root . '/app/TemplateTags.php';
require $root . '/app/Shop.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0;
$fail = 0;
$failures = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

/**
 * @return array{status:int,headers:array<string,array<int,string>>,body:string}
 */
function http2(string $method, string $url, array $headers = [], ?string $body = null, ?string $contentType = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: ' . ($contentType ?? 'application/x-www-form-urlencoded');
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $h),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))][] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

function header1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

// ------------------------------------------------------------ 1. 迁移建表
$tables = array_map(
    static fn(array $r): string => (string) $r['name'],
    Db::all("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'shop_%' ORDER BY name")
);
$need = ['shop_coupons', 'shop_carts', 'shop_orders', 'shop_order_items', 'shop_products', 'shop_settings'];
$missing = array_diff($need, $tables);
ok('迁移 040 建出全部 shop_* 表', $missing === [], 'missing=' . implode(',', $missing));

// ------------------------------------------------------------ 2. 造站点（域测直接造，绕开 HTTP）
$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'shop-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'shop tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => 'shop-' . $stamp,
    'name' => '商城回归站',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);

// ------------------------------------------------------------ 3. 领域层 CRUD
$p = Shop::create($siteId, ['name' => '测试商品 A', 'price_cents' => '1990', 'stock' => '3', 'sku' => 'sku-a', 'attrs' => ['颜色' => '红']]);
ok('create 返回商品行', (string) ($p['id'] ?? '') !== '' && (int) $p['price_cents'] === 1990, 'id=' . (string) ($p['id'] ?? ''));
ok('slug 由名称生成', (string) ($p['slug'] ?? '') !== '', 'slug=' . (string) ($p['slug'] ?? ''));
ok('attrs 序列化', json_decode((string) ($p['attrs_json'] ?? '{}'), true) === ['颜色' => '红']);

$got = Shop::bySlug($siteId, (string) $p['slug']);
ok('bySlug 取到', $got !== null && (string) $got['id'] === (string) $p['id']);

$up = Shop::update($siteId, (string) $p['id'], ['price_cents' => '2500', 'stock' => '0', 'summary' => 'x']);
ok('update 价格/库存', (int) $up['price_cents'] === 2500 && (int) $up['stock'] === 0);

$tg = Shop::toggle($siteId, (string) $p['id']);
ok('toggle 下架', (int) $tg['enabled'] === 0);
$tg2 = Shop::toggle($siteId, (string) $p['id']);
ok('toggle 上架', (int) $tg2['enabled'] === 1);

$p2 = Shop::create($siteId, ['name' => '测试商品 B', 'price_cents' => '0']);
Shop::delete($siteId, (string) $p2['id']);
ok('delete 软删后 bySlug/get 取不到', Shop::bySlug($siteId, (string) $p2['slug']) === null && Shop::get($siteId, (string) $p2['id']) === null);

try {
    Shop::create($siteId, ['name' => '  ']);
    ok('空名被拦', false);
} catch (HttpError $e) {
    ok('空名被拦', $e->errorCode === 'SHOP_NAME_REQUIRED', 'code=' . $e->errorCode);
}
try {
    Shop::create($siteId, ['name' => '负价', 'price_cents' => '-5']);
    ok('负价被拦', false);
} catch (HttpError $e) {
    ok('负价被拦', $e->errorCode === 'SHOP_PRICE_INVALID', 'code=' . $e->errorCode);
}

$p3 = Shop::create($siteId, ['name' => '规格清洗', 'attrs' => ['k' . str_repeat('长', 80) => 'v', 'size' => 'XL']]);
$attrs3 = json_decode((string) $p3['attrs_json'], true);
ok('超 64 字规格键被截断/丢弃', isset($attrs3['size']) && (string) $attrs3['size'] === 'XL');

// ------------------------------------------------------------ 4. 购物车（领域层）
// Shop 内部用 writeCartCookie 同步 $_COOKIE，add/setQty/remove 串同一辆车；测试直接走 cookie 链。
unset($_COOKIE['ac_shop_cart']);
$c = Shop::add($siteId, (string) $p['id'], 2);
ok('加购生成行 + 合计', (int) $c['count'] === 2 && (int) $c['total_cents'] === 5000, 'total=' . (string) $c['total_cents']);
$c2 = Shop::setQty($siteId, (string) $p['id'], 5);
ok('改量重算合计', (int) $c2['count'] === 5 && (int) $c2['total_cents'] === 12500, 'total=' . (string) $c2['total_cents']);
$removed = Shop::remove($siteId, (string) $p['id']);
ok('删除行清空车', (int) $removed['count'] === 0 && (int) $removed['total_cents'] === 0);

// ------------------------------------------------------------ 5. 后台 HTTP
$slug = 'shop-' . $stamp;
$domain = 'shop-' . $stamp . '.test';
Db::insert('domains', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'hostname' => $domain,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
$token = Auth::startSession($ownerId);
$session = 'ac_session=' . $token;
$host = ['Host: ' . $domain];

$anon = http2('GET', $base . '/admin/s/' . $slug . '/shop/products', $host);
ok('未登录访问商品页跳登录', in_array($anon['status'], [302, 303], true) && str_contains(header1($anon, 'location'), '/login'), 'status=' . $anon['status']);

$list = http2('GET', $base . '/admin/s/' . $slug . '/shop/products', array_merge($host, ['Cookie: ' . $session]));
ok('登录后商品列表 200', $list['status'] === 200, 'status=' . $list['status'] . ' body=' . substr(preg_replace('/\s+/', ' ', strip_tags($list['body'])), 0, 120));
ok('列表渲染已有商品', str_contains($list['body'], '测试商品 A') && str_contains($list['body'], 'shop/products/new'));
ok('侧栏出现商城分组', str_contains($list['body'], 'data-group="shop"') && str_contains($list['body'], '商城'));

preg_match('/name="_csrf" value="([0-9a-f]{32,64})"/', $list['body'], $cm);
$csrf = (string) ($cm[1] ?? '');
ok('列表页下发 CSRF', $csrf !== '');

$cookie = 'Cookie: ' . $session;
$mkPost = function (string $path, array $form) use ($base, $host, $cookie, $csrf, $domain): array {
    $form['_csrf'] = $csrf;
    return http2('POST', $base . $path, array_merge($host, [$cookie, 'Host: ' . $domain]), http_build_query($form));
};

$r = $mkPost('/admin/s/' . $slug . '/shop/products/new', [
    'name' => 'HTTP 建的商品',
    'price_cents' => '99.5',
    'sku' => 'http-1',
    'stock' => '-1',
    'enabled' => '1',
    'attrs[颜色][key]' => '颜色',
    'attrs[颜色][value]' => '蓝',
]);
ok('HTTP 新建商品走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), '/shop/products/'), 'status=' . $r['status'] . ' loc=' . header1($r, 'location'));
$created = Db::one("SELECT * FROM shop_products WHERE site_id = ? AND name = ?", [$siteId, 'HTTP 建的商品']);
ok('库里确有该商品且价格 99.5 元=9950 分', $created !== null && (int) $created['price_cents'] === 9950);
ok('attrs 表单键值落库', json_decode((string) ($created['attrs_json'] ?? '{}'), true) === ['颜色' => '蓝']);

$edit = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('编辑页 200 且回填', $edit['status'] === 200 && str_contains($edit['body'], 'HTTP 建的商品'));
ok('编辑页含分类选择', str_contains($edit['body'], 'name="category_id"'));

// 后台图片：按媒体 ID 添加 + 编辑页回显
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']), [
    'name' => 'HTTP 改的名字',
    'price_cents' => '88',
    'sku' => 'http-1',
    'stock' => '-1',
    'enabled' => '1',
    'images_add' => 'imgAdd123456, imgAdd654321',
]);
$updImg = Shop::images(Shop::get($siteId, (string) $created['id']));
ok('后台按媒体 ID 添加图片', count($updImg) === 2 && $updImg[0]['id'] === 'imgAdd123456' && $updImg[1]['id'] === 'imgAdd654321', json_encode($updImg, JSON_UNESCAPED_UNICODE));
$editImg = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('编辑页回显图片', str_contains($editImg['body'], 'imgAdd123456') && str_contains($editImg['body'], '/media/imgAdd123456'));

// 后台图片：上传新图（multipart，落媒体库）+ 改 alt + 删除旧图
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$tmpPng = sys_get_temp_dir() . '/shop-test-' . $stamp . '.png';
file_put_contents($tmpPng, $png);
$boundary = '----shopTest' . $stamp;
$mp = '';
$mpAdd = static function (string $k, string $v) use (&$mp, $boundary): void {
    $mp .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
};
$mpAdd('_csrf', $csrf);
$mpAdd('name', 'HTTP 改的名字');
$mpAdd('price_cents', '88');
$mpAdd('sku', 'http-1');
$mpAdd('stock', '-1');
$mpAdd('enabled', '1');
$mpAdd('images[0][id]', 'imgAdd123456');
$mpAdd('images[0][alt]', '主图alt');
$mpAdd('images[0][sort]', '0');
$mpAdd('images[1][id]', 'imgAdd654321');
$mpAdd('images[1][alt]', '');
$mpAdd('images[1][sort]', '1');
$mpAdd('images[1][remove]', '1');
$mp .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"images_upload[]\"; filename=\"test.png\"\r\nContent-Type: image/png\r\n\r\n{$png}\r\n";
$mp .= "--{$boundary}--\r\n";
$resUp = http2('POST', $base . '/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']), array_merge($host, [$cookie, 'Host: ' . $domain]), $mp, 'multipart/form-data; boundary=' . $boundary);
$updImg2 = Shop::images(Shop::get($siteId, (string) $created['id']));
$uploadedId = (string) ($updImg2[1]['id'] ?? '');
$mediaRow = $uploadedId !== '' ? Db::one("SELECT id, status FROM media WHERE id = ? AND site_id = ?", [$uploadedId, $siteId]) : null;
ok('后台上传新图落媒体库', $resUp['status'] === 303 && count($updImg2) === 2 && $mediaRow !== null && (string) $mediaRow['status'] === 'ready', 'status=' . $resUp['status'] . ' imgs=' . json_encode($updImg2, JSON_UNESCAPED_UNICODE));
ok('后台图片 alt 保留 + 删除生效', ($updImg2[0]['alt'] ?? '') === '主图alt' && !in_array('imgAdd654321', array_column($updImg2, 'id'), true));
@unlink($tmpPng);

$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']), [
    'name' => 'HTTP 改的名字',
    'price_cents' => '88',
    'sku' => 'http-1',
    'stock' => '-1',
    'enabled' => '1',
]);
ok('HTTP 保存走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='), 'loc=' . header1($r, 'location'));
$upd = Shop::get($siteId, (string) $created['id']);
ok('改名+改价生效', (string) ($upd['name'] ?? '') === 'HTTP 改的名字' && (int) ($upd['price_cents'] ?? 0) === 8800);

$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']) . '/toggle', []);
$st1 = (int) (Shop::get($siteId, (string) $created['id'])['enabled'] ?? 0);
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']) . '/toggle', []);
$st2 = (int) (Shop::get($siteId, (string) $created['id'])['enabled'] ?? 0);
ok('上下架切换', $st1 + $st2 === 1, "states={$st1},{$st2}");

$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $created['id']) . '/delete', []);
ok('HTTP 删除走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='), 'loc=' . header1($r, 'location'));
ok('删除后列表不再显示', !str_contains(http2('GET', $base . '/admin/s/' . $slug . '/shop/products', array_merge($host, [$cookie, 'Host: ' . $domain]))['body'], 'HTTP 改的名字'));

// 后台分类页
$adminCat = Shop::createCategory($siteId, ['name' => '后台分类', 'slug' => 'admin-cat', 'enabled' => '1']);
$catPageHttp = http2('GET', $base . '/admin/s/' . $slug . '/shop/categories', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台分类列表 200 且列出分类', $catPageHttp['status'] === 200 && str_contains($catPageHttp['body'], '后台分类'));
$r = $mkPost('/admin/s/' . $slug . '/shop/categories/new', ['name' => 'HTTP 建分类', 'slug' => 'http-cat', 'enabled' => '1']);
ok('HTTP 新建分类走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), '/shop/categories'));
$httpCat = Shop::categoryBySlug($siteId, 'http-cat');
ok('库里确有 HTTP 分类', $httpCat !== null && (string) ($httpCat['name'] ?? '') === 'HTTP 建分类');
$r = $mkPost('/admin/s/' . $slug . '/shop/categories/' . rawurlencode((string) $httpCat['id']), ['name' => 'HTTP 改分类', 'slug' => 'http-cat', 'enabled' => '1']);
$httpCat2 = Shop::categoryBySlug($siteId, 'http-cat');
ok('HTTP 改分类名生效', (string) ($httpCat2['name'] ?? '') === 'HTTP 改分类');
$r = $mkPost('/admin/s/' . $slug . '/shop/categories/' . rawurlencode((string) $httpCat['id']) . '/delete', []);
ok('HTTP 删除分类走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='));

// 后台变体矩阵：选项 + 变体保存
$vHttp = Shop::create($siteId, ['name' => 'HTTP 变体商品', 'price_cents' => '1000', 'stock' => '0', 'enabled' => '1']);
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $vHttp['id']), [
    'name' => 'HTTP 变体商品', 'price_cents' => '10', 'sku' => '', 'stock' => '0', 'enabled' => '1',
    'options[0][name]' => '颜色', 'options[0][values]' => '红,蓝',
]);
$optSaved = Shop::options(Shop::get($siteId, (string) $vHttp['id']));
ok('后台保存选项定义', count($optSaved) === 1 && $optSaved[0]['values'] === ['红', '蓝']);
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $vHttp['id']), [
    'name' => 'HTTP 变体商品', 'price_cents' => '10', 'sku' => '', 'stock' => '0', 'enabled' => '1',
    'options[0][name]' => '颜色', 'options[0][values]' => '红,蓝',
    'variants[0][options][颜色]' => '红', 'variants[0][price_cents]' => '12.5', 'variants[0][sku]' => 'HR', 'variants[0][stock]' => '4', 'variants[0][weight_g]' => '0', 'variants[0][enabled]' => '1',
    'variants[1][options][颜色]' => '蓝', 'variants[1][price_cents]' => '', 'variants[1][sku]' => 'HB', 'variants[1][stock]' => '2', 'variants[1][weight_g]' => '0', 'variants[1][enabled]' => '1',
]);
$vSaved = Shop::variants($siteId, (string) $vHttp['id']);
ok('后台保存变体矩阵（元→分 + 留空继承）', count($vSaved) === 2 && (int) $vSaved[0]['price_cents'] === 1250 && (string) $vSaved[0]['sku'] === 'HR' && (int) $vSaved[1]['price_cents'] === -1, json_encode($vSaved, JSON_UNESCAPED_UNICODE));
$vEdit = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $vHttp['id']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('编辑页渲染变体矩阵', str_contains($vEdit['body'], 'variants[0][sku]') && str_contains($vEdit['body'], '红') && str_contains($vEdit['body'], '蓝'));
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $vHttp['id']), [
    'name' => 'HTTP 变体商品', 'price_cents' => '10', 'sku' => '', 'stock' => '0', 'enabled' => '1',
    'product_type' => '配件', 'vendor' => '测试牌', 'tags' => 'A,B',
]);
$metaSaved = Shop::get($siteId, (string) $vHttp['id']);
ok('后台保存类型/品牌/标签', (string) $metaSaved['product_type'] === '配件' && (string) $metaSaved['vendor'] === '测试牌' && Shop::tags($metaSaved) === ['A', 'B']);
$metaEdit = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $vHttp['id']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('编辑页含类型/品牌/标签字段', str_contains($metaEdit['body'], 'name="product_type"') && str_contains($metaEdit['body'], 'name="vendor"') && str_contains($metaEdit['body'], 'name="tags"'));

// 后台运费分区
$zHttp = Shop::createShippingZone($siteId, ['name' => 'HTTP 分区', 'cities' => '测试市', 'mode' => 'flat', 'flat_cents' => '300', 'enabled' => '1']);
$zPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/shipping', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台运费分区页 200 且列出分区', $zPage['status'] === 200 && str_contains($zPage['body'], 'HTTP 分区'));
$r = $mkPost('/admin/s/' . $slug . '/shop/shipping/' . rawurlencode((string) $zHttp['id']), ['name' => 'HTTP 分区改', 'cities' => '测试市', 'mode' => 'flat', 'flat_yuan' => '4.5', 'enabled' => '1']);
$zHttp2 = Shop::shippingZone($siteId, (string) $zHttp['id']);
ok('后台保存分区（元→分）', (string) $zHttp2['name'] === 'HTTP 分区改' && (int) $zHttp2['flat_cents'] === 450);
Shop::deleteShippingZone($siteId, (string) $zHttp['id']);

// ------------------------------------------------------------ 6. 结算下单 / 订单状态机 / 优惠券 / 运费 / 前台路由
$cp = Shop::createCoupon($siteId, ['code' => 'HALF', 'type' => 'percent', 'value' => '50', 'min_total_cents' => '10000', 'enabled' => '1']);
ok('建券成功', (string) ($cp['id'] ?? '') !== '', 'id=' . (string) ($cp['id'] ?? ''));

$cpBad = null;
try {
    Shop::createCoupon($siteId, ['code' => 'HALF', 'type' => 'fixed', 'value' => '100']);
} catch (HttpError $e) {
    $cpBad = $e;
}
ok('重复券码被拦', $cpBad instanceof HttpError && $cpBad->errorCode === 'SHOP_COUPON_EXISTS');

// 前台路由：登录站点（Host 头）+ 建一个上架商品（限量库存，便于验证扣减）
$pB = Shop::create($siteId, ['name' => '前台商品', 'price_cents' => '20000', 'stock' => '5', 'enabled' => '1']);
$siteRow = ['id' => $siteId, 'slug' => $slug, 'name' => '商城回归站', 'locale' => 'zh-CN', 'status' => 'active', 'owner_id' => $ownerId, 'created_at' => Str::now()];

$shopList = http2('GET', $base . '/shop', $host);
ok('前台 /shop 200', $shopList['status'] === 200, 'status=' . $shopList['status']);
ok('/shop 渲染商品列表', str_contains($shopList['body'], '前台商品') && str_contains($shopList['body'], '/shop/'));

$det = http2('GET', $base . '/shop/' . rawurlencode((string) $pB['slug']), $host);
ok('前台 /shop/{slug} 200 且含加购', $det['status'] === 200 && str_contains($det['body'], '加入购物车') && str_contains($det['body'], '/shop/cart/add'), 'status=' . $det['status']);

$cartPage = http2('GET', $base . '/cart', $host);
ok('前台 /cart 200', $cartPage['status'] === 200, 'status=' . $cartPage['status']);
$coPage = http2('GET', $base . '/checkout', $host);
ok('前台 /checkout 200', $coPage['status'] === 200, 'status=' . $coPage['status']);

// 模板标签渲染
$t1 = TemplateTags::expand('[[shop:products list=4]]', $siteRow);
ok('模板标签 [[shop:products]] 渲染列表', str_contains($t1, '前台商品'), 'out=' . substr($t1, 0, 80));
$t2 = TemplateTags::expand('[[shop:product ' . $pB['slug'] . ']]', $siteRow);
ok('模板标签 [[shop:product <slug>]] 渲染详情', str_contains($t2, '加入购物车') && str_contains($t2, '前台商品'), 'out=' . substr(strip_tags($t2), 0, 120));
$t3 = TemplateTags::expand('[[shop:cart]]', $siteRow);
ok('模板标签 [[shop:cart]] 渲染（空车提示）', str_contains($t3, '购物车') && str_contains($t3, '空'));

// 领域层下单：造车 → 下单（含券 + 运费）。cookie token 串起购物车（Shop::add 内部写 cookie）。
Shop::setSetting($siteId, 'shipping_mode', 'flat');
Shop::setSetting($siteId, 'shipping_flat_cents', '500');
$oc = Shop::add($siteId, (string) $pB['id'], 1);
$beforeStock = (int) Shop::get($siteId, (string) $pB['id'])['stock'];
$order = Shop::checkout($siteId, [
    'name' => '测试买家', 'email' => 'buyer-' . $stamp . '@example.test', 'phone' => '13800000000',
    'address' => '测试路 1 号', 'city' => '杭州', 'coupon' => 'HALF',
]);
ok('下单成功返回订单', (string) ($order['id'] ?? '') !== '' && (string) $order['status'] === 'pending', 'order_no=' . (string) ($order['order_no'] ?? ''));
ok('订单金额拆分（商品 200.00 - 券 50% = 100.00 + 运费 5.00 = 105.00）', (int) $order['items_total_cents'] === 20000 && (int) $order['discount_cents'] === 10000 && (int) $order['shipping_cents'] === 500 && (int) $order['total_cents'] === 10500, json_encode([
    'items' => $order['items_total_cents'], 'disc' => $order['discount_cents'], 'ship' => $order['shipping_cents'], 'total' => $order['total_cents'],
]));
$afterStock = (int) Shop::get($siteId, (string) $pB['id'])['stock'];
ok('下单扣减库存', $afterStock === $beforeStock - 1, "before={$beforeStock} after={$afterStock}");
$used = Shop::coupon($siteId, 'HALF');
ok('优惠券核销 used_count +1', (int) ($used['used_count'] ?? 0) === 1);

// ------------------------------------------------------------ 结构化收货地址（S25）
$oc2 = Shop::add($siteId, (string) $pB['id'], 1);
$ordAddr = Shop::checkout($siteId, [
    'name' => '跨境买家', 'email' => 'cross-' . $stamp . '@example.test',
    'address' => '1 Infinite Loop', 'city' => 'Cupertino', 'province' => 'California', 'country' => 'USA',
]);
ok('下单写入 ship_province/ship_country', (string) $ordAddr['ship_province'] === 'California' && (string) $ordAddr['ship_country'] === 'USA', json_encode([$ordAddr['ship_province'], $ordAddr['ship_country']]));
ok('orderLookupHtml 展示省/国', str_contains(Shop::orderLookupHtml(['id' => $siteId], $ordAddr), 'California') && str_contains(Shop::orderLookupHtml(['id' => $siteId], $ordAddr), 'USA'));
$updAddr = Shop::updateOrderShipping($siteId, (string) $ordAddr['id'], ['ship_province' => 'WA', 'ship_country' => 'CA', 'ship_city' => 'Seattle']);
ok('updateOrderShipping 改省/国/城市', (string) $updAddr['ship_province'] === 'WA' && (string) $updAddr['ship_country'] === 'CA' && (string) $updAddr['ship_city'] === 'Seattle', json_encode([$updAddr['ship_province'], $updAddr['ship_country'], $updAddr['ship_city']]));
$csvRows = Shop::exportOrdersCsv($siteId, '', 100);
ok('订单 CSV 含省/国列（表头）', in_array('ship_province', $csvRows[0], true) && in_array('ship_country', $csvRows[0], true), json_encode($csvRows[0]));
$csvHasAddr = false;
foreach ($csvRows as $r) {
    if (($r[0] ?? '') === (string) $ordAddr['order_no']) {
        $csvHasAddr = ($r[5] ?? '') === 'CA' && ($r[6] ?? '') === 'Seattle';
        break;
    }
}
ok('订单 CSV 行带出省/国/城市', $csvHasAddr, json_encode($csvRows[0]));
// 结算表单含省/国输入（需非空车才渲染表单）
$ocForm = Shop::add($siteId, (string) $pB['id'], 1);
$ck2 = Shop::checkoutHtml(['id' => $siteId]);
ok('结算表单含省/国输入', str_contains($ck2, 'name="province"') && str_contains($ck2, 'name="country"'));

// 幂等：同车重复下单（车已清 → 走新逻辑会报空车；改验 pending 幂等需同 cart 同 email，构造新单前清车已删 cart，故验状态机为主）
$ord2 = Shop::setOrderStatus($siteId, (string) $order['id'], 'paid', '线下转账');
ok('订单 pending→paid', (string) ($ord2['status'] ?? '') === 'paid', 'status=' . (string) ($ord2['status'] ?? ''));
$ord3 = Shop::setOrderStatus($siteId, (string) $order['id'], 'shipped', 'SF123');
ok('订单 paid→shipped + 单号', (string) ($ord3['status'] ?? '') === 'shipped' && (string) $ord3['tracking_no'] === 'SF123');
try {
    Shop::setOrderStatus($siteId, (string) $order['id'], 'paid');
    ok('非法状态流转被拦', false);
} catch (HttpError $e) {
    ok('非法状态流转被拦', $e->errorCode === 'SHOP_ORDER_STATUS_INVALID', 'code=' . $e->errorCode);
}

try {
    Shop::setOrderStatus($siteId, (string) $order['id'], 'cancelled');
    ok('shipped 不可取消被拦', false);
} catch (HttpError $e) {
    ok('shipped 不可取消被拦', $e->errorCode === 'SHOP_ORDER_STATUS_INVALID', 'code=' . $e->errorCode);
}

// 取消回补库存
$pC = Shop::create($siteId, ['name' => '取消测商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
Shop::add($siteId, (string) $pC['id'], 1);
$ordX = Shop::checkout($siteId, ['name' => '甲', 'email' => 'cancel-' . $stamp . '@example.test']);
$stockBefore = (int) Shop::get($siteId, (string) $pC['id'])['stock'];
$ordXc = Shop::setOrderStatus($siteId, (string) $ordX['id'], 'cancelled');
$stockAfter = (int) Shop::get($siteId, (string) $pC['id'])['stock'];
ok('取消订单回补库存', $stockAfter === $stockBefore + 1, "before={$stockBefore} after={$stockAfter}");

// 库存超卖防护：限量 1，两单串行下单（第一单成功后重新加购再下第二单）
$pD = Shop::create($siteId, ['name' => '限量品', 'price_cents' => '100', 'stock' => '1', 'enabled' => '1']);
Shop::add($siteId, (string) $pD['id'], 1);
$okFirst = true;
try {
    Shop::checkout($siteId, ['name' => '先者', 'email' => 'first-' . $stamp . '@example.test']);
} catch (HttpError) {
    $okFirst = false;
}
Shop::add($siteId, (string) $pD['id'], 1);
$secondErr = null;
try {
    Shop::checkout($siteId, ['name' => '后者', 'email' => 'second-' . $stamp . '@example.test']);
} catch (HttpError $e) {
    $secondErr = $e;
}
$finalStock = (int) Shop::get($siteId, (string) $pD['id'])['stock'];
ok('限量 1 防超卖（第二单被拦、库存不 <0）', $okFirst && $secondErr instanceof HttpError && $secondErr->errorCode === 'SHOP_STOCK_SHORT' && $finalStock === 0, 'final=' . $finalStock);

// 运费策略
Shop::setSetting($siteId, 'shipping_mode', 'threshold_free');
Shop::setSetting($siteId, 'free_threshold_cents', '10000');
ok('满额免邮：达门槛运费 0', Shop::shippingCents($siteId, 10000, 1) === 0);
ok('满额免邮：未达门槛收固定运费', Shop::shippingCents($siteId, 5000, 1) === 500);
ok('包邮模式运费 0', (function () use ($siteId): int {
    Shop::setSetting($siteId, 'shipping_mode', 'free');
    $r = Shop::shippingCents($siteId, 100, 3);
    Shop::setSetting($siteId, 'shipping_mode', 'flat');
    return $r;
})() === 0);

// ------------------------------------------------------------ 商品图片（S1）
$imgA = 'aBcD123456';
$imgB = 'eFgH789012';
$pImg = Shop::create($siteId, [
    'name' => '带图商品', 'price_cents' => '990', 'stock' => '3',
    'images' => [['id' => $imgA, 'alt' => '红色款正面'], ['id' => $imgB, 'alt' => '']],
]);
$imgs = Shop::images($pImg);
ok('create 带图片并归一', count($imgs) === 2 && $imgs[0]['id'] === $imgA && $imgs[0]['alt'] === '红色款正面' && $imgs[1]['id'] === $imgB, json_encode($imgs, JSON_UNESCAPED_UNICODE));
$pImg2 = Shop::update($siteId, (string) $pImg['id'], ['images' => ['bad id!', $imgB, $imgB, ['id' => $imgA, 'alt' => '改']]]);
$imgs2 = Shop::images($pImg2);
ok('update 替换图片 + 过滤非法 id + 去重', count($imgs2) === 2 && $imgs2[0]['id'] === $imgB && $imgs2[1]['id'] === $imgA && $imgs2[1]['alt'] === '改', json_encode($imgs2, JSON_UNESCAPED_UNICODE));
$listHtml = Shop::productsListHtml(['id' => $siteId], ['list' => 50]);
ok('列表页主图渲染', str_contains($listHtml, 'src="/media/' . $imgB . '"'));
$detailHtml = Shop::productDetailHtml(['id' => $siteId], (string) $pImg2['slug']);
ok('详情页画廊渲染（主图 + 缩略图）', str_contains($detailHtml, 'shop-gallery') && str_contains($detailHtml, 'src="/media/' . $imgB . '"') && str_contains($detailHtml, 'src="/media/' . $imgA . '"'));
$pNoImg = Shop::create($siteId, ['name' => '无图商品', 'price_cents' => '100', 'stock' => '1']);
ok('无图商品不渲染 img', !str_contains(Shop::productDetailHtml(['id' => $siteId], (string) $pNoImg['slug']), '<img'));

// ------------------------------------------------------------ 商品分类（S2）
$cRoot = Shop::createCategory($siteId, ['name' => '服装', 'slug' => 'clothing', 'enabled' => '1']);
$cChild = Shop::createCategory($siteId, ['name' => 'T恤', 'parent_id' => (string) $cRoot['id'], 'enabled' => '1']);
ok('分类创建 + 父子', (string) ($cRoot['slug'] ?? '') === 'clothing' && (string) ($cChild['parent_id'] ?? '') === (string) $cRoot['id']);
$flat = Shop::categoryFlat($siteId, true);
$flatById = [];
foreach ($flat as $fc) { $flatById[(string) $fc['id']] = $fc; }
ok('分类树展平含深度', isset($flatById[(string) $cRoot['id']], $flatById[(string) $cChild['id']])
    && (int) $flatById[(string) $cRoot['id']]['depth'] === 0
    && (int) $flatById[(string) $cChild['id']]['depth'] === 1, json_encode(array_map(static fn($c) => [$c['name'], $c['depth']], $flat), JSON_UNESCAPED_UNICODE));
$dupSlug = Shop::createCategory($siteId, ['name' => '服装2', 'slug' => 'clothing', 'enabled' => '1']);
ok('slug 冲突自动加序号', (string) ($dupSlug['slug'] ?? '') === 'clothing-2', 'slug=' . (string) ($dupSlug['slug'] ?? ''));
$pCat = Shop::create($siteId, ['name' => '分类商品', 'price_cents' => '500', 'stock' => '2', 'category_id' => (string) $cChild['id']]);
ok('商品归属分类', (string) ($pCat['category_id'] ?? '') === (string) $cChild['id']);
$pCat2 = Shop::create($siteId, ['name' => '顶级分类商品', 'price_cents' => '600', 'stock' => '2', 'category_id' => 'clothing']);
ok('商品按分类 slug 归属', (string) ($pCat2['category_id'] ?? '') === (string) $cRoot['id']);
$byRoot = Shop::list($siteId, false, false, (string) $cRoot['id']);
ok('按分类过滤含子分类商品', count($byRoot) === 2, 'count=' . count($byRoot));
$byChild = Shop::list($siteId, false, false, (string) $cChild['id']);
ok('按子分类过滤只含子分类商品', count($byChild) === 1 && (string) $byChild[0]['id'] === (string) $pCat['id']);
$listCatHtml = Shop::productsListHtml(['id' => $siteId], ['category' => 'clothing']);
ok('列表按分类 slug 过滤渲染', str_contains($listCatHtml, '分类商品') && !str_contains($listCatHtml, '测试商品 A'));
$catPage = Shop::categoryPageHtml(['id' => $siteId], 'clothing');
ok('分类页渲染分类名 + 商品', str_contains($catPage, '服装') && str_contains($catPage, '分类商品'));
$navHtml = Shop::categoriesHtml(['id' => $siteId]);
ok('分类导航渲染', str_contains($navHtml, 'shop-categories') && str_contains($navHtml, '/shop/category/clothing'));
$detailCat = Shop::productDetailHtml(['id' => $siteId], (string) $pCat['slug']);
ok('详情页显示分类链接', str_contains($detailCat, '/shop/category/'));
$updCat = Shop::updateCategory($siteId, (string) $cRoot['id'], ['name' => '服饰']);
ok('分类改名', (string) ($updCat['name'] ?? '') === '服饰');
$tgCat = Shop::toggleCategory($siteId, (string) $cRoot['id']);
ok('分类停用', (int) ($tgCat['enabled'] ?? 1) === 0);
ok('停用分类不在启用树', !in_array((string) $cRoot['id'], array_column(Shop::categoryFlat($siteId, true), 'id'), true));
Shop::toggleCategory($siteId, (string) $cRoot['id']);
$cycleErr = null;
try {
    Shop::updateCategory($siteId, (string) $cRoot['id'], ['parent_id' => (string) $cChild['id']]);
} catch (HttpError $e) {
    $cycleErr = $e;
}
ok('父分类不能是子孙', $cycleErr instanceof HttpError && $cycleErr->errorCode === 'SHOP_CATEGORY_PARENT_INVALID');
Shop::deleteCategory($siteId, (string) $cRoot['id']);
ok('删分类后商品归未分类 + 子分类上移', (string) (Shop::get($siteId, (string) $pCat2['id'])['category_id'] ?? 'x') === ''
    && (string) (Shop::category($siteId, (string) $cChild['id'])['parent_id'] ?? 'x') === ''
    && (string) (Shop::get($siteId, (string) $pCat['id'])['category_id'] ?? '') === (string) $cChild['id']);

// ------------------------------------------------------------ 商品变体（S3）
$vProd = Shop::create($siteId, [
    'name' => '变体商品', 'price_cents' => '1000', 'stock' => '0', 'enabled' => '1',
    'options' => [['name' => '颜色', 'values' => ['红', '蓝']], ['name' => '尺码', 'values' => ['S', 'M']]],
]);
ok('选项定义落库', count(Shop::options($vProd)) === 2 && Shop::options($vProd)[0]['values'] === ['红', '蓝']);
$matrix = Shop::variantMatrix($vProd);
ok('变体矩阵 = 笛卡尔积 4 行', count($matrix) === 4 && $matrix[0]['label'] === '红 / S' && $matrix[3]['label'] === '蓝 / M');
$savedV = Shop::saveVariants($siteId, (string) $vProd['id'], [
    ['options' => ['颜色' => '红', '尺码' => 'S'], 'price_cents' => 1100, 'sku' => 'RS', 'stock' => 3],
    ['options' => ['颜色' => '红', '尺码' => 'M'], 'price_cents' => -1, 'sku' => 'RM', 'stock' => -1],
    ['options' => ['颜色' => '蓝', '尺码' => 'S'], 'price_cents' => 1200, 'sku' => 'BS', 'stock' => 0],
    ['options' => ['颜色' => '蓝', '尺码' => 'M'], 'price_cents' => 1300, 'sku' => 'BM', 'stock' => 2, 'enabled' => false],
]);
ok('保存 4 个变体 + 标签', count($savedV) === 4 && $savedV[0]['label'] === '红 / S' && (string) $savedV[0]['sku'] === 'RS' && (int) $savedV[0]['price_cents'] === 1100);
$vRedS = Shop::variantByOptions($siteId, (string) $vProd['id'], ['颜色' => '红', '尺码' => 'S']);
ok('按选项解析变体', $vRedS !== null && (string) $vRedS['sku'] === 'RS');
ok('未启用的变体不被解析', Shop::variantByOptions($siteId, (string) $vProd['id'], ['颜色' => '蓝', '尺码' => 'M']) === null);
ok('起价为最低变体价（含继承商品价）', str_contains(Shop::priceFromLabel($vProd), '10.00') && str_contains(Shop::priceFromLabel($vProd), '起'), Shop::priceFromLabel($vProd));
$vDetail = Shop::productDetailHtml(['id' => $siteId], (string) $vProd['slug']);
ok('详情页渲染选项下拉', str_contains($vDetail, 'name="option[颜色]"') && str_contains($vDetail, 'name="option[尺码]"'));
unset($_COOKIE['ac_shop_cart']);
$cV = Shop::add($siteId, (string) $vProd['id'], 2, (string) $vRedS['id']);
$line0 = $cV['lines'][0] ?? [];
ok('加购变体按变体价计价', (int) $cV['count'] === 2 && (int) ($line0['unit_price_cents'] ?? 0) === 1100 && (string) ($line0['variant_label'] ?? '') === '红 / S', json_encode($line0, JSON_UNESCAPED_UNICODE));
$cV2 = Shop::add($siteId, (string) $vProd['id'], 1, (string) $vRedS['id']);
ok('同变体加购合并数量', (int) $cV2['count'] === 3);
$cV3 = Shop::setQty($siteId, (string) $vProd['id'], 1, (string) $vRedS['id']);
ok('按变体改量', (int) $cV3['count'] === 1);
$vCartHtml = Shop::cartHtml(['id' => $siteId]);
ok('购物车显示变体标签', str_contains($vCartHtml, '红 / S'));
$ordV = Shop::checkout($siteId, ['name' => '变体买家', 'email' => 'variant-' . $stamp . '@example.test']);
ok('下单扣变体库存', (int) Shop::variant($siteId, (string) $vRedS['id'])['stock'] === 2, 'stock=' . (int) Shop::variant($siteId, (string) $vRedS['id'])['stock']);
$oItem = Db::one('SELECT * FROM shop_order_items WHERE order_id = ?', [(string) $ordV['id']]);
ok('订单行快照变体', (string) ($oItem['variant_id'] ?? '') === (string) $vRedS['id'] && (string) ($oItem['variant_label'] ?? '') === '红 / S', json_encode($oItem, JSON_UNESCAPED_UNICODE));
Shop::setOrderStatus($siteId, (string) $ordV['id'], 'cancelled');
ok('取消订单回补变体库存', (int) Shop::variant($siteId, (string) $vRedS['id'])['stock'] === 3);

// ------------------------------------------------------------ 商品类型/标签/品牌（S4）
$pMeta = Shop::create($siteId, [
    'name' => '元信息商品', 'price_cents' => '800', 'stock' => '5', 'enabled' => '1',
    'product_type' => '数码', 'tags' => '新品, 热卖, 新品', 'vendor' => '森田',
]);
ok('元信息落库 + 标签去重', (string) ($pMeta['product_type'] ?? '') === '数码' && (string) ($pMeta['vendor'] ?? '') === '森田'
    && Shop::tags($pMeta) === ['新品', '热卖'], json_encode(Shop::tags($pMeta), JSON_UNESCAPED_UNICODE));
$pMeta2 = Shop::update($siteId, (string) $pMeta['id'], ['tags' => ['清仓'], 'vendor' => '森田2', 'product_type' => '服饰']);
ok('update 元信息', Shop::tags($pMeta2) === ['清仓'] && (string) $pMeta2['vendor'] === '森田2' && (string) $pMeta2['product_type'] === '服饰');
ok('按标签过滤', count(Shop::list($siteId, false, false, '', ['tag' => '清仓'])) === 1);
ok('按品牌过滤', count(Shop::list($siteId, false, false, '', ['vendor' => '森田2'])) === 1);
ok('按类型过滤', count(Shop::list($siteId, false, false, '', ['type' => '服饰'])) === 1);
ok('按关键词过滤', count(Shop::list($siteId, false, false, '', ['q' => '元信息'])) === 1);
$metaListHtml = Shop::productsListHtml(['id' => $siteId], ['tag' => '清仓']);
ok('列表按标签过滤渲染', str_contains($metaListHtml, '元信息商品') && str_contains($metaListHtml, '森田2'));
$metaDetail = Shop::productDetailHtml(['id' => $siteId], (string) $pMeta['slug']);
ok('详情页显示品牌/类型/标签', str_contains($metaDetail, '森田2') && str_contains($metaDetail, '服饰') && str_contains($metaDetail, '#清仓'));

// ------------------------------------------------------------ 搜索/筛选/排序（S5）
$sLow = Shop::create($siteId, ['name' => '排序商品 低', 'price_cents' => '300', 'stock' => '5', 'enabled' => '1']);
$sHigh = Shop::create($siteId, ['name' => '排序商品 高', 'price_cents' => '900', 'stock' => '5', 'enabled' => '1']);
$asc = Shop::list($siteId, false, true, '', ['q' => '排序商品', 'sort' => 'price_asc']);
ok('价格升序排序', count($asc) === 2 && (string) $asc[0]['id'] === (string) $sLow['id'] && (string) $asc[1]['id'] === (string) $sHigh['id']);
$desc = Shop::list($siteId, false, true, '', ['q' => '排序商品', 'sort' => 'price_desc']);
ok('价格降序排序', count($desc) === 2 && (string) $desc[0]['id'] === (string) $sHigh['id']);
$range = Shop::list($siteId, false, true, '', ['q' => '排序商品', 'min_price_cents' => 500, 'max_price_cents' => 1000]);
ok('价格区间过滤', count($range) === 1 && (string) $range[0]['id'] === (string) $sHigh['id']);
$sortHtml = Shop::productsListHtml(['id' => $siteId], ['controls' => 1, 'q' => '排序商品', 'sort' => 'price_desc']);
ok('列表页渲染搜索/排序控件', str_contains($sortHtml, 'name="q"') && str_contains($sortHtml, 'name="sort"') && str_contains($sortHtml, 'name="min"'));
ok('列表按价格降序渲染', str_contains($sortHtml, '排序商品 高') && str_contains($sortHtml, '排序商品 低') && strpos($sortHtml, '排序商品 高') < strpos($sortHtml, '排序商品 低'));
$yuanRange = Shop::productsListHtml(['id' => $siteId], ['q' => '排序商品', 'min' => '5', 'max' => '10']);
ok('模板参数按元过滤价格区间', str_contains($yuanRange, '排序商品 高') && !str_contains($yuanRange, '排序商品 低'));

// ------------------------------------------------------------ 税费（S6）
Shop::setSetting($siteId, 'tax_enabled', '1');
Shop::setSetting($siteId, 'tax_rate', '13');
Shop::setSetting($siteId, 'tax_inclusive', '0');
ok('不含税：100 元 × 13% = 13 元', Shop::taxCents($siteId, 10000) === 1300);
Shop::setSetting($siteId, 'tax_inclusive', '1');
ok('含税：113 元含 13% = 13 元', Shop::taxCents($siteId, 11300) === 1300);
Shop::setSetting($siteId, 'tax_inclusive', '0');
Shop::setSetting($siteId, 'tax_enabled', '0');
ok('未启用税时税额 0', Shop::taxCents($siteId, 10000) === 0);
Shop::setSetting($siteId, 'tax_enabled', '1');
Shop::setSetting($siteId, 'tax_rate', '10');
Shop::setSetting($siteId, 'shipping_mode', 'flat');
Shop::setSetting($siteId, 'shipping_flat_cents', '500');
$pTax = Shop::create($siteId, ['name' => '税测商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pTax['id'], 2);
$ordTax = Shop::checkout($siteId, ['name' => '税买家', 'email' => 'tax-' . $stamp . '@example.test']);
ok('订单税额落库 + 合计含税', (int) $ordTax['tax_cents'] === 200 && (int) $ordTax['total_cents'] === 2700, json_encode(['tax' => $ordTax['tax_cents'], 'total' => $ordTax['total_cents']]));
$placed = Shop::orderPlacedHtml(['id' => $siteId], $ordTax);
ok('下单成功页显示税费', str_contains($placed, '其中税费'));
$pTax2 = Shop::create($siteId, ['name' => '税测商品2', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pTax2['id'], 1);
$ckHtml = Shop::checkoutHtml(['id' => $siteId]);
ok('结算页显示税费行', str_contains($ckHtml, '税费') && str_contains($ckHtml, '1.00'));
Shop::setSetting($siteId, 'tax_enabled', '0');
Shop::setSetting($siteId, 'tax_rate', '0');
Shop::setSetting($siteId, 'tax_inclusive', '0');
Shop::setSetting($siteId, 'shipping_flat_cents', '0');
Shop::clear($siteId);
$r = $mkPost('/admin/s/' . $slug . '/shop/settings', [
    'enabled' => '1', 'currency' => 'CNY', 'shipping_mode' => 'flat',
    'tax_enabled' => '1', 'tax_rate' => '7', 'tax_inclusive' => '1',
]);
$stTax = Shop::settings($siteId);
ok('后台保存税费设置', $r['status'] === 303 && $stTax['tax_enabled'] === '1' && (float) $stTax['tax_rate'] === 7.0 && $stTax['tax_inclusive'] === '1', json_encode($stTax, JSON_UNESCAPED_UNICODE));
Shop::setSetting($siteId, 'tax_enabled', '0');
Shop::setSetting($siteId, 'tax_rate', '0');
Shop::setSetting($siteId, 'tax_inclusive', '0');

// ------------------------------------------------------------ 运费分区 / 按重量（S7）
Shop::setSetting($siteId, 'shipping_mode', 'flat');
Shop::setSetting($siteId, 'shipping_flat_cents', '500');
Shop::setSetting($siteId, 'shipping_weight_per_kg_cents', '1000');
Shop::setSetting($siteId, 'shipping_mode', 'weight');
ok('按重量计费（全局）', Shop::shippingCents($siteId, 1000, 1, 1500) === 1500 && Shop::shippingCents($siteId, 1000, 1, 0) === 500);
Shop::setSetting($siteId, 'shipping_mode', 'flat');
$zoneA = Shop::createShippingZone($siteId, ['name' => '江浙沪', 'cities' => '浙江,上海', 'mode' => 'flat', 'flat_cents' => '800', 'enabled' => '1']);
$zoneDefault = Shop::createShippingZone($siteId, ['name' => '默认区', 'cities' => '', 'mode' => 'flat', 'flat_cents' => '1200', 'enabled' => '1']);
ok('分区按城市匹配 + 默认区回落', Shop::shippingCents($siteId, 1000, 1, 0, '浙江杭州') === 800 && Shop::shippingCents($siteId, 1000, 1, 0, '北京') === 1200);
$zoneW = Shop::createShippingZone($siteId, ['name' => '按重区', 'cities' => '深圳', 'mode' => 'weight', 'per_kg_cents' => '2000', 'enabled' => '1']);
ok('分区按重量计费', Shop::shippingCents($siteId, 1000, 1, 2500, '深圳') === 5000);
$pHeavy = Shop::create($siteId, ['name' => '重物', 'price_cents' => '1000', 'stock' => '5', 'weight_g' => '1500', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pHeavy['id'], 1);
$ordHeavy = Shop::checkout($siteId, ['name' => '重物买家', 'email' => 'heavy-' . $stamp . '@example.test', 'city' => '深圳']);
ok('下单按分区+重量计运费', (int) $ordHeavy['shipping_cents'] === 3000, 'shipping=' . (int) $ordHeavy['shipping_cents']);
Shop::deleteShippingZone($siteId, (string) $zoneA['id']);
Shop::deleteShippingZone($siteId, (string) $zoneDefault['id']);
Shop::deleteShippingZone($siteId, (string) $zoneW['id']);
Shop::setSetting($siteId, 'shipping_mode', 'flat');
Shop::setSetting($siteId, 'shipping_flat_cents', '0');
Shop::setSetting($siteId, 'shipping_weight_per_kg_cents', '0');

// ------------------------------------------------------------ 游客订单查询（S8）
$ordLookup = Shop::order($siteId, (string) $ordTax['id']);
$foundOrd = Shop::orderLookup($siteId, (string) $ordLookup['order_no'], (string) $ordLookup['buyer_email']);
ok('订单查询：订单号+邮箱匹配', $foundOrd !== null && (string) $foundOrd['order_no'] === (string) $ordLookup['order_no']);
ok('订单查询：邮箱不匹配返回 null', Shop::orderLookup($siteId, (string) $ordLookup['order_no'], 'wrong@example.test') === null);
ok('订单查询：订单号不存在返回 null', Shop::orderLookup($siteId, 'SO999999', (string) $ordLookup['buyer_email']) === null);
$lookupHtml = Shop::orderLookupHtml(['id' => $siteId], $ordLookup);
ok('查询结果页渲染状态/商品/合计', str_contains($lookupHtml, (string) $ordLookup['order_no']) && str_contains($lookupHtml, '待付款') && str_contains($lookupHtml, '税测商品') && str_contains($lookupHtml, '合计'));
$lookupForm = Shop::orderLookupFormHtml(['id' => $siteId]);
ok('查询表单渲染', str_contains($lookupForm, 'name="order_no"') && str_contains($lookupForm, 'name="email"'));
ok('下单成功页含查询链接', str_contains(Shop::orderPlacedHtml(['id' => $siteId], $ordLookup), '/order-lookup?order=' . $ordLookup['order_no']));
$lkGet = http2('GET', $base . '/order-lookup', array_merge($host, ['Host: ' . $domain]));
ok('前台 /order-lookup 200 且含表单', $lkGet['status'] === 200 && str_contains($lkGet['body'], 'name="order_no"'));
$lkPost = http2('POST', $base . '/order-lookup', array_merge($host, ['Host: ' . $domain]), http_build_query(['order_no' => (string) $ordLookup['order_no'], 'email' => (string) $ordLookup['buyer_email']]));
ok('前台订单查询 POST 命中', $lkPost['status'] === 200 && str_contains($lkPost['body'], (string) $ordLookup['order_no']));
$lkBad = http2('POST', $base . '/order-lookup', array_merge($host, ['Host: ' . $domain]), http_build_query(['order_no' => (string) $ordLookup['order_no'], 'email' => 'bad@example.test']));
ok('前台订单查询不匹配提示', $lkBad['status'] === 200 && str_contains($lkBad['body'], '订单号或邮箱不匹配'));

// ------------------------------------------------------------ 支付网关（S9）
ok('内置网关注册（manual/cod + 在线 stripe/paypal 未配置时可用但不可用）', in_array('manual', array_keys(Shop::gateways('')), true) && in_array('cod', array_keys(Shop::gateways('')), true) && in_array('stripe', array_keys(Shop::gateways('')), true) && in_array('paypal', array_keys(Shop::gateways('')), true) && Shop::gateway($siteId, 'manual')->id() === 'manual');
// 在线网关凭据门控：未配置时 available=false（不进站点网关列表）
ok('未配置 Stripe/PayPal 凭据时不可用（不进站点列表）', !in_array('stripe', array_keys(Shop::gateways($siteId)), true) && !in_array('paypal', array_keys(Shop::gateways($siteId)), true));
Shop::setSetting($siteId, 'stripe_secret_key', 'sk_test_abc123');
ok('配置 Stripe 密钥后可用', in_array('stripe', array_keys(Shop::gateways($siteId)), true));
Shop::setSetting($siteId, 'stripe_secret_key', '');
Shop::setSetting($siteId, 'paypal_client_id', 'Cxxx');
Shop::setSetting($siteId, 'paypal_client_secret', 'Exxxx');
ok('配置 PayPal 密钥后可用', in_array('paypal', array_keys(Shop::gateways($siteId)), true));
Shop::setSetting($siteId, 'paypal_client_id', '');
Shop::setSetting($siteId, 'paypal_client_secret', '');
Shop::setSetting($siteId, 'payment_gateway', 'nonexistent');
ok('非法网关回落 manual', Shop::currentGateway($siteId)->id() === 'manual');
Shop::setSetting($siteId, 'payment_gateway', 'cod');
$gwCod = Shop::currentGateway($siteId);
ok('currentGateway 按设置', $gwCod->id() === 'cod' && str_contains($gwCod->name(), '货到付款'));
$pGw = Shop::create($siteId, ['name' => '网关商品', 'price_cents' => '500', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pGw['id'], 1);
$ordCod = Shop::checkout($siteId, ['name' => '网关买家', 'email' => 'gw-' . $stamp . '@example.test']);
$pjCod = json_decode((string) $ordCod['payment_json'], true) ?: [];
ok('COD 下单写入 payment_json', ($pjCod['gateway'] ?? '') === 'cod' && ($pjCod['gateway_name'] ?? '') === '货到付款' && ($pjCod['status'] ?? '') === 'pending', json_encode($pjCod, JSON_UNESCAPED_UNICODE));
ok('下单成功页显示网关提示', str_contains(Shop::orderPlacedHtml(['id' => $siteId], $ordCod), '货到付款'));
$pGw2 = Shop::create($siteId, ['name' => '网关商品2', 'price_cents' => '500', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pGw2['id'], 1);
ok('结算页显示支付方式', str_contains(Shop::checkoutHtml(['id' => $siteId]), '支付方式：货到付款'));
Shop::setSetting($siteId, 'payment_gateway', 'manual');
$r = $mkPost('/admin/s/' . $slug . '/shop/settings', ['enabled' => '1', 'currency' => 'CNY', 'shipping_mode' => 'flat', 'payment_gateway' => 'cod']);
ok('后台保存支付网关', Shop::settings($siteId)['payment_gateway'] === 'cod');
Shop::setSetting($siteId, 'payment_gateway', 'manual');
Shop::clear($siteId);

// ------------------------------------------------------------ 退款（S10）
$pRef = Shop::create($siteId, ['name' => '退款商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pRef['id'], 2);
$ordRef = Shop::checkout($siteId, ['name' => '退款买家', 'email' => 'refund-' . $stamp . '@example.test']);
$refErr = null;
try {
    Shop::createRefund($siteId, (string) $ordRef['id'], 100);
} catch (HttpError $e) {
    $refErr = $e;
}
ok('待付款订单不可退款', $refErr instanceof HttpError && $refErr->errorCode === 'SHOP_REFUND_STATUS_INVALID');
Shop::setOrderStatus($siteId, (string) $ordRef['id'], 'paid');
$stockBefore = (int) Shop::get($siteId, (string) $pRef['id'])['stock'];
$rf1 = Shop::createRefund($siteId, (string) $ordRef['id'], 500, '部分退款', true, 'admin@example.test');
$ordAfter1 = Shop::order($siteId, (string) $ordRef['id']);
ok('部分退款记录 + 累计 + 回补库存', (int) $rf1['amount_cents'] === 500 && (int) $ordAfter1['refunded_cents'] === 500
    && (string) $ordAfter1['status'] === 'paid' && (int) Shop::get($siteId, (string) $pRef['id'])['stock'] === $stockBefore + 2,
    json_encode(['refunded' => $ordAfter1['refunded_cents'], 'status' => $ordAfter1['status']]));
$rfOver = null;
try {
    Shop::createRefund($siteId, (string) $ordRef['id'], 99999);
} catch (HttpError $e) {
    $rfOver = $e;
}
ok('超额退款被拦', $rfOver instanceof HttpError && $rfOver->errorCode === 'SHOP_REFUND_AMOUNT_EXCEEDED');
$rf2 = Shop::createRefund($siteId, (string) $ordRef['id'], 1500, '全额退完');
$ordAfter2 = Shop::order($siteId, (string) $ordRef['id']);
ok('全额退完自动置 refunded', (int) $ordAfter2['refunded_cents'] === 2000 && (string) $ordAfter2['status'] === 'refunded');
ok('退款记录列表', count(Shop::refunds($siteId, (string) $ordRef['id'])) === 2);
// 后台退款
$pRef2 = Shop::create($siteId, ['name' => '退款商品2', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pRef2['id'], 1);
$ordRef2 = Shop::checkout($siteId, ['name' => '退款买家2', 'email' => 'refund2-' . $stamp . '@example.test']);
Shop::setOrderStatus($siteId, (string) $ordRef2['id'], 'paid');
$r = $mkPost('/admin/s/' . $slug . '/shop/orders/' . rawurlencode((string) $ordRef2['id']) . '/refund', ['amount_yuan' => '5', 'reason' => 'HTTP 退款', 'restock' => '1']);
$ordRef2b = Shop::order($siteId, (string) $ordRef2['id']);
ok('后台退款走 PRG 并累计', $r['status'] === 303 && (int) $ordRef2b['refunded_cents'] === 500 && count(Shop::refunds($siteId, (string) $ordRef2['id'])) === 1, 'status=' . $r['status']);
$orderEditHtml = http2('GET', $base . '/admin/s/' . $slug . '/shop/orders/' . rawurlencode((string) $ordRef2['id']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台订单页显示退款记录与剩余可退', str_contains($orderEditHtml['body'], 'HTTP 退款') && str_contains($orderEditHtml['body'], '剩余可退'));

// ------------------------------------------------------------ 优惠券扩展（S11）
$cpShip = Shop::createCoupon($siteId, ['code' => 'FREESHIP', 'type' => 'free_shipping', 'enabled' => '1']);
$cShip = Shop::create($siteId, ['name' => '免邮商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
Shop::setSetting($siteId, 'shipping_mode', 'flat');
Shop::setSetting($siteId, 'shipping_flat_cents', '800');
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $cShip['id'], 1);
$ordShip = Shop::checkout($siteId, ['name' => '免邮买家', 'email' => 'ship-' . $stamp . '@example.test', 'coupon' => 'FREESHIP']);
ok('免邮券免运费', (int) $ordShip['shipping_cents'] === 0 && (string) $ordShip['coupon_code'] === 'FREESHIP', json_encode(['ship' => $ordShip['shipping_cents'], 'coupon' => $ordShip['coupon_code']]));
$cpProd = Shop::createCoupon($siteId, ['code' => 'P10', 'type' => 'percent', 'value' => '10', 'applies_to' => 'product', 'applies_ids' => [(string) $cShip['id']], 'enabled' => '1']);
$cOther = Shop::create($siteId, ['name' => '其他商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $cShip['id'], 1);
Shop::add($siteId, (string) $cOther['id'], 1);
$ordProd = Shop::checkout($siteId, ['name' => '范围买家', 'email' => 'scope-' . $stamp . '@example.test', 'coupon' => 'P10']);
ok('按商品限定券只对范围内计价', (int) $ordProd['discount_cents'] === 100, 'discount=' . (int) $ordProd['discount_cents']);
$cCat = Shop::createCategory($siteId, ['name' => '券分类', 'slug' => 'cp-cat', 'enabled' => '1']);
$pCatItem = Shop::create($siteId, ['name' => '分类券商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1', 'category_id' => (string) $cCat['id']]);
$cpCat = Shop::createCoupon($siteId, ['code' => 'CAT20', 'type' => 'fixed', 'value' => '500', 'applies_to' => 'category', 'applies_ids' => [(string) $cCat['id']], 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pCatItem['id'], 1);
Shop::add($siteId, (string) $cOther['id'], 1);
$ordCat = Shop::checkout($siteId, ['name' => '分类券买家', 'email' => 'cat-' . $stamp . '@example.test', 'coupon' => 'CAT20']);
ok('按分类限定券只对分类内商品计价', (int) $ordCat['discount_cents'] === 500, 'discount=' . (int) $ordCat['discount_cents']);
$cpPer = Shop::createCoupon($siteId, ['code' => 'ONCE', 'type' => 'fixed', 'value' => '100', 'per_customer_limit' => '1', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $cOther['id'], 1);
$ordOnce = Shop::checkout($siteId, ['name' => '限次买家', 'email' => 'once-' . $stamp . '@example.test', 'coupon' => 'ONCE']);
ok('每客户限次首次可用', (int) $ordOnce['discount_cents'] === 100);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $cOther['id'], 1);
$onceErr = null;
try {
    Shop::checkout($siteId, ['name' => '限次买家', 'email' => 'once-' . $stamp . '@example.test', 'coupon' => 'ONCE']);
} catch (HttpError $e) {
    $onceErr = $e;
}
ok('每客户限次二次被拦', $onceErr instanceof HttpError && $onceErr->errorCode === 'SHOP_COUPON_INVALID');
$cpAuto = Shop::createCoupon($siteId, ['type' => 'percent', 'value' => '5', 'auto' => '1', 'enabled' => '1']);
ok('自动折扣生成内部码', str_starts_with((string) $cpAuto['code'], 'AUTO-') && (int) $cpAuto['auto'] === 1);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $cOther['id'], 1);
$ordAuto = Shop::checkout($siteId, ['name' => '自动买家', 'email' => 'auto-' . $stamp . '@example.test']);
ok('自动折扣无需券码生效', (int) $ordAuto['discount_cents'] === 50 && str_starts_with((string) $ordAuto['coupon_code'], 'AUTO-'), json_encode(['d' => $ordAuto['discount_cents'], 'c' => $ordAuto['coupon_code']]));
Shop::updateCoupon($siteId, (string) $cpAuto['id'], ['enabled' => false]);
Shop::setSetting($siteId, 'shipping_flat_cents', '0');

// ------------------------------------------------------------ 订单管理增强（S12）
$pNote = Shop::create($siteId, ['name' => '备注商品', 'price_cents' => '1000', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pNote['id'], 1);
$ordNote = Shop::checkout($siteId, ['name' => '备注买家', 'email' => 'note-' . $stamp . '@example.test']);
$nt = Shop::addOrderNote($siteId, (string) $ordNote['id'], '已电话确认', 'admin@example.test');
ok('添加订单备注', (string) $nt['note'] === '已电话确认' && (string) $nt['created_by'] === 'admin@example.test');
ok('订单备注列表', count(Shop::orderNotes($siteId, (string) $ordNote['id'])) === 1);
$noteErr = null;
try {
    Shop::addOrderNote($siteId, (string) $ordNote['id'], '   ');
} catch (HttpError $e) {
    $noteErr = $e;
}
ok('空备注被拦', $noteErr instanceof HttpError && $noteErr->errorCode === 'SHOP_NOTE_EMPTY');
$updShip = Shop::updateOrderShipping($siteId, (string) $ordNote['id'], ['buyer_name' => '改后收货人', 'ship_city' => '杭州']);
ok('修改订单收件信息', (string) $updShip['buyer_name'] === '改后收货人' && (string) $updShip['ship_city'] === '杭州');
$pgOrders = Shop::ordersPage($siteId, '', '改后收货人', 1, 20);
ok('订单搜索命中', $pgOrders['total'] >= 1 && (string) ($pgOrders['items'][0]['id'] ?? '') === (string) $ordNote['id'], json_encode(['total' => $pgOrders['total']]));
$pgStatus = Shop::ordersPage($siteId, 'cancelled', '', 1, 20);
ok('订单状态筛选', $pgStatus['total'] >= 1 && count(array_filter($pgStatus['items'], static fn($o) => (string) $o['status'] !== 'cancelled')) === 0);
$r = $mkPost('/admin/s/' . $slug . '/shop/orders/' . rawurlencode((string) $ordNote['id']) . '/note', ['note' => 'HTTP 备注']);
ok('后台添加备注走 PRG', $r['status'] === 303 && count(Shop::orderNotes($siteId, (string) $ordNote['id'])) === 2);
$r = $mkPost('/admin/s/' . $slug . '/shop/orders/' . rawurlencode((string) $ordNote['id']) . '/shipping', ['buyer_name' => 'HTTP 收货人', 'buyer_email' => 'http@example.test', 'buyer_phone' => '13800000000', 'ship_city' => '上海', 'ship_postcode' => '200000', 'ship_address' => '某路 1 号', 'ship_note' => '']);
$ordShip2 = Shop::order($siteId, (string) $ordNote['id']);
ok('后台保存收件信息', (string) $ordShip2['buyer_name'] === 'HTTP 收货人' && (string) $ordShip2['ship_city'] === '上海');
$inv = http2('GET', $base . '/admin/s/' . $slug . '/shop/orders/' . rawurlencode((string) $ordNote['id']) . '/invoice', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台发票页 200 含商品行与合计', $inv['status'] === 200 && str_contains($inv['body'], '备注商品') && str_contains($inv['body'], '合计') && str_contains($inv['body'], (string) $ordNote['order_no']));
$ordListPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/orders?q=' . rawurlencode((string) $ordNote['order_no']), array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台订单列表搜索', $ordListPage['status'] === 200 && str_contains($ordListPage['body'], (string) $ordNote['order_no']));

// ------------------------------------------------------------ 库存增强（S13）
$pLow = Shop::create($siteId, ['name' => '低库存商品', 'price_cents' => '1000', 'stock' => '2', 'enabled' => '1', 'low_stock_threshold' => '5']);
ok('低库存商品被识别', count(array_filter(Shop::lowStockProducts($siteId), static fn($p) => (string) $p['id'] === (string) $pLow['id'])) === 1);
$adj = Shop::adjustStock($siteId, (string) $pLow['id'], 10, '采购入库', 'admin@example.test');
ok('调整库存写流水', (int) Shop::get($siteId, (string) $pLow['id'])['stock'] === 12 && (int) $adj['stock_after'] === 12 && (string) $adj['log']['reason'] === '采购入库');
ok('库存流水列表', count(Shop::inventoryLogs($siteId, (string) $pLow['id'])) === 1);
$adjErr = null;
try {
    Shop::adjustStock($siteId, (string) $pLow['id'], 0);
} catch (HttpError $e) {
    $adjErr = $e;
}
ok('库存变动量 0 被拦', $adjErr instanceof HttpError && $adjErr->errorCode === 'SHOP_STOCK_DELTA_INVALID');
$pBack = Shop::create($siteId, ['name' => '缺货可订', 'price_cents' => '500', 'stock' => '0', 'enabled' => '1', 'allow_backorder' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pBack['id'], 3);
$ordBack = Shop::checkout($siteId, ['name' => '缺货买家', 'email' => 'back-' . $stamp . '@example.test']);
ok('backorder 允许缺货下单且库存变负', (int) Shop::get($siteId, (string) $pBack['id'])['stock'] === -3, 'stock=' . (int) Shop::get($siteId, (string) $pBack['id'])['stock']);
$pLow2 = Shop::create($siteId, ['name' => 'HTTP 低库存', 'price_cents' => '100', 'stock' => '1', 'enabled' => '1', 'low_stock_threshold' => '3']);
$r = $mkPost('/admin/s/' . $slug . '/shop/products/' . rawurlencode((string) $pLow2['id']) . '/stock', ['delta' => '4', 'reason' => 'HTTP 入库']);
ok('后台库存调整走 PRG', $r['status'] === 303 && (int) Shop::get($siteId, (string) $pLow2['id'])['stock'] === 5, 'status=' . $r['status']);
$prodListLow = http2('GET', $base . '/admin/s/' . $slug . '/shop/products', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台商品列表显示低库存标记', str_contains($prodListLow['body'], '低库存'));

// ------------------------------------------------------------ 商品 SEO（S14）
$pSeo = Shop::create($siteId, ['name' => 'SEO 商品', 'price_cents' => '1234', 'sku' => 'SEO-1', 'stock' => '5', 'enabled' => '1', 'meta_title' => '自定义 SEO 标题', 'meta_description' => '自定义 SEO 描述']);
$metaSeo = Shop::productMeta($pSeo);
ok('商品 SEO 元数据', $metaSeo['title'] === '自定义 SEO 标题' && $metaSeo['description'] === '自定义 SEO 描述' && str_contains($metaSeo['canonical'], '/shop/') && ($metaSeo['jsonld']['@type'] ?? '') === 'Product');
ok('JSON-LD 含价格/货币/库存', ($metaSeo['jsonld']['offers']['price'] ?? '') === '12.34' && ($metaSeo['jsonld']['offers']['priceCurrency'] ?? '') === 'CNY' && ($metaSeo['jsonld']['offers']['availability'] ?? '') === 'https://schema.org/InStock');
$seoHead = Shop::metaHeadHtml($metaSeo);
ok('SEO head 渲染', str_contains($seoHead, 'name="description"') && str_contains($seoHead, 'rel="canonical"') && str_contains($seoHead, 'application/ld+json'));
$pSeo2 = Shop::create($siteId, ['name' => 'SEO 回落商品', 'price_cents' => '100', 'summary' => '摘要文本', 'stock' => '0', 'enabled' => '1']);
$metaSeo2 = Shop::productMeta($pSeo2);
ok('SEO 回落商品名/摘要 + OutOfStock', $metaSeo2['title'] === 'SEO 回落商品' && $metaSeo2['description'] === '摘要文本' && ($metaSeo2['jsonld']['offers']['availability'] ?? '') === 'https://schema.org/OutOfStock');
$seoDetail = http2('GET', $base . '/shop/' . rawurlencode((string) $pSeo['slug']), $host);
ok('商品详情页输出 SEO head', $seoDetail['status'] === 200 && str_contains($seoDetail['body'], '自定义 SEO 标题') && str_contains($seoDetail['body'], 'application/ld+json') && str_contains($seoDetail['body'], 'rel="canonical"'));

// ------------------------------------------------------------ 相关推荐（S16）
$cRel = Shop::createCategory($siteId, ['name' => '推荐分类', 'slug' => 'rel-cat', 'enabled' => '1']);
$pRelA = Shop::create($siteId, ['name' => '推荐 A', 'price_cents' => '100', 'stock' => '5', 'enabled' => '1', 'category_id' => (string) $cRel['id']]);
$pRelB = Shop::create($siteId, ['name' => '推荐 B', 'price_cents' => '200', 'stock' => '5', 'enabled' => '1', 'category_id' => (string) $cRel['id']]);
$pRelC = Shop::create($siteId, ['name' => '推荐 C', 'price_cents' => '300', 'stock' => '5', 'enabled' => '1', 'category_id' => (string) $cRel['id']]);
$pRelMain = Shop::create($siteId, ['name' => '推荐主商品', 'price_cents' => '400', 'stock' => '5', 'enabled' => '1', 'category_id' => (string) $cRel['id'], 'related' => [(string) $pRelC['id']]]);
$rel = Shop::related($siteId, $pRelMain, 2);
ok('相关推荐手动优先', count($rel) === 2 && (string) $rel[0]['id'] === (string) $pRelC['id'], json_encode(array_map(static fn($x) => $x['name'], $rel)));
ok('相关推荐同分类补足且不含自身', count($rel) === 2 && (string) $rel[1]['id'] !== (string) $pRelMain['id']);
$relHtml = Shop::relatedHtml(['id' => $siteId], (string) $pRelMain['slug'], ['list' => 2]);
ok('相关推荐区块渲染', str_contains($relHtml, '相关推荐') && str_contains($relHtml, '推荐 C'));
$relDetail = Shop::productDetailHtml(['id' => $siteId], (string) $pRelMain['slug']);
ok('详情页含相关推荐区块', str_contains($relDetail, 'shop-related'));
$relTag = TemplateTags::expand('[[shop:related product=' . $pRelMain['slug'] . ']]', $siteRow);
ok('模板标签 [[shop:related]]', str_contains($relTag, '相关推荐'));

// ------------------------------------------------------------ 销售报表（S18）
$pRep = Shop::create($siteId, ['name' => '报表商品', 'price_cents' => '1000', 'stock' => '10', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $pRep['id'], 2);
$repOrder = Shop::checkout($siteId, ['name' => '报表买家', 'email' => 'rep-' . $stamp . '@example.test']);
ok('报表下单成功', (string) ($repOrder['id'] ?? '') !== '');
Shop::setOrderStatus($siteId, (string) $repOrder['id'], 'paid');
$report = Shop::salesReport($siteId, '30d', 'day');
ok('salesReport KPI（订单数/销售额）', (int) $report['kpi']['orders'] >= 1 && (int) $report['kpi']['revenue_cents'] >= 2000, json_encode($report['kpi']));
ok('salesReport 状态拆分含 paid', isset($report['status_breakdown']['paid']) && (int) $report['status_breakdown']['paid'] >= 1, json_encode($report['status_breakdown']));
ok('salesReport 商品排行含报表商品', (bool) array_filter($report['top_products'], static fn(array $p): bool => (string) $p['product_id'] === (string) $pRep['id']), json_encode(array_column($report['top_products'], 'name')));
ok('salesReport 趋势为数组', is_array($report['trend']));
$csvRows = Shop::salesReportCsv($siteId, '30d');
ok('salesReportCsv 含表头与汇总/明细', count($csvRows) >= 3 && $csvRows[0][0] === '销售报表' && in_array('订单明细', array_map(static fn(array $r): string => (string) $r[0], $csvRows), true));
$repPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/report', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台销售报表页渲染', $repPage['status'] === 200 && str_contains($repPage['body'], '销售报表') && str_contains($repPage['body'], '商品排行'));
$csvPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/report/export.csv', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('销售报表 CSV 导出', $csvPage['status'] === 200 && str_contains($csvPage['body'], '销售报表') && str_contains($csvPage['body'], '订单明细'));

// ------------------------------------------------------------ 批量导入导出 CSV（S19）
$exp = Shop::exportProductsCsv($siteId);
$expBody = str_contains($exp[0][0] ?? '', 'slug') && count($exp) > 1;
ok('商品导出 CSV 含表头与数据行', $expBody && in_array('sku-a', $exp[1] ?? [], true) === false && count(Shop::PRODUCT_CSV_COLUMNS) === 17 && in_array('translations', $exp[0], true), 'cols=' . count(Shop::PRODUCT_CSV_COLUMNS));
ok('商品导出 CSV 价格为元（分/100）', (bool) array_filter(array_column($exp, 3), static fn($v) => is_numeric($v) && strlen((string) $v) > 0), 'price=' . (string) ($exp[1][3] ?? ''));
$imp = Shop::importProductsCsv($siteId, [
    ['slug' => 'import-x', 'name' => '导入商品 X', 'price_yuan' => '12.5', 'sku' => 'imp-x', 'stock' => '7', 'enabled' => '1'],
    ['slug' => 'sku-a', 'name' => '测试商品 A', 'price_yuan' => '19.99', 'sku' => 'sku-a', 'enabled' => '1'],
    ['slug' => '', 'name' => '', 'price_yuan' => '0', 'enabled' => '1'],
]);
ok('CSV 导入：新建 + 更新 + 跳过', $imp['created'] === 1 && $imp['updated'] === 1 && $imp['skipped'] === 1, json_encode($imp));
$importedRow = Db::one("SELECT * FROM shop_products WHERE site_id = ? AND sku = 'IMP-X'", [$siteId]);
ok('CSV 导入新建商品落库（价格 12.5 元=1250 分、库存 7）', $importedRow !== null && (int) $importedRow['price_cents'] === 1250 && (int) $importedRow['stock'] === 7, json_encode(['price' => $importedRow['price_cents'] ?? null, 'stock' => $importedRow['stock'] ?? null]));
$prodExport = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/export.csv', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台商品导出 CSV', $prodExport['status'] === 200 && str_contains($prodExport['body'], 'slug') && str_contains($prodExport['body'], 'price_yuan'));
$tplExport = http2('GET', $base . '/admin/s/' . $slug . '/shop/products/template.csv', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('CSV 模板仅表头', $tplExport['status'] === 200 && str_contains($tplExport['body'], 'slug') && substr_count($tplExport['body'], "\n") <= 2);
$ordExport = http2('GET', $base . '/admin/s/' . $slug . '/shop/orders/export.csv', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台订单导出 CSV', $ordExport['status'] === 200 && str_contains($ordExport['body'], 'order_no') && str_contains($ordExport['body'], 'total_yuan'));

// ------------------------------------------------------------ 多币种/市场（S21）
Shop::setSetting($siteId, 'currency', 'USD');
Shop::setSetting($siteId, 'market_currencies', json_encode(['EUR', 'USD']));
Shop::setSetting($siteId, 'fx_rates', json_encode(['EUR' => 0.9, 'CNY' => 7.1]));
$mk = Shop::marketCurrencies($siteId);
ok('marketCurrencies 含主币 + 市场外币', in_array('USD', $mk, true) && in_array('EUR', $mk, true) && in_array('CNY', $mk, true), json_encode($mk));
ok('fxRate 取汇率', Shop::fxRate($siteId, 'EUR') === 0.9 && Shop::fxRate($siteId, 'USD') === 1.0, 'eur=' . Shop::fxRate($siteId, 'EUR'));
ok('convertCents 主币→外币（100 USD × 0.9 = 90 EUR）', Shop::convertCents($siteId, 10000, 'USD', 'EUR') === 9000, (string) Shop::convertCents($siteId, 10000, 'USD', 'EUR'));
ok('convertCents 外币→主币（100 EUR ÷ 0.9 ≈ 111.11 USD）', Shop::convertCents($siteId, 10000, 'EUR', 'USD') === 11111, (string) Shop::convertCents($siteId, 10000, 'EUR', 'USD'));
ok('convertCents 无汇率不换算（JPY→USD 原样）', Shop::convertCents($siteId, 10000, 'JPY', 'USD') === 10000, (string) Shop::convertCents($siteId, 10000, 'JPY', 'USD'));
$rep2 = Shop::salesReport($siteId, '30d', 'day');
ok('销售报表 currency 取站点主币', ($rep2['currency'] ?? '') === 'USD', (string) ($rep2['currency'] ?? ''));
$settingsPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/settings', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台商城设置页含市场货币与汇率', $settingsPage['status'] === 200 && str_contains($settingsPage['body'], '市场货币') && str_contains($settingsPage['body'], '汇率'));
$saveSet = $mkPost('/admin/s/' . $slug . '/shop/settings', [
    'enabled' => '1', 'currency' => 'USD', 'market_currencies' => 'EUR,CNY', 'fx_EUR' => '0.85', 'fx_CNY' => '7.0',
    'notify_on_order' => '1', 'shipping_mode' => 'flat',
]);
ok('保存商城设置（含市场货币+汇率）走 PRG', $saveSet['status'] === 303);
ok('market_currencies 已持久化', json_decode(Shop::settings($siteId)['market_currencies'], true) === ['EUR', 'CNY'], Shop::settings($siteId)['market_currencies']);
ok('fx_rates 已持久化', (json_decode(Shop::settings($siteId)['fx_rates'], true) ?: [])['EUR'] === 0.85, Shop::settings($siteId)['fx_rates']);

// ------------------------------------------------------------ 商品多语言（S22）
$pI18n = Shop::create($siteId, ['name' => '默认语言商品', 'summary' => '默认摘要', 'price_cents' => '3000', 'sku' => 'i18n-1', 'stock' => '5', 'enabled' => '1', 'meta_title' => '默认SEO']);
$tr = Shop::saveTranslations($siteId, (string) $pI18n['id'], [
    'en' => ['name' => 'Default Product', 'summary' => 'Default summary', 'meta_title' => 'Default SEO'],
    'ja' => ['name' => 'デフォルト商品'],
]);
ok('saveTranslations 返回 2 语言', isset($tr['en']) && isset($tr['ja']) && ($tr['en']['name'] ?? '') === 'Default Product', json_encode(array_keys($tr)));
$locEn = Shop::localizedProduct($siteId, $pI18n, 'en');
ok('按语言取 name/summary/meta_title', ($locEn['name'] ?? '') === 'Default Product' && ($locEn['meta_title'] ?? '') === 'Default SEO' && ($locEn['display_locale'] ?? '') === 'en');
$locJa = Shop::localizedProduct($siteId, $pI18n, 'ja');
ok('日语版 name 命中、summary 回落基表', ($locJa['name'] ?? '') === 'デフォルト商品' && ($locJa['summary'] ?? '') === '默认摘要', json_encode([$locJa['name'], $locJa['summary']]));
$locMissing = Shop::localizedProduct($siteId, $pI18n, 'fr');
ok('无该语言版回退基表（不覆盖）', ($locMissing['name'] ?? '') === '默认语言商品');
$up = Shop::update($siteId, (string) $pI18n['id'], ['translations' => ['de' => ['name' => 'Produkt']]]);
ok('update 带 translations 落库', isset($up) && Shop::translations($siteId, (string) $pI18n['id'])['de']['name'] === 'Produkt');
$detailEn = Shop::productDetailHtml(['id' => $siteId], (string) $pI18n['slug'], ['locale' => 'en']);
ok('详情页按语言渲染 name', str_contains($detailEn, 'Default Product') && !str_contains($detailEn, '默认语言商品</h1>'));
$listEn = Shop::productsListHtml(['id' => $siteId, 'currency' => 'CNY'], ['list' => 8, 'locale' => 'en', 'q' => 'i18n-1']);
ok('列表按语言渲染 name', str_contains($listEn, 'Default Product'));
// 前台 /shop/{slug}?lang=en
$shopEn = http2('GET', $base . '/shop/' . rawurlencode((string) $pI18n['slug']) . '?lang=en', array_merge($host, ['Cookie: lang_pref=en']));
ok('前台商品页按 ?lang 渲染（en）', $shopEn['status'] === 200 && str_contains($shopEn['body'], 'Default Product'));
// 出参 translations 可读（MCP shapeShopProduct 亦经 Shop::translations 带出）
$shaped = Shop::translations($siteId, (string) $pI18n['id']);
ok('出参 translations 可读', isset($shaped['en']) && isset($shaped['ja']) && isset($shaped['de']));

// ------------------------------------------------------------ 商城提醒开关持久化（S23/S24 补齐后台设置表单）
// 先重置两开关为默认，避免共享 DB 被前序运行污染
Shop::setSetting($siteId, 'abandoned_remind_enabled', '1');
Shop::setSetting($siteId, 'wishlist_price_drop_enabled', '1');
$sBefore = Shop::settings($siteId);
ok('商城设置含两个提醒开关（可置默认开）', $sBefore['abandoned_remind_enabled'] === '1' && $sBefore['wishlist_price_drop_enabled'] === '1', json_encode(array_intersect_key($sBefore, ['abandoned_remind_enabled' => 1, 'wishlist_price_drop_enabled' => 1])));
Shop::setSetting($siteId, 'abandoned_remind_enabled', '0');
Shop::setSetting($siteId, 'wishlist_price_drop_enabled', '0');
$sMid = Shop::settings($siteId);
ok('关闭两个提醒开关后落库', $sMid['abandoned_remind_enabled'] === '0' && $sMid['wishlist_price_drop_enabled'] === '0', json_encode(array_intersect_key($sMid, ['abandoned_remind_enabled' => 1, 'wishlist_price_drop_enabled' => 1])));
Shop::setSetting($siteId, 'abandoned_remind_enabled', '1');
Shop::setSetting($siteId, 'wishlist_price_drop_enabled', '1');
$setPage = http2('GET', $base . '/admin/s/' . $slug . '/shop/settings', array_merge($host, [$cookie, 'Host: ' . $domain]));
ok('后台商城设置页渲染两个提醒开关', $setPage['status'] === 200 && str_contains($setPage['body'], 'abandoned_remind_enabled') && str_contains($setPage['body'], 'wishlist_price_drop_enabled'));
// 保存路径：POST 表单带两开关应回写
$savedSet = $mkPost('/admin/s/' . $slug . '/shop/settings', [
    'enabled' => '1', 'currency' => 'USD', 'shipping_mode' => 'flat',
    'notify_on_order' => '1', 'shop_email_enabled' => '1',
    'abandoned_remind_enabled' => '0', 'wishlist_price_drop_enabled' => '0',
]);
ok('保存商城设置（含两个提醒开关）走 PRG', $savedSet['status'] === 303, 'status=' . $savedSet['status']);
$sAfter = Shop::settings($siteId);
ok('两个提醒开关经后台表单落库', $sAfter['abandoned_remind_enabled'] === '0' && $sAfter['wishlist_price_drop_enabled'] === '0', json_encode(array_intersect_key($sAfter, ['abandoned_remind_enabled' => 1, 'wishlist_price_drop_enabled' => 1])));
Shop::setSetting($siteId, 'abandoned_remind_enabled', '1');
Shop::setSetting($siteId, 'wishlist_price_drop_enabled', '1');

// ------------------------------------------------------------ 汇总
fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ! {$f}\n");
    }
    exit(1);
}
exit(0);

<?php
/**
 * 模板标签（template-tags）回归测试：php tests/template_tags_test.php [base_url]
 *
 * 覆盖：
 *   1) 模板 body 字段能落库、能读回，超长被截断
 *   2) 取值类标签：field / site / token / term 上下文回退
 *   3) when="条件" 就地判断；机器判定字段被拒后按不成立处理
 *   4) variant=ref 用 target='tag' 的分身覆盖 attrs / text / html
 *   5) 模板源输出净化：script、事件属性、javascript: 一律被清
 *   6) 未识别标签原样保留，不 500
 *   7) 后台模板编辑页出现骨架编辑区与标签 picker
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
require $root . '/app/Shortcodes.php';
require $root . '/app/Render.php';
require $root . '/app/Blocks.php';
require $root . '/app/Templates.php';
require $root . '/app/TemplateTags.php';
require $root . '/app/Views.php';
require $root . '/app/Auth.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0;
$fail = 0;
$skip = 0;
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

function skip(string $name, string $why = ''): void
{
    global $skip;
    $skip++;
    fwrite(STDOUT, "SKIP  {$name}" . ($why !== '' ? '  ' . $why : '') . "\n");
}

function http2(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $ctxOpts = [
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
        $ctxOpts['http']['content'] = $body;
    }
    $res = @file_get_contents($url, false, stream_context_create($ctxOpts));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return ['status' => $status, 'body' => is_string($res) ? $res : ''];
}

/** 建一个干净站点，返回 [siteId, slug, siteRow] */
function makeSite(string $stamp): array
{
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'tags-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'tags tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
    $siteId = Str::ulid();
    $slug = 'tags-' . $stamp;
    Db::insert('sites', [
        'id' => $siteId,
        'owner_id' => $ownerId,
        'slug' => $slug,
        'name' => '模板标签回归站',
        'locale' => 'zh-CN',
        'status' => 'active',
        'quota_media_bytes' => 1048576,
        'rating' => Rating::GENERAL,
        'deployment_mode' => Deployment::SAAS_SHARED,
        'geo_mode' => GeoPolicy::OFF,
        'created_at' => Str::now(),
        'updated_at' => Str::now(),
    ]);
    $site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]) ?? ['id' => $siteId, 'name' => '模板标签回归站', 'slug' => $slug];

    Db::insert('site_members', [
        'site_id' => $siteId,
        'user_id' => $ownerId,
        'role' => 'owner',
        'created_at' => Str::now(),
    ]);

    $collectionId = Str::ulid();
    Db::insert('collections', [
        'id' => $collectionId,
        'site_id' => $siteId,
        'slug' => 'posts',
        'name' => '文章',
        'kind' => 'collection',
        'url_pattern' => '/{slug}',
        'sort' => 0,
        'created_at' => Str::now(),
    ]);
    foreach (['title' => '标题', 'body' => '正文', 'summary' => '摘要'] as $fSlug => $fLabel) {
        Db::insert('fields', [
            'id' => Str::ulid(),
            'collection_id' => $collectionId,
            'slug' => $fSlug,
            'label' => $fLabel,
            'type' => 'text',
            'required' => 0,
            'indexed' => 0,
            'options_json' => '{}',
            'sort' => 0,
        ]);
    }

    return [$siteId, $slug, $site];
}

/** 稳定条件上下文 */
function ctxOf(array $over = []): array
{
    return array_merge([
        'device' => 'desktop',
        'os' => 'windows',
        'os_version' => '11',
        'browser' => 'chrome',
        'language' => 'es-es',
        'country' => 'ES',
        'region' => '',
        'city' => '',
        'referer' => '',
        'utm_source' => '',
        'utm_medium' => '',
        'utm_campaign' => '',
        'hour' => 12,
        'weekday' => 3,
        'is_mobile' => false,
        'is_tablet' => false,
        'is_desktop' => true,
    ], $over);
}

$stamp = substr((string) time(), -6) . Str::rand(3);
[$siteId, $slug, $site] = makeSite($stamp);
$ctx = ctxOf();

// ------------------------------------------------------------ 1. 模板 body 落库
$bodySource = '<article class="tpl-x"><h1>[[field:title]]</h1><div class="prose">[[field:body]]</div></article>';
$tpl = Templates::create($siteId, '骨架模板', Templates::defaults(), '.tpl-x{padding:0}', $bodySource);
ok('模板可带 body 创建', (string) ($tpl['body'] ?? '') === $bodySource, 'body=' . (string) ($tpl['body'] ?? ''));
$again = Templates::find($siteId, (string) $tpl['id']);
ok('模板 body 能读回', is_array($again) && (string) $again['body'] === $bodySource, 'readback 不一致');
ok('模板 format 默认 html', is_array($again) && (string) ($again['format'] ?? '') === 'html', 'format=' . (string) ($again['format'] ?? ''));

$huge = str_repeat('<p>x</p>', 40000);
$capped = Templates::create($siteId, '超长模板', Templates::defaults(), '', $huge);
ok('超长 body 被截断到上限内', mb_strlen((string) $capped['body']) <= Templates::MAX_BODY, 'len=' . mb_strlen((string) $capped['body']));

$evil = '<div onclick="steal()"><script>alert(1)</script><p>ok</p><iframe src="//x"></iframe></div>';
$sane = Templates::create($siteId, '净化模板', Templates::defaults(), '', $evil);
$saneBody = (string) ($sane['body'] ?? '');
ok('模板 body 拒绝 script', !str_contains($saneBody, '<script'), 'body=' . $saneBody);
ok('模板 body 拒绝事件属性', !str_contains($saneBody, 'onclick'), 'body=' . $saneBody);
ok('模板 body 拒绝 iframe', !str_contains($saneBody, '<iframe'), 'body=' . $saneBody);

// ------------------------------------------------------------ 2. 取值类标签
$collection = Collections::get($siteId, 'posts');
$entry = Entries::create($siteId, $collection, [
    'title' => '钓鱼装备清单 <script>',
    'slug' => 'tags-' . $stamp,
    'body' => '海边三件套：竿、线轮、防晒。',
    'summary' => '一句话摘要',
], 'published');

$html = TemplateTags::renderBody('<h1>[[field:title]]</h1><p>[[field:excerpt limit=40]]</p>', $site, $ctx, $entry);
ok('field:title 展开标题并转义', str_contains($html, '钓鱼装备清单') && !str_contains($html, '<script'), 'html=' . $html);
ok('field:excerpt 输出摘要', str_contains($html, '一句话摘要'), 'html=' . $html);

$html = TemplateTags::renderBody('<div class="prose">[[field:body]]</div>', $site, $ctx, $entry);
ok('field:body 输出正文', str_contains($html, '海边三件套'), 'html=' . $html);

$html = TemplateTags::renderBody('[[field:title as="h2"]]', $site, $ctx, $entry);
ok('field:title as=h2 包标签', str_contains($html, '<h2>'), 'html=' . $html);

$html = TemplateTags::renderBody('[[site:name]]', $site, [], null);
ok('site:name 输出站点名', str_contains($html, '模板标签回归站'), 'html=' . $html);

$html = TemplateTags::renderBody('[[token:accent]]', $site, [], null, null, Templates::defaults());
ok('token 标签输出外观值', str_contains($html, (string) Templates::defaults()['accent']), 'html=' . $html);
ok('未知 token 输出空串', TemplateTags::renderBody('[[token:nope]]', $site, [], null) === '', 'not empty');

$term = ['name' => '分类：出海', 'description' => '归档描述', 'slug' => 'guides'];
$html = TemplateTags::renderBody('[[field:title]] / [[field:body]]', $site, [], null, $term);
ok('归档上下文 title 回退到分类名', str_contains($html, '分类：出海'), 'html=' . $html);
ok('归档上下文 body 回退到描述', str_contains($html, '归档描述'), 'html=' . $html);

// ------------------------------------------------------------ 3. when 条件
$html = TemplateTags::renderBody('[[field:title when="device=mobile"]]', $site, $ctx, $entry);
ok('when 不成立时不输出', trim($html) === '', 'html=' . $html);
$html = TemplateTags::renderBody('[[field:title when="device=desktop"]]', $site, $ctx, $entry);
ok('when 成立时正常输出', str_contains($html, '钓鱼装备清单'), 'html=' . $html);
$html = TemplateTags::renderBody('[[field:title when="language in es-es,en"]]', $site, $ctx, $entry);
ok('when 支持 in 列表', str_contains($html, '钓鱼装备清单'), 'html=' . $html);
$html = TemplateTags::renderBody('[[field:title when="is_bot=1"]]', $site, $ctx, $entry);
ok('when 用机器判定字段被拒且不输出', trim($html) === '', 'html=' . $html);

// ------------------------------------------------------------ 4. 标签分身
$variantId = Str::ulid();
Db::insert('variants', [
    'id' => $variantId,
    'site_id' => $siteId,
    'entry_id' => null,
    'collection_id' => null,
    'target' => 'tag',
    'target_ref' => 'hero-title-' . $stamp,
    'name' => '西语标题',
    'priority' => 10,
    'status' => 'active',
    'is_fallback' => 0,
    'conditions_json' => json_encode(['all' => [['field' => 'language', 'op' => 'eq', 'value' => 'es-es']]], JSON_UNESCAPED_UNICODE),
    'payload_json' => json_encode(['attrs' => ['as' => 'h2', 'class' => 'hero'], 'text' => 'Hola 钓友', 'html' => ''], JSON_UNESCAPED_UNICODE),
    'hit_count' => 0,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$tagRef = 'hero-title-' . $stamp;

$html = TemplateTags::renderBody('[[field:title variant=' . $tagRef . ']]', $site, $ctx, $entry);
ok('分身命中后 text 覆盖文字', str_contains($html, 'Hola 钓友'), 'html=' . $html);
ok('分身命中后 attrs 覆盖 as', str_contains($html, '<h2'), 'html=' . $html);
ok('分身命中后 class 生效', str_contains($html, 'class="hero"'), 'html=' . $html);

$html = TemplateTags::renderBody('[[field:title variant=' . $tagRef . ']]', $site, ctxOf(['language' => 'zh-cn']), $entry);
ok('条件不满足时回落原值', str_contains($html, '钓鱼装备清单'), 'html=' . $html);

$htmlRef = 'hero-html-' . $stamp;
Db::insert('variants', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'entry_id' => null,
    'collection_id' => null,
    'target' => 'tag',
    'target_ref' => $htmlRef,
    'name' => '整段替换分身',
    'priority' => 5,
    'status' => 'active',
    'is_fallback' => 0,
    'conditions_json' => json_encode(['all' => [['field' => 'language', 'op' => 'eq', 'value' => 'es-es']]], JSON_UNESCAPED_UNICODE),
    'payload_json' => json_encode(['html' => '<span class="hero">整段替换</span><script>x</script>'], JSON_UNESCAPED_UNICODE),
    'hit_count' => 0,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$html = TemplateTags::renderBody('[[field:title variant=' . $htmlRef . ']]', $site, $ctx, $entry);
ok('分身 html 整体替换输出', str_contains($html, '整段替换'), 'html=' . $html);
ok('分身 html 也被净化', !str_contains($html, '<script'), 'html=' . $html);

// ------------------------------------------------------------ 5. 未知标签与净化
$html = TemplateTags::renderBody('<p>[[nope:x]]</p>', $site, $ctx, $entry);
ok('未识别标签原样保留', str_contains($html, '[[nope:x]]'), 'html=' . $html);

$html = TemplateTags::renderBody('<div><script>alert(1)</script><a href="javascript:void(0)">x</a><p onclick="a()">y</p></div>', $site, $ctx, $entry);
ok('模板源拒绝 script', !str_contains($html, '<script'), 'html=' . $html);
ok('模板源拒绝 javascript: 链接', !str_contains($html, 'javascript:'), 'html=' . $html);
ok('模板源拒绝事件属性', !str_contains($html, 'onclick'), 'html=' . $html);

ok('空 body 输出空串', TemplateTags::renderBody('   ', $site, $ctx, $entry) === '', 'not empty');

// ------------------------------------------------------------ 6. 后台页面（需要服务在跑）
$probe = http2('GET', $base . '/healthz');
if ($probe['status'] !== 200) {
    skip('后台模板编辑页骨架编辑区', 'base_url 不可达，跳过 HTTP 用例');
    skip('后台模板列表来源标识', 'base_url 不可达，跳过 HTTP 用例');
} else {
    $ownerEmail = 'tags-' . $stamp . '@example.test';
    $user = Db::one('SELECT id FROM users WHERE email = ?', [$ownerEmail]);
    $session = Auth::startSession((string) ($user['id'] ?? ''));
    $host = ['Cookie: ac_session=' . $session];
    $page = http2('GET', $base . '/admin/s/' . $slug . '/templates/' . rawurlencode((string) $tpl['id']), $host);
    ok('后台模板编辑页可访问', $page['status'] === 200, 'status=' . $page['status']);
    ok('编辑页出现骨架编辑区', str_contains($page['body'], 'name="body"'), 'missing body textarea');
    ok('编辑页出现标签 picker', str_contains($page['body'], 'data-tag='), 'missing picker');
    $list = http2('GET', $base . '/admin/s/' . $slug . '/templates', $host);
    ok('模板列表页可访问', $list['status'] === 200, 'status=' . $list['status']);
    ok('模板列表标出「含页面骨架」', str_contains($list['body'], '含页面骨架'), 'missing badge');
}

$docs = http2('GET', $base . '/admin/s/' . $slug . '/docs', $host);
ok('文档页可访问', $docs['status'] === 200, 'status=' . $docs['status']);
ok('文档页有模板标签速查表', str_contains($docs['body'], '10. 模板标签'), 'missing docs section');
ok('速查表覆盖 variant 用法', str_contains($docs['body'], 'variant=hero-title'), 'missing variant row');

// ------------------------------------------------------------ 7. 标签分身后台页
$tagsPage = http2('GET', $base . '/admin/s/' . $slug . '/templates/tags', $host);
ok('标签分身页可访问', $tagsPage['status'] === 200, 'status=' . $tagsPage['status']);
ok('标签分身页有新建表单', str_contains($tagsPage['body'], '新建标签分身'), 'missing form');

$csrf = '';
if (preg_match('/name="_csrf" value="([^"]+)"/', (string) $tagsPage['body'], $cm)) {
    $csrf = $cm[1];
}
ok('能取到 csrf', $csrf !== '', 'no csrf token');

$ref2 = 'sidebar-' . $stamp;
$post = http_build_query([
    '_csrf' => $csrf,
    'back' => '/templates/tags',
    'target_ref' => $ref2,
    'name' => '侧栏西语版 ' . $stamp,
    'priority' => '10',
    'status' => 'active',
    'cond' => [['field' => 'language', 'op' => 'eq', 'value' => 'es-es']],
    'attrs_text' => "as=aside\nclass=side-es",
    'text' => 'Hola',
    'html' => '',
]);
$save = http2('POST', $base . '/admin/s/' . $slug . '/templates/tags/save', array_merge($host, [
    'Content-Type: application/x-www-form-urlencoded',
]), $post);
ok('创建标签分身不 500', $save['status'] < 400, 'status=' . $save['status']);

$created = Db::one(
    "SELECT * FROM variants WHERE site_id = ? AND target = 'tag' AND target_ref = ? AND deleted_at IS NULL",
    [$siteId, $ref2]
);
ok('标签分身已落库', $created !== null, 'not found');
$createdPayload = json_decode((string) ($created['payload_json'] ?? ''), true);
ok('属性覆盖被解析', (($createdPayload['attrs'] ?? [])['class'] ?? '') === 'side-es', 'payload=' . (string) ($created['payload_json'] ?? ''));
ok('文字覆盖被解析', (string) ($createdPayload['text'] ?? '') === 'Hola', 'payload=' . (string) ($created['payload_json'] ?? ''));
$createdConds = json_decode((string) ($created['conditions_json'] ?? ''), true);
ok('条件行被解析', (($createdConds['all'][0] ?? [])['field'] ?? '') === 'language', 'conds=' . (string) ($created['conditions_json'] ?? ''));
ok('新建分身状态生效', (string) ($created['status'] ?? '') === 'active', 'status=' . (string) ($created['status'] ?? ''));
$probeRows = Variants::forTag((string) $siteId, $ref2, $ctx, null);
ok('forTag 能命中新建分身', $probeRows !== [], 'rows=' . count($probeRows));

// 页面建好的分身，模板里真能吃到
$html = TemplateTags::renderBody(
    '<aside class="side"><h2>[[field:title variant=' . $ref2 . ']]</h2></aside>',
    $site,
    $ctx,
    $entry
);
ok('新建分身能改文字', str_contains($html, 'Hola'), 'html=' . $html);
ok('新建分身不会漏出原标题', !str_contains($html, '海边三件套'), 'html=' . $html);

$page2 = http2('GET', $base . '/admin/s/' . $slug . '/templates/tags', $host);
ok('列表能看到新分身', str_contains($page2['body'], 'Hola'), 'list missing');

$del = http2('POST', $base . '/admin/s/' . $slug . '/templates/tags/' . rawurlencode((string) $created['id']) . '/delete', array_merge($host, [
    'Content-Type: application/x-www-form-urlencoded',
]), http_build_query(['_csrf' => $csrf, 'back' => '/templates/tags']));
ok('删除标签分身不 500', $del['status'] < 400, 'status=' . $del['status']);
$gone = Db::one(
    "SELECT * FROM variants WHERE site_id = ? AND target = 'tag' AND target_ref = ? AND deleted_at IS NULL",
    [$siteId, $ref2]
);
ok('标签分身已下线', $gone === null, 'still there');

// ------------------------------------------------------------ 汇总
fwrite(STDOUT, "\n" . str_repeat('-', 46) . "\n");
if ($fail === 0) {
    fwrite(STDOUT, "TEMPLATE TAGS PASSED  pass={$pass} skip={$skip}\n");
    exit(0);
}
fwrite(STDOUT, "TEMPLATE TAGS FAILED  pass={$pass} fail={$fail} skip={$skip}\n");
foreach ($failures as $f) {
    fwrite(STDOUT, '  - ' . $f . "\n");
}
exit(1);

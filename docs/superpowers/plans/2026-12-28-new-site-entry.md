---
change: fix-new-site-entry
design-doc: docs/superpowers/specs/2026-12-28-new-site-entry-design.md
base-ref: be2dab57e1d91766a4aff1273c0c42d9137fe825
archived-with: 2026-12-28-fix-new-site-entry
---

# New Site Entry Fix Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 让已有站点的登录用户点击「＋ 新建站点」后能进入 `/onboarding` 建站表单并成功创建新站点，不再被 302 弹回第一个站点。

**Architecture:** 删除 `AuthPages::onboarding()` 里「已有站点即重定向回首个站点」的早退分支；视图增加可选的「返回后台」链接与适配文案；用 HTTP 集成测试钉住入口、创建第二站、空名拦截、未登录拦截与无站点用户五个场景。

**Tech Stack:** PHP 8.3（无框架，服务端渲染多页 CMS）、SQLite、PHP 内置服务器 HTTP 测试。

**Spec:** `docs/superpowers/specs/2026-12-28-new-site-entry-design.md`

## Global Constraints

- 保留路由 `/onboarding` 与 `POST /onboarding` 契约（`_csrf`、`site_name`、302 到 `/admin/s/<slug>`）。
- 不改数据库结构，不改 `Sites::create()`、`Membership::sitesOf()`。
- 视图与测试里的文案用中文；视图模板变量新增 `back: ?string`。
- VERSION 第三位小版本 +1 留给 verify 阶段，不在本计划内。
- 不做按任务的 git 操作；所有任务留在工作区，待全部通过且 Implementation Review Window 接受后再按 `impetus/reference/commit-convention.md` 处理最终 build commit（本 change `issue_id` 为 null，可留在工作区由用户处理）。

## Review Focus

- 已有站点用户 `GET /onboarding` 必须 200 渲染表单，而非 302 到 `/admin/s/<旧站>`。
- 未登录 `GET /onboarding` 仍 302 到登录页。
- 创建第二站后原站保留，新站出现在站点切换菜单。
- 站点名为空时 302 回 `/onboarding?err=...` 且不新建站点。
- 无站点用户页面不出现「返回后台」链接。

archived-with: 2026-12-28-fix-new-site-entry
---

### Task 1: 新增 onboarding 回归测试（先写失败测试）

**Files:**
- Create: `tests/onboarding_test.php`

**Interfaces:**
- Consumes: `Db::init(string $path)`、`Env::load(string $path)`、`Str::ulid()`、`Str::rand(int $n)`、`Str::now()`、`Sites::create(string $ownerId, string $name): array`、`Auth::startSession(string $userId): string`；表 `users(id,email,password_hash,name,role,status,created_at)`、`sites`、`site_members`。
- Produces: CLI 脚本 `php tests/onboarding_test.php [base_url]`，全部通过退出码 0，任一失败退出码 1。

- [ ] **Step 1: 写测试文件 `tests/onboarding_test.php`**

```php
<?php
/**
 * 新建站点入口回归测试：php tests/onboarding_test.php [base_url]
 *
 * 覆盖：
 *   1) 未登录访问 /onboarding 跳登录
 *   2) 已有站点用户 GET /onboarding 200 建站表单（不再 302 回首个站点）
 *   3) POST /onboarding 创建新站并 302 到新站后台，新站进入站点切换菜单
 *   4) 空站点名 302 回 /onboarding?err=，不新建站点
 *   5) 无站点用户页面不显示「返回后台」链接
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Compliance.php';
require $root . '/app/Repo.php';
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
function http2(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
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

function makeUser(string $stamp, string $tag): string
{
    $id = Str::ulid();
    Db::insert('users', [
        'id' => $id,
        'email' => 'onboard-' . $tag . '-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'onboard tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
    return $id;
}

$stamp = substr((string) time(), -6) . Str::rand(3);

// 1) 未登录访问被拦截
$anon = http2('GET', $base . '/onboarding');
ok('未登录访问 /onboarding 跳登录', in_array($anon['status'], [302, 303], true) && str_contains(header1($anon, 'location'), '/login'), 'status=' . $anon['status']);

// 2) 已有站点用户
$ownerId = makeUser($stamp, 'has');
$first = Sites::create($ownerId, 'first-' . $stamp);
$session = 'ac_session=' . Auth::startSession($ownerId);

$get = http2('GET', $base . '/onboarding', ['Cookie: ' . $session]);
ok('已有站点用户 GET /onboarding 200', $get['status'] === 200, 'status=' . $get['status'] . ' loc=' . header1($get, 'location'));
ok('页面含建站表单', str_contains($get['body'], 'action="/onboarding"') && str_contains($get['body'], 'name="site_name"'));
ok('页面含返回后台链接', str_contains($get['body'], '返回后台'));
preg_match('/name="_csrf" value="([^"]+)"/', $get['body'], $m);
$csrf = (string) ($m[1] ?? '');
ok('页面下发 CSRF 令牌', $csrf !== '');

$newName = 'second-' . $stamp;
$post = http2('POST', $base . '/onboarding', ['Cookie: ' . $session], http_build_query(['_csrf' => $csrf, 'site_name' => $newName]));
ok('POST /onboarding 302', $post['status'] === 302, 'status=' . $post['status'] . ' body=' . substr(strip_tags($post['body']), 0, 160));
$loc = header1($post, 'location');
ok('跳转到新站后台 /admin/s/...', str_starts_with($loc, '/admin/s/'), 'loc=' . $loc);
$newSlug = rawurldecode(substr($loc, strlen('/admin/s/')));
$newSite = Db::one('SELECT * FROM sites WHERE slug = ? AND deleted_at IS NULL', [$newSlug]);
ok('新站已创建', (bool) $newSite && (string) ($newSite['name'] ?? '') === $newName, 'slug=' . $newSlug);
ok('原站保留', (bool) Db::one('SELECT id FROM sites WHERE id = ?', [$first['id']]));
$count = (int) Db::val('SELECT COUNT(*) FROM site_members WHERE user_id = ?', [$ownerId]);
ok('用户已有两个站点成员关系', $count === 2, 'count=' . $count);

$admin = http2('GET', $base . '/admin/s/' . rawurlencode((string) $first['slug']), ['Cookie: ' . $session]);
ok('站点切换菜单出现新站', $admin['status'] === 200 && str_contains($admin['body'], $newName), 'status=' . $admin['status']);

$empty = http2('POST', $base . '/onboarding', ['Cookie: ' . $session], http_build_query(['_csrf' => $csrf, 'site_name' => '   ']));
ok('空站点名 302 回带 err', in_array($empty['status'], [302, 303], true) && str_contains(header1($empty, 'location'), '/onboarding?err='), 'status=' . $empty['status'] . ' loc=' . header1($empty, 'location'));
$countAfter = (int) Db::val('SELECT COUNT(*) FROM site_members WHERE user_id = ?', [$ownerId]);
ok('空站点名不创建新站', $countAfter === 2, 'count=' . $countAfter);

// 3) 无站点用户
$noSiteId = makeUser($stamp, 'empty');
$noSiteSession = 'ac_session=' . Auth::startSession($noSiteId);
$get2 = http2('GET', $base . '/onboarding', ['Cookie: ' . $noSiteSession]);
ok('无站点用户 GET /onboarding 200 表单', $get2['status'] === 200 && str_contains($get2['body'], 'name="site_name"'), 'status=' . $get2['status']);
ok('无站点用户不显示返回后台链接', !str_contains($get2['body'], '返回后台'));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    exit(1);
}
exit(0);
```

- [ ] **Step 2: 跑测试确认失败**

先起内置服务器（与 `scripts/verify.sh` 一致）：`php -S 127.0.0.1:8100 -t public public/index.php`（另开终端/后台），再运行：

Run: `php tests/onboarding_test.php http://127.0.0.1:8100`

Expected: 退出码 1；出现 `FAIL  已有站点用户 GET /onboarding 200 ... status=302 loc=/admin/s/first-...`（其余场景应通过）。若端口被占用可换端口，如 8180。

archived-with: 2026-12-28-fix-new-site-entry
---

### Task 2: 放开已有站点用户访问 `/onboarding` 并补视图返回入口

**Files:**
- Modify: `app/Controllers/AuthPages.php:105-126`（`onboarding()`）
- Modify: `views/onboarding.php:1-41`
- Test: `tests/onboarding_test.php`

**Interfaces:**
- Consumes: `Membership::sitesOf(string $userId): array`、`Auth::requireUser(): array`、`Auth::csrf(): string`、`Sites::create(string $ownerId, string $name): array`、`Res::redirect(string $to): void`、`Res::html(string $html): void`、`Views::render(string $view, array $data): string`。
- Produces: 视图 `onboarding` 新增模板变量 `back`（`string|null`，已有首个站点时为 `/admin/s/<slug>`，否则 `null`）。

- [ ] **Step 1: 改 `app/Controllers/AuthPages.php` 的 `onboarding()`**

删除：

```php
        $sites = Membership::sitesOf((string) $user['id']);
        if ($sites) {
            Res::redirect('/admin/s/' . rawurlencode((string) $sites[0]['slug']));
        }
```

改为保留 `$sites` 计算、只去掉早退块，并在渲染时传 `back`：

```php
    /** 建站向导：登录用户可新建站点（已有站点时提供返回后台入口） */
    public static function onboarding(array $args): void
    {
        $user = Auth::requireUser();
        $sites = Membership::sitesOf((string) $user['id']);
        if (Req::method() === 'POST') {
            Auth::assertCsrf();
            $name = (string) Req::input('site_name', '');
            if (trim($name) === '') {
                Res::redirect('/onboarding?err=' . rawurlencode('站点名不能为空'));
            }
            $site = Sites::create((string) $user['id'], $name);
            Res::redirect('/admin/s/' . rawurlencode((string) $site['slug']));
        }
        Res::securityHeaders();
        Res::html(Views::render('onboarding', [
            'csrf' => Auth::csrf(),
            'err' => (string) (Req::query('err') ?? ''),
            'back' => $sites ? '/admin/s/' . rawurlencode((string) $sites[0]['slug']) : null,
        ]));
    }
```

- [ ] **Step 2: 改 `views/onboarding.php`**

- 顶部 docblock 补 `/** @var string|null $back */`
- `<title>创建你的第一个站点 · 渔夫建站</title>` 改为 `<title>新建站点 · 渔夫建站</title>`
- 副文案改为 `<p class="sub">一个账号可以管理多个站点，给新站点起个名字就能开始。</p>`
- `.auth-foot` 内、退出登录表单之前插入：

```php
      <?php if (!empty($back)): ?>
        <a class="btn btn-ghost" href="<?= Str::h((string) $back) ?>" style="font-size:13px">← 返回后台</a>
      <?php endif; ?>
```

- 表单字段 `site_name`、隐藏 `_csrf`、`action="/onboarding"`、按钮文案保持原样。

- [ ] **Step 3: 再跑 onboarding 测试**

Run: `php tests/onboarding_test.php http://127.0.0.1:8100`

Expected: 退出码 0，末尾 `---- N passed, 0 failed ----`。

- [ ] **Step 4: PHP 语法检查**

Run: `php -l app/Controllers/AuthPages.php; php -l views/onboarding.php; php -l tests/onboarding_test.php`

Expected: 三个文件均输出 `No syntax errors detected`。

archived-with: 2026-12-28-fix-new-site-entry
---

### Task 3: 接入验证脚本并回归相关测试

**Files:**
- Modify: `scripts/verify.sh`（在 `-- 专项：admin_test --` 之后追加一行）

**Interfaces:**
- Consumes: Task 1 的测试脚本 `tests/onboarding_test.php`（参数为 base URL）。
- Produces: `bash scripts/verify.sh` 自动覆盖 onboarding 专项。

- [ ] **Step 1: 在 `scripts/verify.sh` 的 `admin_test` 行后追加**

```bash
echo "-- 专项：onboarding_test（新建站点入口/已有站点用户可建新站）--"
php tests/onboarding_test.php "${BASE}" || FAIL=1
```

- [ ] **Step 2: 回归相关测试**

Run（服务器保持运行）：`php tests/onboarding_test.php http://127.0.0.1:8100; php tests/admin_test.php http://127.0.0.1:8100`

Expected: 两个脚本均退出码 0、0 failed。

- [ ] **Step 3: 跑项目 build 命令**

Run: `bash -c "find app views public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null && echo BUILD_OK"`

Expected: 输出 `BUILD_OK`（无语法错误、无输出到 stderr 的解析错误）。

archived-with: 2026-12-28-fix-new-site-entry
---

## 结束说明

全部任务通过后停在 build 阶段等 Implementation Review Window 用户确认；确认后按 `impetus/reference/commit-convention.md` 处理最终 build commit（`issue_id` 为 null 时可保留工作区变更），随后 `impetus-guard fix-new-site-entry build --apply` 进入 verify。

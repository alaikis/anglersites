<?php
declare(strict_types=1);

/* ============================================================
 * 后台控制器：会话认证 + PRG 表单 + 抽屉局部渲染
 * 所有写操作先过 Auth::assertCsrf()，站点上下文一律由 URL slug 解析
 * ============================================================ */

final class Admin
{
    use AiAdminTrait;

    /* ---------------- 通用上下文 ---------------- */

    private static function ctx(string $siteSlug, string $active = ''): array
    {
        $user = Auth::requireUser();
        $site = SiteContext::resolve($siteSlug, (string) $user['id']);
        // 后台访问控制（登录区域 / IP / 时段）：所有后台页面与写操作统一在这里过闸
        self::guardAccess($site, $user);
        return [
            'user' => $user,
            'site' => $site,
            'sites' => Membership::sitesOf((string) $user['id']),
            'active' => $active,
            'flash' => [
                'ok' => trim((string) (Req::query('ok') ?? '')),
                'err' => trim((string) (Req::query('err') ?? '')),
            ],
        ];
    }

    /**
     * 租户后台分发：/tenant/{slug}/admin/... → 该租户下站点后台。
     * 简化：取租户下首个 active 站点；多站点租户按 site slug 精确定位（/tenant/{slug}/s/{site}/...）。
     */
    public static function tenantDispatch(array $tenant, string $path): void
    {
        // /tenant/{slug}/admin → 租户概览（站点列表）
        if (trim($path, '/') === 'admin' || $path === '/admin' || $path === '/admin/') {
            self::tenantDashboard($tenant);
            return;
        }
        // /tenant/{slug}/admin/s/{site}/... → 站点后台
        if (preg_match('#^/admin/s/([a-z0-9-]+)/?(.*)$#', $path, $m)) {
            $siteSlug = $m[1];
            $site = null;
            foreach (Tenants::sitesOf((string) $tenant['id']) as $s) {
                if ((string) $s['slug'] === $siteSlug) {
                    $site = $s;
                    break;
                }
            }
            if (!$site) {
                Res::securityHeaders();
                Res::html('该租户下无此站点', 404);
                return;
            }
            // 走原站点后台路由（复用 Admin:: 各 action，ctx 按 site slug 解析）
            $rest = $m[2] ?? '';
            $actionMap = self::tenantActionMap();
            $action = $actionMap[$rest] ?? 'dashboard';
            $args = ['site' => $siteSlug];
            if ($rest === '/entries/{id}' || preg_match('#^/entries/([a-z0-9-]+)$#', '/' . $rest, $em)) {
                $args['id'] = $em[1];
            }
            $handler = $actionMap[$rest] ?? 'dashboard';
            if (method_exists(self::class, $handler)) {
                self::$handler($args);
            } else {
                self::dashboard(['site' => $siteSlug]);
            }
            return;
        }
        // 兜底：租户概览
        self::tenantDashboard($tenant);
    }

    /** 租户后台概览：站点列表 + 租户信息 */
    public static function tenantDashboard(array $tenant): void
    {
        $user = Auth::requireUser();
        // 租户管理员判定：该租户任一站点是 owner
        $isAdmin = false;
        foreach (Tenants::sitesOf((string) $tenant['id']) as $s) {
            $m = Db::one('SELECT role FROM site_members WHERE site_id = ? AND user_id = ?', [(string) $s['id'], (string) $user['id']]);
            if ($m && (string) $m['role'] === 'owner') {
                $isAdmin = true;
                break;
            }
        }
        if (!$isAdmin) {
            Res::securityHeaders();
            Res::html('无权访问该租户后台', 403);
            return;
        }
        $sites = Tenants::sitesOf((string) $tenant['id']);
        $html = Views::render('admin_tenants', [
            'tenant' => $tenant,
            'sites' => $sites,
            'user' => $user,
        ]);
        Res::securityHeaders();
        Res::html($html, 200);
    }

    /** 租户内 action 映射（rest → Admin 方法名），简化仅列常用 */
    private static function tenantActionMap(): array
    {
        return [
            '' => 'dashboard',
            '/setup' => 'setup',
            '/collections' => 'collections',
            '/entries' => 'entries',
            '/settings' => 'settings',
        ];
    }

    /* ---------------- 后台访问控制：登录区域 / IP / 时段 ---------------- */

    /** 访问受限时的独立提示页（不走后台框架，避免嵌套菜单绕回受限页面） */
    private static function guardAccess(array $site, array $user): void
    {
        try {
            Access::guardSite((string) $site['id'], $user);
        } catch (AccessException $e) {
            Res::securityHeaders();
            Res::html(self::deniedPage($e->getMessage()), 403);
        }
    }

    private static function deniedPage(string $message): string
    {
        $msg = Str::h($message);
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>访问受限</title></head>'
            . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'background:#f6f7f9;font:15px/1.7 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;color:#111827">'
            . '<div style="max-width:520px;padding:32px;background:#fff;border-radius:14px;'
            . 'box-shadow:0 8px 30px rgba(0,0,0,.08);text-align:center">'
            . '<h1 style="font-size:19px;margin:0 0 8px">访问受限</h1>'
            . '<p style="margin:0 0 6px;color:#374151">' . $msg . '</p>'
            . '<p style="margin:0 0 18px;color:#9ca3af;font-size:13px">错误码 AUTH_REGION_DENIED · 本次尝试已写入审计日志</p>'
            . '<a href="/logout" style="display:inline-block;padding:9px 18px;border-radius:8px;background:#111827;'
            . 'color:#fff;text-decoration:none;font-size:14px">退出登录</a>'
            . '</div></body></html>';
    }

    private static function accessPage(array $c): void
    {
        $siteId = (string) $c['site']['id'];
        $role = Access::roleOf($siteId, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            throw new HttpError('只有站点所有者或管理员可以查看访问控制', 403, 'FORBIDDEN');
        }
        $rules = Access::rulesOf($siteId, null, false);
        foreach ($rules as $i => $r) {
            $rules[$i]['summary'] = Access::summaryOf($r);
            $rules[$i]['window'] = json_decode((string) ($r['time_window_json'] ?? ''), true) ?: null;
        }
        $logs = Db::all(
            "SELECT action, ts, target_id, diff_json, result FROM audit_logs
              WHERE action LIKE 'auth.access.%' AND (site_id = ? OR site_id IS NULL)
              ORDER BY ts DESC LIMIT 40",
            [$siteId]
        );
        $c['mode'] = Access::mode($siteId);
        $c['emergency'] = Access::emergency();
        $c['rules'] = $rules;
        $c['members'] = Access::membersOf($siteId);
        $c['snapshot'] = Access::snapshot($siteId, $c['user']);
        $c['logs'] = $logs;
        $c['unlock'] = $c['unlock'] ?? null;
        Res::html(Views::admin('access', $c, $c, '访问控制'));
    }

    public static function access(array $args): void
    {
        self::accessPage(self::ctx((string) $args['site'], 'access'));
    }

    public static function accessMode(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'access');
        Auth::assertCsrf();
        $mode = (string) Req::input('mode', 'off');
        try {
            Access::setMode((string) $c['site']['id'], $mode);
            self::go((string) $args['site'], '/access', '访问控制模式已更新');
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/access', '', $e->getMessage());
        }
    }

    public static function accessRuleSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'access');
        Auth::assertCsrf();
        $in = [
            'scope' => (string) Req::input('scope', 'site'),
            'user_id' => (string) Req::input('user_id', ''),
            'effect' => (string) Req::input('effect', 'allow'),
            'country' => (string) Req::input('country', ''),
            'region' => (string) Req::input('region', ''),
            'city' => (string) Req::input('city', ''),
            'ip_cidr' => (string) Req::input('ip_cidr', ''),
            'asn' => (string) Req::input('asn', ''),
            'time_from' => (string) Req::input('time_from', ''),
            'time_to' => (string) Req::input('time_to', ''),
            'days' => (array) (Req::input('days', []) ?: []),
            'note' => (string) Req::input('note', ''),
        ];
        try {
            Access::create((string) $c['site']['id'], $in);
            self::go((string) $args['site'], '/access', '规则已保存（默认启用）');
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/access', '', $e->getMessage());
        }
    }

    public static function accessRuleToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'access');
        Auth::assertCsrf();
        try {
            Access::toggle((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $args['site'], '/access', '规则状态已切换');
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/access', '', $e->getMessage());
        }
    }

    public static function accessRuleDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'access');
        Auth::assertCsrf();
        try {
            Access::remove((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $args['site'], '/access', '规则已删除');
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/access', '', $e->getMessage());
        }
    }

    /** 签发一次性解锁码：管理员在自己被规则挡住时仍有一条急救通道 */
    public static function accessUnlock(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'access');
        Auth::assertCsrf();
        try {
            $u = Access::issueUnlock((string) $c['user']['id']);
            $c['unlock'] = [
                'code' => (string) ($u['code'] ?? ''),
                'expires_at' => (string) ($u['expires_at'] ?? ''),
            ];
            self::accessPage($c);
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/access', '', $e->getMessage());
        }
    }

    /* ---------------- 前台可视化测试面板 ---------------- */

    private static function previewPage(array $c): void
    {
        $siteId = (string) $c['site']['id'];
        $role = Access::roleOf($siteId, (string) $c['user']['id']);
        if (!in_array($role, Preview::ROLES, true)) {
            throw new HttpError('只有站点所有者或管理员可以使用测试面板', 403, 'FORBIDDEN');
        }
        $path = trim((string) (Req::query('path') ?? ''));
        if ($path === '' || $path[0] !== '/') {
            $path = '/';
        }
        $o = self::overridesFromInput();
        $c['enabled'] = Preview::enabled($siteId);
        $c['canPreview'] = Preview::canPreview($siteId, $c['user']);
        $c['presets'] = Preview::presets();
        $c['overrides'] = $o;
        $c['path'] = $path;
        $c['previewUrl'] = $c['canPreview'] ? Preview::urlFor($c['site'], $path, $o) : '';
        $c['fields'] = Context::FIELDS;
        $c['diag'] = $c['canPreview'] ? Preview::diagnose($c['site'], Preview::ctxPreview($c['site'], $o), $path) : [];
        Res::html(Views::admin('preview', $c, $c, '测试面板'));
    }

    /** 从查询串/表单读取模拟条件（只接受访客可见维度） */
    private static function overridesFromInput(): array
    {
        $allow = [
            'country', 'region', 'city', 'asn',
            'device', 'os', 'os_version', 'browser',
            'language', 'referrer_host',
            'utm_source', 'utm_medium', 'utm_campaign',
            'entry_tag', 'time', 'day_of_week', 'bucket',
        ];
        $o = [];
        foreach ($allow as $k) {
            $v = Req::query('o_' . $k);
            if ($v !== null && trim((string) $v) !== '') {
                $o[$k] = trim((string) $v);
            }
        }
        $nv = Req::query('o_is_new_visitor');
        if ($nv !== null && $nv !== '') {
            $o['is_new_visitor'] = (string) $nv === '1';
        }
        return $o;
    }

    public static function preview(array $args): void
    {
        self::previewPage(self::ctx((string) $args['site'], 'preview'));
    }

    public static function previewToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'preview');
        Auth::assertCsrf();
        try {
            $on = (string) Req::input('enabled', '0') === '1';
            Preview::setEnabled((string) $c['site']['id'], $on);
            self::go((string) $args['site'], '/preview', $on ? '测试面板已开启（仅管理员可见）' : '测试面板已关闭');
        } catch (AccessException|HttpError $e) {
            self::go((string) $args['site'], '/preview', '', $e->getMessage());
        }
    }

    /** 只读诊断 JSON：面板右侧的条件命中明细靠它刷新 */
    public static function previewDiagnose(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'preview');
        $siteId = (string) $c['site']['id'];
        if (!Preview::canPreview($siteId, $c['user'])) {
            throw new HttpError('测试面板未开启或无权限', 403, 'FORBIDDEN');
        }
        $o = self::overridesFromInput();
        $ctx = Preview::ctxPreview($c['site'], $o);
        $path = trim((string) (Req::query('path') ?? '/'));
        if ($path === '' || $path[0] !== '/') {
            $path = '/';
        }
        Res::json(Preview::diagnose($c['site'], $ctx, $path));
    }

    private static function base(array $site): string
    {
        return '/admin/s/' . rawurlencode((string) $site['slug']);
    }

    private static function go(string $siteSlug, string $path, string $ok = '', string $err = ''): void
    {
        $q = [];
        if ($ok !== '') {
            $q['ok'] = $ok;
        }
        if ($err !== '') {
            $q['err'] = $err;
        }
        $frag = '';
        if (($hashPos = strpos($path, '#')) !== false) {
            $frag = substr($path, $hashPos);
            $path = substr($path, 0, $hashPos);
        }
        // 平台级路由（siteSlug 空且 path 以 /admin/ 开头）：不带 /s/{slug} 段
        if ($siteSlug === '' && str_starts_with($path, '/admin/')) {
            $url = $path . ($q ? '?' . http_build_query($q) : '') . $frag;
            Res::redirect($url);
            return;
        }
        $sep = str_contains($path, '?') ? '&' : '?';
        $url = '/admin/s/' . rawurlencode($siteSlug) . $path . ($q ? $sep . http_build_query($q) : '') . $frag;
        Res::redirect($url);
    }

    /* ---------------- 入口 ---------------- */

    public static function index(array $args): void
    {
        $user = Auth::requireUser();
        $sites = Membership::sitesOf((string) $user['id']);
        if (!$sites) {
            Res::redirect('/onboarding');
        }
        Res::redirect('/admin/s/' . rawurlencode((string) $sites[0]['slug']));
    }

    /* ---------------- 租户管理（平台级） ---------------- */

    public static function tenants(array $args): void
    {
        Auth::requireUser();
        $list = Tenants::all();
        $withSites = array_map(static fn(array $t): array => $t + ['site_count' => count(Tenants::sitesOf((string) $t['id']))], $list);
        Res::html(Views::admin('tenants', [
            'tenants' => $withSites,
        ], self::tenantCtx(), '租户管理'));
    }

    public static function tenantNew(array $args): void
    {
        Auth::requireUser();
        Res::html(Views::admin('tenants', [
            'form' => true,
        ], self::tenantCtx(), '新建租户'));
    }

    public static function tenantStore(array $args): void
    {
        Auth::requireUser();
        Auth::assertCsrf();
        $slug = trim((string) (Req::post('slug') ?? ''));
        $name = trim((string) (Req::post('name') ?? ''));
        try {
            $t = Tenants::create($slug, $name !== '' ? $name : $slug);
        } catch (HttpError $e) {
            self::go('', '/admin/tenants', '', $e->getMessage());
            return;
        }
        self::go('', '/admin/tenants', '租户「' . (string) $t['name'] . '」已创建');
    }

    public static function tenantEdit(array $args): void
    {
        Auth::requireUser();
        $t = Tenants::get((string) $args['id']);
        Res::html(Views::admin('tenants', [
            'editing' => $t,
            'form' => true,
        ], self::tenantCtx(), '编辑租户'));
    }

    public static function tenantUpdate(array $args): void
    {
        Auth::requireUser();
        Auth::assertCsrf();
        $name = trim((string) (Req::post('name') ?? ''));
        try {
            Tenants::update((string) $args['id'], ['name' => $name !== '' ? $name : null]);
        } catch (HttpError $e) {
            self::go('', '/admin/tenants', '', $e->getMessage());
            return;
        }
        self::go('', '/admin/tenants', '租户已更新');
    }

    public static function tenantStatus(array $args): void
    {
        Auth::requireUser();
        Auth::assertCsrf();
        $status = (string) (Req::post('status') ?? 'active');
        Tenants::setStatus((string) $args['id'], $status);
        self::go('', '/admin/tenants', $status === 'disabled' ? '租户已停用' : '租户已启用');
    }

    /** 租户管理页外壳上下文（非站点级） */
    private static function tenantCtx(): array
    {
        $user = Auth::requireUser();
        return [
            'user' => $user,
            'site' => [],
            'sites' => Membership::sitesOf((string) $user['id']),
            'active' => 'tenants',
            'flash' => [
                'ok' => trim((string) (Req::query('ok') ?? '')),
                'err' => trim((string) (Req::query('err') ?? '')),
            ],
        ];
    }

    /* ---------------- 导航菜单管理 ---------------- */

    public static function menus(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'menus');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('menus', [
            'site' => $c['site'],
            'menus' => Menus::allOf($sid),
            'ctx' => $c,
        ], $c['site'], '导航菜单'));
    }

    public static function menuCreate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'menus');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        Menus::create($sid, $post);
        Audit::log('menu.create', $sid, 'menu', null, ['label' => (string) ($post['label'] ?? '')]);
        self::go((string) $c['site']['slug'], '/menus', '菜单项已添加');
    }

    public static function menuUpdate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'menus');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        try {
            Menus::update($sid, (string) $args['id'], $post);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/menus', '', $e->getMessage());
            return;
        }
        Audit::log('menu.update', $sid, 'menu', (string) $args['id']);
        self::go((string) $c['site']['slug'], '/menus', '菜单项已更新');
    }

    public static function menuDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'menus');
        $sid = (string) $c['site']['id'];
        Menus::delete($sid, (string) $args['id']);
        Audit::log('menu.delete', $sid, 'menu', (string) $args['id']);
        self::go((string) $c['site']['slug'], '/menus', '菜单项已删除');
    }

    /* ---------------- 仪表盘 ---------------- */

    /**
     * 四步开通进度：建站 → 选皮肤 → 建第一条内容 → 绑域名
     *
     * 新人流失主要在「建完站不知道下一步」，所以把进度算成显式四步，
     * 仪表盘和开通向导页共用这一份口径，避免两边判断不一致。
     */
    public static function setupState(array $site): array
    {
        $sid = (string) $site['id'];
        $base = '/admin/s/' . $site['slug'];
        $entries = (int) Db::val('SELECT COUNT(*) FROM entries WHERE site_id = ? AND deleted_at IS NULL', [$sid]);
        $collections = (int) Db::val('SELECT COUNT(*) FROM collections WHERE site_id = ?', [$sid]);
        $host = Sites::primaryHost($sid);
        $domains = Domains::listOf($sid);
        $tpl = Templates::active($sid);

        $steps = [
            [
                'key' => 'site',
                'title' => '有站点',
                'done' => true,
                'desc' => '站点已建好，系统地址：' . Sites::url($sid),
                'cta' => ['label' => '看站点', 'path' => ''],
            ],
            [
                'key' => 'skin',
                'title' => '选皮肤',
                'done' => empty($tpl['builtin']),
                'desc' => empty($tpl['builtin'])
                    ? '当前用「' . (string) $tpl['name'] . '」，随时可换。'
                    : '现在跑的是内置默认外观。挑一个皮肤，前台立刻像样。',
                'cta' => ['label' => '去选皮肤', 'path' => '/templates'],
            ],
            [
                'key' => 'entry',
                'title' => '建第一条内容',
                'done' => $entries > 0,
                'desc' => $entries > 0
                    ? '已经有 ' . $entries . ' 条内容了。'
                    : ($collections > 0
                        ? '内容模型已就绪，直接写第一条，前台就有一个真页面。'
                        : '先定一类页面（内容模型），再写第一条。'),
                'cta' => $collections > 0
                    ? ['label' => '写一条内容', 'path' => '/entries/new']
                    : ['label' => '先建内容模型', 'path' => '/collections'],
            ],
            [
                'key' => 'domain',
                'title' => '绑域名',
                'done' => $domains !== [],
                'desc' => $domains !== []
                    ? '已绑 ' . count($domains) . ' 个域名' . ($host ? '，对外地址 ' . $host : '') . '。'
                    : '不绑也能用系统地址，但绑了才是自己的门面。',
                'cta' => ['label' => '去绑域名', 'path' => '/domains'],
            ],
        ];
        $doneCount = 0;
        foreach ($steps as $s) {
            if ($s['done']) {
                $doneCount++;
            }
        }
        return ['steps' => $steps, 'done' => $doneCount, 'total' => count($steps), 'base' => $base];
    }

    public static function setup(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'setup');
        Res::html(Views::admin('setup', ['state' => self::setupState($c['site'])], $c, '开通向导'));
    }

    public static function dashboard(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'dashboard');
        $site = $c['site'];
        $sid = (string) $site['id'];
        $today = Analytics::today($sid);

        $stats = [
            'published' => (int) Db::val("SELECT COUNT(*) FROM entries WHERE site_id = ? AND status = 'published' AND deleted_at IS NULL", [$sid]),
            'entries' => (int) Db::val('SELECT COUNT(*) FROM entries WHERE site_id = ? AND deleted_at IS NULL', [$sid]),
            'drafts' => (int) Db::val("SELECT COUNT(*) FROM entries WHERE site_id = ? AND status = 'draft' AND deleted_at IS NULL", [$sid]),
            'pv_today' => $today['pv'],
            'uv_today' => $today['uv'],
        ];

        $rows = Db::all(
            'SELECT e.*, c.slug AS collection_slug FROM entries e JOIN collections c ON c.id = e.collection_id
             WHERE e.site_id = ? AND e.deleted_at IS NULL ORDER BY e.updated_at DESC LIMIT 8',
            [$sid]
        );
        $recent = array_map([Entries::class, 'decorate'], $rows);

        Res::html(Views::admin('dashboard', [
            'site' => $site,
            'setup' => self::setupState($site),
            'stats' => $stats,
            'recent' => $recent,
            'usage' => Media::usageOf($sid),
            'domains' => Domains::listOf($sid),
            'topPaths' => Analytics::topPaths($sid, 7, 5),
        ], $c, '仪表盘'));
    }

    /* ---------------- 集合 ---------------- */

    public static function collections(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'collections');
        Res::html(Views::admin('collections', [
            'site' => $c['site'],
            'collections' => Collections::listOf((string) $c['site']['id']),
            'types' => Collections::FIELD_TYPES,
        ], $c, '内容模型'));
    }

    /** 把表单里的 fields[i][xxx] 规整成 syncFields 需要的一维数组，空行自动忽略 */
    private static function fieldRows(array $in): array
    {
        $raw = $in['fields'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $slug = trim((string) ($row['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            $out[] = [
                'slug' => $slug,
                'label' => trim((string) ($row['label'] ?? '')),
                'type' => (string) ($row['type'] ?? 'string'),
                'required' => (int) ($row['required'] ?? 0),
            ];
        }
        return $out;
    }

    public static function collectionNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'collections');
        Res::html(Views::admin('collection_new', [
            'site' => $c['site'],
            'types' => Collections::FIELD_TYPES,
        ], $c, '新建内容模型'));
    }

    /** 只读：某块 ref 在当前模拟条件下的分身命中（不写统计/审计） */
    public static function blockVarPreview(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $ref = (string) ($_GET['ref'] ?? '');
        $ctx = Context::collect(['timezone' => (string) (Settings::all($sid)['timezone'] ?? '')]);
        $out = [];
        foreach (Variants::listOf($sid, null, 'block') as $v) {
            if ((string) ($v['target_ref'] ?? '') !== $ref) {
                continue;
            }
            $conds = json_decode((string) ($v['conditions_json'] ?? '{"all":[]}'), true);
            if (!is_array($conds)) {
                $conds = ['all' => []];
            }
            $out[] = [
                'id' => (string) $v['id'],
                'name' => (string) ($v['name'] ?? ''),
                'status' => (string) ($v['status'] ?? ''),
                'conditional' => !empty($conds['all']),
                'matched' => Conditions::matches($conds, $ctx),
            ];
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ref' => $ref, 'variants' => $out], JSON_UNESCAPED_UNICODE);
    }

    public static function collectionCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'collections');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $slug = Str::slug((string) ($in['slug'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        $kind = (string) ($in['kind'] ?? 'collection');
        $urlPattern = trim((string) ($in['url_pattern'] ?? ''));

        if ($slug === '' || $name === '') {
            self::go((string) $c['site']['slug'], '/collections', '', '集合标识和显示名都必须填');
            return;
        }
        if (!in_array($kind, ['collection', 'singleton'], true)) {
            $kind = 'collection';
        }

        $rows = self::fieldRows($in);
        // 一个字段都没填时给一套最小可用结构，避免建出前台取不到值的空集合
        if ($rows === []) {
            $rows = [
                ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1],
                ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1],
                ['slug' => 'body', 'label' => '正文', 'type' => 'portableText'],
            ];
        }

        try {
            $created = Collections::create($sid, $slug, $name, $kind, $rows, $urlPattern !== '' ? $urlPattern : null);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/collections', '', $e->getMessage());
            return;
        }
        // 创建成功后进入该模型详情页
        self::go((string) $c['site']['slug'], '/collections/' . rawurlencode((string) $created['id']), '集合「' . $name . '」已创建');
    }

    public static function collectionEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'collections');
        $collection = Collections::get((string) $c['site']['id'], (string) $args['id']);
        Res::html(Views::admin('collection_edit', [
            'site' => $c['site'],
            'collection' => $collection,
            'types' => Collections::FIELD_TYPES,
        ], $c, $collection['name'] . ' · 字段'));
    }

    public static function collectionUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'collections');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $back = '/collections/' . rawurlencode((string) $args['id']);

        $patch = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name !== '') {
            $patch['name'] = $name;
        }
        if (array_key_exists('url_pattern', $in)) {
            $pattern = trim((string) $in['url_pattern']);
            $patch['url_pattern'] = $pattern !== '' ? $pattern : null;
        }

        try {
            if ($patch !== []) {
                Collections::update($sid, (string) $args['id'], $patch);
            }
            Collections::syncFields($sid, (string) $args['id'], self::fieldRows($in));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '字段结构已保存');
    }

    /* ---------------- 站点首页 ---------------- */

    /** 只接受站内相对路径，避免 back 参数被拿来做开放重定向 */
    private static function safeBack(array $in, string $fallback): string
    {
        $back = (string) ($in['back'] ?? '');
        if ($back === '' || !str_starts_with($back, '/') || str_starts_with($back, '//')) {
            return $fallback;
        }
        return $back;
    }

    public static function homeSet(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $in = Req::body();
        $back = self::safeBack($in, '/entries');
        try {
            Home::set((string) $c['site']['id'], (string) ($in['entry_id'] ?? ''));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '已设为站点首页');
    }

    public static function homeClear(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $in = Req::body();
        Home::clear((string) $c['site']['id']);
        self::go((string) $c['site']['slug'], self::safeBack($in, '/entries'), '已取消首页设置，站点恢复显示文章列表');
    }

    /* ---------------- 条目列表 ---------------- */

    public static function entries(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $collections = Collections::listOf($sid);
        $want = (string) (Req::query('collection') ?? '');
        $collection = null;
        foreach ($collections as $col) {
            if ($want === '' || $col['slug'] === $want || $col['id'] === $want) {
                $collection = $col;
                break;
            }
        }
        if (!$collection) {
            $collection = $collections[0] ?? null;
        }
        if (!$collection) {
            Res::html(Views::admin('collections', ['site' => $c['site'], 'collections' => []], $c, '内容模型'));
            return;
        }
        $page = max(1, (int) (Req::query('page') ?? 1));
        $q = trim((string) (Req::query('q') ?? ''));
        Res::html(Views::admin('entries', [
            'site' => $c['site'],
            'collection' => $collection,
            'collections' => $collections,
            'list' => Entries::adminList($sid, $collection, $page, 20, $q),
            'q' => $q,
            'home_id' => Home::currentEntryId($sid),
            // 分身（条目级变体）与灵魂（可复用条件组）——本页直接管理，不用再跳别的页面
            'variants' => Variants::listOf($sid),
            'souls' => Souls::listOf($sid),
            'entry_titles' => self::entryTitles($sid),
            // 影分身池（跨条目粘性分身）——此处只读展示，建改在动态响应页
            'doppel_pools' => self::doppelPools($sid),
        ], $c, (string) $collection['name']));
    }

    /** 站点内所有条目的可读标题（分身列表里要显示"给哪条内容做分身"） */
    /** 影分身池摘要：本站所有响应槽下的分身池（只读，建改在动态响应页） */
    private static function doppelPools(string $siteId): array
    {
        $rows = Db::all(
            "SELECT g.slot_id, g.group_key, g.name, g.policy, g.status,
                    s.ref AS slot_ref, s.name AS slot_name,
                    (SELECT COUNT(*) FROM responses r
                      WHERE r.site_id = g.site_id AND r.slot_id = g.slot_id
                        AND r.group_key = g.group_key AND r.deleted_at IS NULL) AS members
               FROM response_groups g
               JOIN response_slots s ON s.id = g.slot_id AND s.deleted_at IS NULL
              WHERE g.site_id = ? AND g.deleted_at IS NULL
              ORDER BY s.ref ASC, g.priority DESC, g.created_at ASC",
            [$siteId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'slot_id' => (string) $r['slot_id'],
                'slot_ref' => (string) $r['slot_ref'],
                'slot_name' => (string) $r['slot_name'],
                'key' => (string) $r['group_key'],
                'name' => (string) $r['name'],
                'policy' => Doppelganger::policyOf($r),
                'status' => (string) $r['status'],
                'members' => (int) $r['members'],
            ];
        }
        return $out;
    }

    private static function entryTitles(string $siteId): array
    {
        $out = [];
        $rows = Db::all(
            'SELECT id, slug, data_json FROM entries WHERE site_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC',
            [$siteId]
        );
        foreach ($rows as $row) {
            $data = json_decode((string) ($row['data_json'] ?? '{}'), true) ?: [];
            $title = trim((string) ($data['title'] ?? ''));
            $out[(string) $row['id']] = $title !== '' ? $title : (string) $row['slug'];
        }
        return $out;
    }

    /* ---------------- 条目编辑（整页为主，抽屉降级为片段预览） ---------------- */

    /**
     * 是否按片段渲染：
     * 抽屉请求带 X-Partial 头；直连 URL 用 ?partial=1；表单回显可用 _partial 隐藏字段。
     */
    private static function wantsPartial(): bool
    {
        $h = trim((string) (Req::header('x-partial') ?? ''));
        if ($h !== '' && $h !== '0') {
            return true;
        }
        $q = trim((string) (Req::query('partial') ?? ''));
        if ($q !== '' && $q !== '0') {
            return true;
        }
        $body = Req::body();
        return !empty($body['_partial']);
    }

    private static function entryFormData(array $site, array $collection, ?array $entry, array $values, ?string $error, array $extra = []): array
    {
        return array_merge([
            'site' => $site,
            'collection' => $collection,
            'entry' => $entry,
            'values' => $values,
            'error' => $error,
            'partial' => false,
            'form_id' => 'entry-form',
            'inline_meta' => false,
            'is_home' => false,
            'types' => Collections::FIELD_TYPES,
        ], $extra);
    }

    /** 默认整页渲染；只有抽屉/显式片段请求才返回可注入抽屉的裸片段 */
    private static function renderEntryEdit(array $c, array $collection, ?array $entry, array $values, ?string $error, int $status = 200): void
    {
        $data = self::entryFormData($c['site'], $collection, $entry, $values, $error);
        if (self::wantsPartial()) {
            Res::html(Views::render('partial/entry_form', array_merge($data, [
                'partial' => true,
                'form_id' => 'drawer-form',
                'inline_meta' => true,
                'is_home' => $entry !== null && Home::currentEntryId((string) $c['site']['id']) === (string) $entry['id'],
            ])), $status);
            return;
        }
        Res::html(Views::admin('entry_edit', array_merge($data, [
            'is_home' => $entry !== null && Home::currentEntryId((string) $c['site']['id']) === (string) $entry['id'],
        ]), $c, $entry === null ? '新建内容' : '编辑内容'), $status);
    }

    public static function entryNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $collection = Collections::get($sid, (string) (Req::query('collection') ?? 'posts'));
        $values = [];
        foreach ($collection['fields'] as $f) {
            $values[$f['slug']] = $f['type'] === 'boolean' ? false : '';
        }
        self::renderEntryEdit($c, $collection, null, $values, null);
    }

    public static function entryEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        self::renderEntryEdit($c, $collection, $entry, $entry['draft'] ?: $entry['data'], null);
    }

    /** 表单字段 → 数据体（只保留集合声明过的字段） */
    private static function collectInput(array $collection): array
    {
        $post = Req::body();
        $data = [];
        foreach ($collection['fields'] as $f) {
            $k = $f['slug'];
            // 后台表单用 f_<slug>，REST/外部脚本用裸 slug，老表单用 <slug>_html，三种都认
            $key = null;
            foreach (['f_' . $k, $k, $k . '_html'] as $cand) {
                if (array_key_exists($cand, $post)) {
                    $key = $cand;
                    break;
                }
            }
            if ($f['type'] === 'boolean') {
                $data[$k] = $key === null ? false : !empty($post[$key]);
                continue;
            }
            if ($key === null) {
                continue;
            }
            $v = $post[$key];
            $data[$k] = is_string($v) ? trim($v) : $v;
        }
        return $data;
    }

    /** 条目 SEO 覆盖输入；POST 无 SEO 字段时返回 null（不改动现有 seo） */
    private static function seoInput(): ?array
    {
        $b = Req::body();
        $keys = ['seo_title', 'seo_description', 'og_image_ref', 'canonical'];
        $seo = [];
        $present = false;
        foreach ($keys as $k) {
            if (array_key_exists($k, $b)) {
                $present = true;
                $v = trim((string) $b[$k]);
                if ($v !== '') {
                    $seo[$k] = mb_substr($v, 0, 300);
                }
            }
        }
        if (array_key_exists('noindex', $b)) {
            $present = true;
            if (!empty($b['noindex'])) {
                $seo['noindex'] = 1;
            }
        }
        return $present ? $seo : null;
    }

    public static function entryStore(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $collection = Collections::get($sid, (string) (Req::query('collection') ?? 'posts'));
        $data = self::collectInput($collection);
        $publish = !empty(Req::body()['publish_now']);
        $seo = self::seoInput();
        try {
            $entry = Entries::create($sid, $collection, $data, $publish ? 'published' : 'draft', $seo ?? []);
        } catch (HttpError $e) {
            self::renderEntryEdit($c, $collection, null, $data, $e->getMessage(), $e->status);
            return;
        }
        self::go((string) $c['site']['slug'], '/entries/' . rawurlencode((string) $entry['id']), $publish ? '已创建并发布' : '草稿已创建');
    }

    public static function entryUpdate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $data = self::collectInput($collection);
        $revRaw = Req::body()['_rev'] ?? null;
        $rev = ($revRaw === null || $revRaw === '') ? null : (int) $revRaw;
        $publish = !empty(Req::body()['publish_now']);
        $seo = self::seoInput();
        try {
            Entries::update($sid, $collection, (string) $entry['id'], $data, $rev, $rev === 0 && $entry['status'] === 'draft', $seo);
            if ($publish && (string) $entry['status'] !== 'published') {
                Entries::publish($sid, (string) $entry['id']);
            }
        } catch (HttpError $e) {
            $fresh = Entries::get($sid, (string) $args['id']);
            self::renderEntryEdit($c, $collection, $fresh, $data, $e->getMessage(), 409);
            return;
        }
        self::go((string) $c['site']['slug'], '/entries/' . rawurlencode((string) $entry['id']), $publish ? '已保存并发布' : '草稿已保存');
    }

    public static function entryPublish(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        Entries::publish($sid, (string) $entry['id']);
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode((string) Collections::get($sid, (string) $entry['collection_id'])['slug']), '已发布');
    }

    public static function entryUnpublish(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        Entries::unpublish($sid, (string) $entry['id']);
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode((string) Collections::get($sid, (string) $entry['collection_id'])['slug']), '已转为草稿');
    }

    public static function entryDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        Entries::trash($sid, (string) $entry['id']);
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode((string) Collections::get($sid, (string) $entry['collection_id'])['slug']), '已移入回收站');
    }

    /* ---------------- 媒体 ---------------- */

    public static function media(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'media');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('media', [
            'site' => $c['site'],
            'usage' => Media::usageOf($sid),
            'list' => Media::listOf($sid, max(1, (int) (Req::query('page') ?? 1)), 24),
            'mode' => (string) Env::get('MEDIA_MODE', 'local'),
            'aiEnabled' => Ai::enabled($sid),
            'aiReady' => Ai::ready($sid, 'fixer'),
            'aiMaterials' => Ai::materials($sid, 50),
        ], $c, '媒体库'));
    }

    public static function mediaUpload(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'media');
        $sid = (string) $c['site']['id'];
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            self::go((string) $c['site']['slug'], '/media', '', '上传失败：未收到文件');
            return;
        }
        if ((int) $file['size'] > 32 * 1024 * 1024) {
            self::go((string) $c['site']['slug'], '/media', '', '上传失败：单个文件不超过 32MB');
            return;
        }
        try {
            Media::storeFromPath($sid, (string) $file['tmp_name'], (string) $file['name'], (string) ($file['type'] ?: ''));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/media', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/media', '已上传');
    }

    public static function mediaTrash(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'media');
        Media::trash((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/media', '已移入回收站');
    }

    /* ---------------- 使用文档 ---------------- */

    public static function docs(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'docs');
        $sid = (string) $c['site']['id'];
        $mode = strtolower((string) Env::get('MEDIA_MODE', 'local'));
        Res::html(Views::admin('docs', [
            'site' => $c['site'],
            'mode' => $mode === 's3' ? 's3' : 'local',
            's3Ready' => $mode === 's3'
                && (string) Env::get('S3_ENDPOINT', '') !== ''
                && (string) Env::get('S3_BUCKET', '') !== '',
            'region' => (string) Env::get('S3_REGION', 'auto'),
            'usage' => Media::usageOf($sid),
            'previewUrl' => '/preview/' . $c['site']['slug'] . '/',
            'primaryHost' => Sites::primaryHost($sid),
            'loginUrl' => '/login',
        ], $c, '使用文档'));
    }

    /* ---------------- 统计 ---------------- */

    public static function analytics(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'analytics');
        $sid = (string) $c['site']['id'];
        $days = max(1, min(400, (int) (Req::query('days') ?? 30)));
        $limit = max(1, min(200, (int) (Req::query('limit') ?? 50)));
        Res::html(Views::admin('analytics', [
            'site' => $c['site'],
            'summary' => Analytics::summary($sid, $days),
            'daily' => Analytics::daily($sid, $days),
            'topPaths' => Analytics::topPaths($sid, $days, 10),
            'refs' => Analytics::referrers($sid, $days, 8),
            'devices' => Analytics::devices($sid, $days),
            'crawler' => Analytics::crawlerStats($sid, $days),
            'events' => Analytics::recentEvents($sid, $limit, $days),
            'breakdown' => Analytics::eventBreakdown($sid, $days),
            'days' => $days,
            'limit' => $limit,
        ], $c, '访问统计'));
    }

    /* ---------------- 域名 ---------------- */

    public static function domains(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'domains');
        Res::html(Views::admin('domains', [
            'site' => $c['site'],
            'domains' => Domains::listOf((string) $c['site']['id']),
            'probe' => null,
        ], $c, '域名'));
    }

    public static function domainAdd(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'domains');
        try {
            Domains::add((string) $c['site']['id'], (string) (Req::body()['hostname'] ?? ''));
        } catch (HttpError $e) {
            // 校验类错误（422 格式不合法 / 409 域名冲突）直接以原状态码回显，便于前端与脚本识别
            $status = ($e->status >= 400 && $e->status < 500) ? $e->status : 400;
            $c['flash'] = ['ok' => '', 'err' => $e->getMessage()];
            Res::html(Views::admin('domains', [
                'domains' => Domains::listOf((string) $c['site']['id']),
                'probe' => null,
            ], $c, '域名'), $status);
            return;
        }
        self::go((string) $c['site']['slug'], '/domains', '域名已添加，请按提示配置 DNS');
    }

    public static function domainPrimary(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'domains');
        Domains::setPrimary((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/domains', '主域已切换');
    }

    public static function domainVerify(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'domains');
        $sid = (string) $c['site']['id'];
        $probe = Domains::verify($sid, (string) $args['id']);
        Res::html(Views::admin('domains', [
            'site' => $c['site'],
            'domains' => Domains::listOf($sid),
            'probe' => $probe,
        ], $c, '域名'));
    }

    public static function domainDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'domains');
        Domains::remove((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/domains', '域名已解绑');
    }

    /* ---------------- 多语言 ---------------- */

    public static function languages(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'i18n');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('languages', [
            'site' => $c['site'],
            'languages' => Sites::languages($sid),
            'defaultTag' => Sites::defaultTag($sid),
        ], $c, '多语言'));
    }

    public static function languageCreate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'i18n');
        $sid = (string) $c['site']['id'];
        $b = Req::body();
        try {
            Sites::upsertLanguage($sid, (string) ($b['tag'] ?? ''), (string) ($b['label'] ?? ''), !empty($b['is_default']));
            Audit::log('site.language.create', $sid, 'language', null, ['tag' => (string) ($b['tag'] ?? '')]);
        } catch (HttpError $e) {
            $c['flash'] = ['ok' => '', 'err' => $e->getMessage()];
            Res::html(Views::admin('languages', [
                'site' => $c['site'],
                'languages' => Sites::languages($sid),
                'defaultTag' => Sites::defaultTag($sid),
            ], $c, '多语言'), $e->status >= 400 && $e->status < 500 ? $e->status : 400);
            return;
        }
        self::go((string) $c['site']['slug'], '/languages', '语言已添加');
    }

    public static function languageDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'i18n');
        $sid = (string) $c['site']['id'];
        $tag = (string) (Req::body()['tag'] ?? '');
        Sites::deleteLanguage($sid, $tag);
        Audit::log('site.language.delete', $sid, 'language', $tag, []);
        self::go((string) $c['site']['slug'], '/languages', '语言已移除');
    }

    public static function languageDefault(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'i18n');
        $sid = (string) $c['site']['id'];
        $tag = (string) (Req::body()['tag'] ?? '');
        Sites::setDefaultLanguage($sid, $tag);
        Audit::log('site.language.default', $sid, 'language', $tag, []);
        self::go((string) $c['site']['slug'], '/languages', '默认语言已切换为 ' . $tag);
    }

    /* ---------------- 设置与令牌 ---------------- */

    public static function settings(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('settings', [
            'site' => $c['site'],
            'settings' => Settings::all($sid),
            'tokens' => self::tokens($sid),
            'scopes' => Scope::ALL,
            'newToken' => (string) (Req::query('token') ?? '') ?: null,
            'update' => Update::panel(),
            'smtp' => Notifications::smtpMasked(),
            'smtpReady' => Notifications::smtpReady(),
            'dicts' => [
                'languages' => Dicts::languages(),
                'countries' => Dicts::countries(),
                'currencies' => Dicts::currencies(),
            ],
        ], $c, '设置'));
    }

    /* ---------------- 版本检测与自动更新 ----------------
     * 检查：只读，仅访问 GitHub Releases 并写 data/tmp 缓存。
     * 安装：高风险，会覆盖程序文件，必须由用户勾选确认后提交。
     */

    public static function updateCheck(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $info = Update::check(true);
        if (empty($info['ok'])) {
            self::go((string) $c['site']['slug'], '/settings#update', '', '检查更新失败：' . (string) ($info['error'] ?? '未知错误'));
            return;
        }
        Audit::log('system.update.check', (string) $c['site']['id'], 'instance', null, [
            'current' => (string) ($info['current'] ?? ''),
            'latest' => (string) ($info['latest'] ?? ''),
        ]);
        if (!empty($info['update_available'])) {
            self::go(
                (string) $c['site']['slug'],
                '/settings#update',
                '发现新版本 v' . (string) $info['latest'] . '（当前 v' . (string) $info['current'] . '），更新说明见下方'
            );
            return;
        }
        self::go((string) $c['site']['slug'], '/settings#update', '当前已是最新版本（v' . (string) $info['current'] . '）');
    }

    public static function updateApply(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $slug = (string) $c['site']['slug'];
        $post = Req::body();
        if ((string) ($post['confirm'] ?? '') !== 'yes') {
            self::go($slug, '/settings#update', '', '更新未执行：请先勾选「我已知晓覆盖风险」再提交。');
            return;
        }
        @set_time_limit(300);
        @ignore_user_abort(true);

        $info = Update::check(true);
        $result = Update::apply($info);
        Audit::log('system.update.apply', (string) $c['site']['id'], 'instance', null, [
            'from' => (string) ($result['from'] ?? ''),
            'to' => (string) ($result['to'] ?? ''),
            'ok' => (bool) ($result['ok'] ?? false),
            'files' => (int) ($result['files'] ?? 0),
            'backup' => $result['backup'] ?? null,
        ], !empty($result['ok']) ? 'ok' : 'failed');

        if (!empty($result['ok'])) {
            self::go($slug, '/settings#update', (string) ($result['message'] ?? '更新完成'));
            return;
        }
        self::go($slug, '/settings#update', '', (string) ($result['message'] ?? '更新失败'));
    }

    private static function tokens(string $siteId): array
    {
        $rows = Db::all('SELECT * FROM api_tokens WHERE site_id = ? ORDER BY created_at DESC', [$siteId]);
        foreach ($rows as &$r) {
            $scopes = json_decode((string) $r['scopes_json'], true) ?: [];
            $r['scopes'] = implode(' ', $scopes);
            $r['prefix'] = substr((string) $r['token_hash'], 0, 10);
        }
        return $rows;
    }

    public static function settingsSave(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $sidCached = $sid;
        $post = Req::body();
        $slug0 = (string) $c['site']['slug'];
        // 一个设置页现在有多个表单（基础 / 本地化 / 广告 / 通知），按表单标记分别处理，
        // 避免保存某个表单时把其它表单的 flag 复位。通知表单写系统级 SMTP（site_id='0'）。
        $form = array_key_exists('notify_form', $post) ? 'notify'
            : (array_key_exists('ads_form', $post) ? 'ads' : (array_key_exists('l10n_form', $post) ? 'l10n' : 'basic'));

        if ($form === 'notify') {
            try {
                Notifications::setSmtp([
                    'enabled' => $post['smtp_enabled'] ?? '0',
                    'host' => (string) ($post['smtp_host'] ?? ''),
                    'port' => (int) ($post['smtp_port'] ?? 587),
                    'encryption' => (string) ($post['smtp_encryption'] ?? 'tls'),
                    'username' => (string) ($post['smtp_username'] ?? ''),
                    'password' => (string) ($post['smtp_password'] ?? ''),
                    'from_email' => (string) ($post['smtp_from_email'] ?? ''),
                    'from_name' => (string) ($post['smtp_from_name'] ?? ''),
                    'timeout' => (int) ($post['smtp_timeout'] ?? 10),
                ]);
            } catch (HttpError $e) {
                self::go($slug0, '/settings#notify', '', 'SMTP 保存失败：' . $e->getMessage());
                return;
            }
            Audit::log('site.notify.smtp', $sidCached, 'settings', null, []);
            self::go($slug0, '/settings#notify', '通知（SMTP）设置已保存');
            return;
        }

        if ($form === 'l10n') {
            $lang = trim((string) ($post['locale'] ?? ''));
            $cc = strtoupper(trim((string) ($post['site_country'] ?? '')));
            $cur = strtoupper(trim((string) ($post['site_currency'] ?? '')));
            if ($lang !== '' && !Dicts::hasLanguage($lang)) {
                self::go($slug0, '/settings#localization', '', '语言不在可选列表：' . $lang);
                return;
            }
            if ($cc !== '' && !Dicts::hasCountry($cc)) {
                self::go($slug0, '/settings#localization', '', '国家代码不在可选列表：' . $cc);
                return;
            }
            if ($cur !== '' && !Dicts::hasCurrency($cur)) {
                self::go($slug0, '/settings#localization', '', '货币代码不在可选列表：' . $cur);
                return;
            }
            Settings::set($sidCached, 'locale', $lang);
            Settings::set($sidCached, 'site_country', $cc);
            Settings::set($sidCached, 'site_currency', $cur);
            Audit::log('site.localization.update', $sidCached, 'settings', null, ['locale', 'site_country', 'site_currency']);
            self::go($slug0, '/settings#localization', '本地化设置已保存');
            return;
        }

        if ($form === 'ads') {
            $adsMap = [
                'ads_tracking_enabled' => 'flag',
                'ads_require_consent' => 'flag',
                'ads_meta_pixel_id' => 'string',
                'ads_meta_capi_token' => 'string',
                'ads_meta_capi_enabled' => 'flag',
                'ads_meta_test_event_code' => 'string',
                'ads_ga4_id' => 'string',
                'ads_ga4_api_secret' => 'string',
                'ads_google_ads_id' => 'string',
                'ads_google_ads_label' => 'string',
            ];
            $secretKeys = ['ads_meta_capi_token', 'ads_ga4_api_secret'];
            $prev = Settings::all($sidCached);
            $metaChangedManually = false;
            foreach ($adsMap as $k => $type) {
                if (!array_key_exists($k, $post)) {
                    if ($type === 'flag') {
                        Settings::set($sidCached, $k, '0');
                    }
                    continue;
                }
                $val = $type === 'flag' ? '1' : (string) $post[$k];
                if ($type === 'string' && in_array($k, $secretKeys, true) && trim($val) === '') {
                    continue; // 密钥类字段留空 = 保持原值，避免误清一键接入/已填的令牌
                }
                if (in_array($k, ['ads_meta_pixel_id', 'ads_meta_capi_token'], true)
                    && (string) ($prev[$k] ?? '') !== $val) {
                    $metaChangedManually = true;
                }
                Settings::set($sidCached, $k, $val);
            }
            // 手动改动 Meta 字段后，一键接入的「已连接」标记不再准确 → 复位
            if ($metaChangedManually && !empty($prev[AdsMeta::CONNECTED_KEY])) {
                Settings::set($sidCached, AdsMeta::CONNECTED_KEY, '0');
            }
            Audit::log('site.ads.update', $sidCached, 'settings', null, array_keys($adsMap));
            self::go($slug0, '/settings#ads', '广告设置已保存');
            return;
        }

        $map = [
            'site_name' => 'string',
            'site_description' => 'string',
            'locale' => 'string',
            'timezone' => 'string',
            'indexable' => 'flag',
            'seo_title' => 'string',
            'seo_description' => 'string',
            'canonical_base' => 'string',
            'default_og_image' => 'string',
            'twitter_site' => 'string',
            'robots_extra' => 'string',
            'slug_separator' => 'string',
            'slug_lowercase' => 'flag',
            'slug_max_length' => 'string',
        ];
        foreach ($map as $k => $type) {
            if (!array_key_exists($k, $post)) {
                if ($type === 'flag') {
                    Settings::set($sidCached, $k, '0');
                }
                continue;
            }
            Settings::set($sidCached, $k, $type === 'flag' ? '1' : (string) $post[$k]);
        }

        // 合规配置：分级 / 部署模式 / 地理策略。分级与部署模式组合不合法时硬拦，不静默降级。
        if (array_key_exists('rating', $post) || array_key_exists('deployment_mode', $post) || array_key_exists('geo_mode', $post)) {
            try {
                Sites::updateCompliance($sidCached, [
                    'rating' => (string) ($post['rating'] ?? $c['site']['rating'] ?? Rating::GENERAL),
                    'deployment_mode' => (string) ($post['deployment_mode'] ?? $c['site']['deployment_mode'] ?? Deployment::SAAS_SHARED),
                    'geo_mode' => (string) ($post['geo_mode'] ?? $c['site']['geo_mode'] ?? GeoPolicy::OFF),
                ]);
            } catch (ComplianceException $e) {
                self::go((string) $c['site']['slug'], '/settings#basic', '', $e->getMessage());
                return;
            }
            Audit::log('site.compliance.update', $sidCached, 'settings', null, ['rating', 'deployment_mode', 'geo_mode']);
        }

        // 合规页面正文（隐私政策 / 服务条款，portableText/HTML 字符串）
        foreach (['privacy_page', 'terms_page'] as $ck) {
            if (array_key_exists($ck, $post)) {
                Settings::set($sidCached, $ck, (string) $post[$ck]);
            }
        }

        Audit::log('site.settings.update', $sidCached, 'settings', null, array_keys($map));
        self::go((string) $c['site']['slug'], '/settings#basic', '设置已保存');
    }

    /* ---------------- Meta（Facebook）广告一键接入（OAuth） ---------------- */

    /** 发起 Facebook OAuth 授权（后台已登录；state 带站点+用户+过期时间签名） */
    public static function metaOauthStart(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $slug = (string) $c['site']['slug'];
        if (!AdsMeta::ready()) {
            self::go($slug, '/settings#ads', '', '一键接入未启用：请在 .env 配置 META_APP_ID / META_APP_SECRET');
            return;
        }
        $state = AdsMeta::makeState((string) $c['site']['id'], (string) $c['user']['id']);
        Res::redirect(AdsMeta::authorizeUrl($state, AdsMeta::redirectUri()), 302);
    }

    /** OAuth 回调：校验 state → 换令牌 → 发现 Pixel → 自动写入（多个则进选择页） */
    public static function metaOauthCallback(array $args): void
    {
        $user = Auth::requireUser();
        $uid = (string) $user['id'];
        $state = trim((string) (Req::query('state') ?? ''));
        $st = AdsMeta::parseState($state);
        if ($st === null || $st['user_id'] !== $uid) {
            throw new HttpError('授权回调无效或已过期，请重新发起一键接入', 400, 'OAUTH_STATE_INVALID');
        }
        $site = SiteContext::resolve($st['site_id'], $uid);
        $slug = (string) $site['slug'];

        $oauthErr = trim((string) (Req::query('error') ?? ''));
        if ($oauthErr !== '') {
            $desc = trim((string) (Req::query('error_description') ?? $oauthErr));
            self::go($slug, '/settings#ads', '', 'Meta 授权被取消或拒绝：' . $desc);
            return;
        }
        if (!AdsMeta::ready()) {
            self::go($slug, '/settings#ads', '', '一键接入未启用：缺少 META_APP_ID / META_APP_SECRET');
            return;
        }
        $code = trim((string) (Req::query('code') ?? ''));
        if ($code === '') {
            self::go($slug, '/settings#ads', '', '授权回调缺少 code，请重新发起一键接入');
            return;
        }
        $tok = AdsMeta::exchangeCode($code, AdsMeta::redirectUri());
        if (empty($tok['ok'])) {
            self::go($slug, '/settings#ads', '', 'Meta 令牌换取失败：' . (string) ($tok['error'] ?? '未知错误'));
            return;
        }
        $pixels = AdsMeta::discoverPixels((string) $tok['token']);
        if ($pixels === []) {
            self::go($slug, '/settings#ads', '', '未发现可用的 Meta Pixel（请确认授权账户下有 Pixel，或改用手动配置）');
            return;
        }
        if (count($pixels) === 1) {
            AdsMeta::applyConnection((string) $site['id'], $pixels[0], (string) $tok['token'], (int) ($tok['expires_in'] ?? 0));
            self::go($slug, '/settings#ads', '已一键接入 Meta Pixel：' . (string) $pixels[0]['id']);
            return;
        }
        AdsMeta::savePending((string) $site['id'], (string) $tok['token'], (int) ($tok['expires_in'] ?? 0), $pixels);
        $c = self::ctx($slug, 'settings');
        Res::html(Views::admin('ads_meta_pick', [
            'site' => $site,
            'pixels' => $pixels,
        ], $c, '选择 Meta Pixel'));
    }

    /** 多个 Pixel 时选择其一（pending 一次性暂存令牌，不进 URL） */
    public static function metaOauthPick(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $site = $c['site'];
        $slug = (string) $site['slug'];
        $sid = (string) $site['id'];
        $pending = AdsMeta::pending($sid);
        if ($pending === null) {
            self::go($slug, '/settings#ads', '', '接入会话已过期，请重新发起一键接入');
            return;
        }
        $pixelId = trim((string) (Req::body()['pixel_id'] ?? ''));
        $picked = null;
        foreach ($pending['pixels'] as $p) {
            if (is_array($p) && (string) ($p['id'] ?? '') === $pixelId) {
                $picked = $p;
                break;
            }
        }
        if ($picked === null) {
            self::go($slug, '/settings#ads', '', '请选择有效的 Meta Pixel');
            return;
        }
        AdsMeta::applyConnection($sid, $picked, (string) $pending['token'], (int) $pending['expires_in']);
        self::go($slug, '/settings#ads', '已一键接入 Meta Pixel：' . $pixelId);
    }

    /** 断开一键接入（重置 Meta 字段） */
    public static function metaOauthDisconnect(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        AdsMeta::disconnect((string) $c['site']['id']);
        self::go((string) $c['site']['slug'], '/settings#ads', '已断开 Meta 广告接入');
    }

    public static function tokenCreate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        $scopes = array_values(array_intersect(Scope::ALL, (array) ($post['scopes'] ?? [])));
        if (!$scopes) {
            self::go((string) $c['site']['slug'], '/settings#tokens', '', '至少选择一个权限范围');
            return;
        }
        $name = trim((string) ($post['name'] ?? '')) ?: '未命名令牌';
        $res = Auth::createPat((string) $c['user']['id'], $sid, $name, $scopes);
        Res::redirect('/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/settings?token=' . rawurlencode($res['token']) . '#tokens');
    }

    public static function tokenRevoke(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        Db::q('DELETE FROM api_tokens WHERE id = ? AND site_id = ?', [(string) $args['id'], (string) $c['site']['id']]);
        Audit::log('token.revoke', (string) $c['site']['id'], 'api_token', (string) $args['id']);
        self::go((string) $c['site']['slug'], '/settings#tokens', '令牌已吊销');
    }

    /* ---------------- 模板（可视化外观编辑器） ---------------- */

    public static function templates(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        $sid = (string) $c['site']['id'];
        $active = Templates::active($sid);
        $tagRow = Db::one(
            "SELECT COUNT(*) AS n FROM variants WHERE site_id = ? AND target = 'tag' AND status = 'active' AND deleted_at IS NULL",
            [$sid]
        );
        Res::html(Views::admin('templates', [
            'site' => $c['site'],
            'templates' => Templates::all($sid),
            'activeKey' => (string) $active['key'],
            'activeName' => (string) $active['name'],
            'tagCount' => (int) ($tagRow['n'] ?? 0),
        ], $c, '模板'));
    }

    public static function templateNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Res::html(Views::admin('template_edit', [
            'site' => $c['site'],
            'tpl' => [
                'id' => '',
                'name' => '新模板',
                'key' => '',
                'tokens' => Templates::defaults(),
                'css' => '',
            ],
            'slots' => Templates::SLOTS,
            'isNew' => true,
        ], $c, '新建模板'));
    }

    public static function templateEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        $sid = (string) $c['site']['id'];
        $tpl = Templates::find($sid, (string) $args['id']);
        if (!$tpl) {
            self::go((string) $c['site']['slug'], '/templates', '', '模板不存在');
            return;
        }
        Res::html(Views::admin('template_edit', [
            'site' => $c['site'],
            'tpl' => $tpl,
            'slots' => Templates::SLOTS,
            'isNew' => false,
            'aiEnabled' => Ai::enabled($sid),
            'aiReady' => Ai::ready($sid, 'styler'),
            'aiSkinRuns' => AiRuns::pendingByTarget($sid, 'tpl:' . (string) $tpl['id']),
        ], $c, '编辑模板'));
    }

    /** 表单 tokens[xxx] → 数组；空值回落原值 */
    private static function templateTokens(array $in, array $base): array
    {
        $raw = $in['tokens'] ?? [];
        return is_array($raw) ? Templates::sanitize($raw, $base) : $base;
    }

    public static function templateSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $id = trim((string) ($in['id'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        $css = (string) ($in['css'] ?? '');
        $body = (string) ($in['body'] ?? '');

        try {
            if ($id === '') {
                $tpl = Templates::create($sid, $name === '' ? '新模板' : $name, self::templateTokens($in, Templates::defaults()), $css, $body);
                self::go((string) $c['site']['slug'], '/templates/' . rawurlencode((string) $tpl['id']), '模板已创建');
                return;
            }
            $cur = Templates::find($sid, $id);
            if (!$cur) {
                self::go((string) $c['site']['slug'], '/templates', '', '模板不存在');
                return;
            }
            Templates::update($sid, $id, [
                'name' => $name,
                'tokens' => self::templateTokens($in, $cur['tokens']),
                'css' => $css,
                'body' => $body,
            ]);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/templates', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/templates/' . rawurlencode($id), '模板已保存');
    }

    public static function templateApply(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $in = Req::body();
        $id = trim((string) ($in['id'] ?? ''));
        try {
            Templates::apply((string) $c['site']['id'], $id);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/templates', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/templates', '已启用该模板');
    }

    public static function templateDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        try {
            Templates::remove($sid, (string) ($in['id'] ?? ''));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/templates', '', $e->getMessage());
            return;
        }
        $active = Templates::active($sid);
        if ((string) $active['key'] === 'default') {
            Settings::set($sid, Templates::ACTIVE_KEY, '');
        }
        self::go((string) $c['site']['slug'], '/templates', '模板已删除');
    }

    /** 标签分身：给模板里的 [[tag:ref]] 挂条件分流，不挂在某条内容上 */
    public static function templateTags(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        $sid = (string) $c['site']['id'];
        $mine = [];
        foreach (Variants::listOf($sid) as $v) {
            if (!empty($v['deleted_at'])) {
                continue;
            }
            if ((string) ($v['target'] ?? '') === 'tag') {
                $mine[] = $v;
            }
        }

        // 从模板源里扫出已经在用的标签引用，方便直接选
        // 模板里已经写好的 variant=xxx，直接给个待选清单
        $refs = [];
        foreach (Templates::all($sid) as $t) {
            $body = (string) ($t['body'] ?? '');
            if ($body === '' || !preg_match_all('/\bvariant=("?)([A-Za-z0-9_.-]+)\1/i', $body, $m)) {
                continue;
            }
            foreach ($m[2] as $ref) {
                $refs[$ref] = true;
            }
        }

        Res::html(Views::admin('template_tags', [
            'site' => $c['site'],
            'variants' => $mine,
            'refs' => array_keys($refs),
            'back' => '/templates/tags',
        ], $c, '标签分身 · 模板'));
    }

    public static function templateTagSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $back = self::safeBack($in, '/templates/tags');
        try {
            $ref = trim((string) ($in['target_ref'] ?? ''));
            if ($ref === '') {
                throw new HttpError('要填这个分身作用在哪个标签上（比如 hero）', 422);
            }

            // 替换内容：attrs 一行一个 k=v，text 换文字，html 整段换掉
            $payload = [];
            $attrs = [];
            foreach (preg_split('/\r?\n/', (string) ($in['attrs_text'] ?? '')) as $line) {
                $line = trim((string) $line);
                if ($line === '' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                if ($k !== '') {
                    $attrs[$k] = trim($v);
                }
            }
            if ($attrs !== []) {
                $payload['attrs'] = $attrs;
            }
            $text = trim((string) ($in['text'] ?? ''));
            if ($text !== '') {
                $payload['text'] = $text;
            }
            $html = trim((string) ($in['html'] ?? ''));
            if ($html !== '') {
                $payload['html'] = $html;
            }

            $conds = ['all' => []];
            if (is_array($in['cond'] ?? null)) {
                $conds = Variants::conditionsFromRows((array) $in['cond']);
            }

            Variants::create($sid, [
                'entry_id' => null,
                'target' => 'tag',
                'target_ref' => $ref,
                'name' => trim((string) ($in['name'] ?? '')),
                'priority' => (int) ($in['priority'] ?? 100),
                'status' => (string) ($in['status'] ?? 'active'),
                'is_fallback' => !empty($in['is_fallback']) ? 1 : 0,
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '标签分身已创建');
    }

    public static function templateTagToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/templates/tags');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null || (string) ($row['target'] ?? '') !== 'tag') {
            self::go((string) $c['site']['slug'], $back, '', '标签分身不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        try {
            Variants::update($sid, (string) $row['id'], ['status' => $next]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '标签分身状态已切换');
    }

    public static function templateTagDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/templates/tags');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null || (string) ($row['target'] ?? '') !== 'tag') {
            self::go((string) $c['site']['slug'], $back, '', '标签分身不存在');
            return;
        }
        try {
            Variants::remove($sid, (string) $row['id']);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '标签分身已删除');
    }

    /**
     * 实时预览：把表单里未保存的 tokens 直接套到前台模板上渲染，供 iframe 使用。
     * GET /admin/s/{site}/templates/preview?id=xxx&tokens[accent]=%23ff0000&css=...
     */
    public static function templatePreview(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'templates');
        $sid = (string) $c['site']['id'];
        $q = $_GET;
        $id = (string) ($q['id'] ?? '');
        $base = $id !== '' ? (Templates::find($sid, $id) ?? Templates::active($sid)) : Templates::active($sid);
        $tokens = self::templateTokens(['tokens' => $q['tokens'] ?? []], $base['tokens'] ?? Templates::defaults());
        $css = array_key_exists('css', $q) ? (string) $q['css'] : (string) ($base['css'] ?? '');
        $body = array_key_exists('body', $q) ? (string) $q['body'] : (string) ($base['body'] ?? '');
        $path = (string) ($q['path'] ?? '/');
        if (!str_starts_with($path, '/')) {
            $path = '/';
        }

        $out = PublicSite::build($c['site'], $path, [
            'id' => (string) ($base['id'] ?? ''),
            'key' => (string) ($base['key'] ?? 'preview'),
            'name' => (string) ($base['name'] ?? '预览'),
            'tokens' => $tokens,
            'css' => $css,
            'body' => $body,
        ]);
        Res::html($out['html'], 200);
    }

    // ------------------------------------------------------------ 动态响应

    public static function responses(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        $sid = (string) $c['site']['id'];
        $slots = ResponsePool::slots($sid);
        $ref = trim((string) (Req::query('slot') ?? ''));
        $current = $ref !== '' ? ResponsePool::slot($sid, $ref) : null;
        if ($current === null && $slots !== []) {
            $current = $slots[0];
        }
        $list = $current !== null ? ResponsePool::listOf($sid, (string) $current['id']) : [];
        $groups = $current !== null ? ResponsePool::groups((string) $current['id']) : [];
        $audit = $current !== null ? ResponsePool::audit($sid, (string) $current['id']) : null;
        // 全量流水给排查用；看报表时上面那张构成卡片的"只看真人"才是准的
        $events = ResponsePool::recentEvents($sid, 20);
        $bot = ResponsePool::botStats($sid, 7);
        Res::html(Views::admin('responses', [
            'site' => $c['site'],
            'slots' => $slots,
            'current' => $current,
            'list' => $list,
            'groups' => $groups,
            'audit' => $audit,
            'events' => $events,
            'bot' => $bot,
        ], $c, '动态响应'));
    }

    public static function responsesDocs(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Res::html(Views::admin('response_docs', [
            'site' => $c['site'],
            'catalog' => Shortcodes::catalog(),
        ], $c, '字段说明'));
    }

    public static function responseSlotCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            $slot = ResponsePool::slotCreate((string) $c['site']['id'], [
                'ref' => (string) ($in['ref'] ?? ''),
                'name' => (string) ($in['name'] ?? ''),
            ]);
        } catch (HttpError $e) {
            self::goResponses((string) $c['site']['slug'], '', '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '响应槽已创建', '');
    }

    public static function responseSlotToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $slot = ResponsePool::slot($sid, (string) $args['ref']);
        if ($slot === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应槽不存在');
            return;
        }
        $next = (string) $slot['status'] === 'active' ? 'paused' : 'active';
        Db::q('UPDATE response_slots SET status = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$next, Str::now(), (string) $slot['id'], $sid]);
        self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '槽状态已更新', '');
    }

    public static function responseSlotSeed(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $in = Req::body();
        $seeds = $in['seeds'] ?? [];
        if (!is_array($seeds)) {
            $seeds = [(string) $seeds];
        }
        try {
            ResponsePool::slotSeed((string) $c['site']['id'], (string) $args['ref'], $seeds);
        } catch (HttpError $e) {
            self::goResponses((string) $c['site']['slug'], (string) $args['ref'], '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], (string) $args['ref'], '防飘设置已保存', '');
    }

    /**
     * 响应内容：默认用表单字段拼 payload，不逼用户写 JSON。
     * 高级文本框（payload）一旦填了就整套覆盖，留给运维。
     */
    private static function payloadFromForm(array $in): string
    {
        $adv = trim((string) ($in['payload'] ?? ''));
        if ($adv !== '') {
            return $adv;
        }
        $type = strtolower(trim((string) ($in['type'] ?? 'html')));
        $asset = trim((string) ($in['payload_asset'] ?? ''));
        $url = trim((string) ($in['payload_url'] ?? ''));
        $html = (string) ($in['payload_html'] ?? '');
        $p = [];
        if ($type === 'html') {
            $p['html'] = $html;
        } else {
            if ($asset !== '') {
                $p['asset'] = $asset;
            }
            if ($url !== '') {
                $p['url'] = $url;
            }
        }
        return json_encode($p, JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /**
     * 把「一行一条」的文本解析成数组：字段=值，空行与 # 开头的行忽略。
     * 用于替换原先要求用户直接写 JSON 的输入框。
     */
    private static function payloadTextToArray(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            if ($k === '') {
                continue;
            }
            $out[$k] = trim($v);
        }
        return $out;
    }

    public static function responseCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $slotRef = (string) ($in['slot'] ?? '');
        $payload = self::payloadFromForm($in);
        try {
            $conds = Conditions::fromRequest($in);
            ResponsePool::create($sid, [
                'slot' => $slotRef,
                'type' => (string) ($in['type'] ?? 'html'),
                'name' => (string) ($in['name'] ?? ''),
                'parent_id' => (string) ($in['parent_id'] ?? ''),
                'group_key' => (string) ($in['group_key'] ?? ''),
                'priority' => (int) ($in['priority'] ?? 100),
                'weight' => (int) ($in['weight'] ?? 100),
                'is_fallback' => (int) ($in['is_fallback'] ?? 0) === 1 ? 1 : 0,
                'status' => (string) ($in['status'] ?? 'active'),
                'payload_json' => $payload !== '' ? $payload : '{}',
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::goResponses((string) $c['site']['slug'], $slotRef, '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], $slotRef, '响应已保存', '');
    }

    public static function responseToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $row = ResponsePool::get($sid, (string) $args['id']);
        if ($row === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        try {
            ResponsePool::update($sid, (string) $row['id'], ['status' => $next]);
        } catch (HttpError $e) {
            self::goResponses((string) $c['site']['slug'], '', '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], self::slotRefOf($sid, (string) $row['slot_id']), '状态已切换', '');
    }

    public static function responseDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $row = ResponsePool::get($sid, (string) $args['id']);
        if ($row === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应不存在');
            return;
        }
        ResponsePool::remove($sid, (string) $row['id']);
        self::goResponses((string) $c['site']['slug'], self::slotRefOf($sid, (string) $row['slot_id']), '响应已删除', '');
    }

    public static function responseGroupSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $slot = ResponsePool::slot($sid, (string) $args['ref']);
        if ($slot === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应槽不存在');
            return;
        }
        $in = Req::body();
        try {
            $conds = Conditions::fromRequest($in);
            ResponsePool::groupSave($sid, (string) $slot['id'], (string) ($in['key'] ?? ''), [
                'name' => (string) ($in['name'] ?? ''),
                'priority' => (int) ($in['priority'] ?? 100),
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'policy' => (string) ($in['policy'] ?? 'weighted'),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '分组已保存', '');
    }

    public static function responseGroupToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $slot = ResponsePool::slot($sid, (string) $args['ref']);
        if ($slot === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应槽不存在');
            return;
        }
        $key = (string) $args['key'];
        $groups = ResponsePool::groups((string) $slot['id']);
        $g = $groups[$key] ?? null;
        if ($g === null) {
            self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '', '分组不存在');
            return;
        }
        $next = (string) $g['status'] === 'active' ? 'paused' : 'active';
        try {
            ResponsePool::groupSave($sid, (string) $slot['id'], $key, [
                'name' => (string) $g['name'],
                'priority' => (int) $g['priority'],
                'conditions_json' => (string) $g['conditions_json'],
                'policy' => (string) ($g['policy'] ?? 'weighted'),
                'status' => $next,
            ]);
        } catch (HttpError $e) {
            self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '分组状态已切换', '');
    }

    public static function responseGroupDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $slot = ResponsePool::slot($sid, (string) $args['ref']);
        if ($slot === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应槽不存在');
            return;
        }
        ResponsePool::groupRemove($sid, (string) $slot['id'], (string) $args['key']);
        self::goResponses((string) $c['site']['slug'], (string) $slot['ref'], '分组已删除', '');
    }

    // ------------------------------------------------------------ 分类与标签

    public static function taxonomy(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'taxonomy');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('taxonomy', [
            'site' => $c['site'],
            'tree' => Taxonomy::tree($sid, 'category'),
            'categories' => Taxonomy::listOf($sid, 'category'),
            'tags' => Taxonomy::listOf($sid, 'tag'),
        ], $c, '分类与标签'));
    }

    public static function termCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'taxonomy');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            Taxonomy::create((string) $c['site']['id'], [
                'taxonomy' => (string) ($in['taxonomy'] ?? 'category'),
                'name' => (string) ($in['name'] ?? ''),
                'slug' => (string) ($in['slug'] ?? ''),
                'parent_id' => (string) ($in['parent_id'] ?? ''),
                'description' => (string) ($in['description'] ?? ''),
            ]);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/taxonomy', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/taxonomy', '已创建');
    }

    public static function termDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'taxonomy');
        Auth::assertCsrf();
        Taxonomy::remove((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/taxonomy', '已删除');
    }

    // ------------------------------------------------------------ 短链路由

    public static function routes(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'routes');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('routes', [
            'site' => $c['site'],
            'routes' => Routes::listOf($sid),
            'slots' => ResponsePool::slots($sid),
            'assets' => Asset::listOf($sid),
        ], $c, '短链路由'));
    }

    public static function routeCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'routes');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            $conds = Conditions::fromRequest($in);
            Routes::create((string) $c['site']['id'], [
                'slug' => (string) ($in['slug'] ?? ''),
                'target_type' => (string) ($in['target_type'] ?? 'slot'),
                'target_ref' => (string) ($in['target_ref'] ?? ''),
                'priority' => (int) ($in['priority'] ?? 100),
                'conditions' => ($conds['all'] ?? []) === [] ? null : json_encode($conds, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], '/routes', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/routes', '路由已保存');
    }

    public static function routeToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'routes');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $row = Routes::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], '/routes', '', '路由不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        Routes::update($sid, (string) $row['id'], ['status' => $next]);
        self::go((string) $c['site']['slug'], '/routes', '状态已切换');
    }

    public static function routeDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'routes');
        Auth::assertCsrf();
        Routes::remove((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/routes', '路由已删除');
    }

    private static function goResponses(string $siteSlug, string $slotRef, string $ok = '', string $err = ''): void
    {
        $q = [];
        if ($slotRef !== '') {
            $q[] = 'slot=' . rawurlencode($slotRef);
        }
        if ($ok !== '') {
            $q[] = 'ok=' . rawurlencode($ok);
        }
        if ($err !== '') {
            $q[] = 'err=' . rawurlencode($err);
        }
        $url = '/admin/s/' . rawurlencode($siteSlug) . '/responses';
        if ($q !== []) {
            $url .= '?' . implode('&', $q);
        }
        Res::redirect($url);
    }

    private static function slotRefOf(string $siteId, string $slotId): string
    {
        $slot = Db::one('SELECT ref FROM response_slots WHERE id = ? AND site_id = ?', [$slotId, $siteId]);
        return $slot === null ? '' : (string) $slot['ref'];
    }

    /* ---------------- 分身（条目级变体）与灵魂（条件组） ---------------- */

    /* ---------------- 分身（条目级变体）与灵魂（条件组） ---------------- */

    /** 某条内容的独立分身页：列表、配置、条件都在这一页，不再挤在条目列表下面 */
    public static function entryVariants(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $mine = [];
        foreach (Variants::listOf($sid) as $v) {
            if (!empty($v['deleted_at'])) {
                continue;
            }
            if ((string) ($v['entry_id'] ?? '') === (string) $entry['id']) {
                $mine[] = $v;
            }
        }
        Res::html(Views::admin('entry_variants', [
            'site' => $c['site'],
            'collection' => $collection,
            'entry' => $entry,
            'variants' => $mine,
            'souls' => Souls::listOf($sid),
            'back' => '/entries/' . rawurlencode((string) $entry['id']) . '/variants',
        ], $c, '分身 · ' . (string) $entry['slug']));
    }

    /** 灵魂（可复用条件组）独立页 */
    public static function soulsPage(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'souls');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('souls', [
            'site' => $c['site'],
            'souls' => Souls::listOf($sid),
            'variants' => Variants::listOf($sid),
            'back' => '/souls',
        ], $c, '灵魂 · 条件组'));
    }

    public static function variantCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $back = self::safeBack($in, '/entries?collection=' . rawurlencode((string) (Req::query('collection') ?? '')));
        try {
            $entryId = trim((string) ($in['entry_id'] ?? ''));
            if ($entryId === '') {
                throw new HttpError('请先选择要给哪条内容做分身', 422);
            }
            $entry = Entries::get($sid, $entryId);
            $collectionId = (string) $entry['collection_id'];

            // 内容：表单里填的字段优先，留空表示这一项继续用原文；只有高级模式才看 JSON
            $payload = [];
            if (is_array($in['payload'] ?? null)) {
                $fields = (array) ((Collections::get($sid, $collectionId)['fields']) ?? []);
                $payload = Variants::payloadFromFields((array) $in['payload'], $fields);
            }
            $rawText = trim((string) ($in['payload_text'] ?? ''));
            if ($rawText !== '') {
                $over = self::payloadTextToArray($rawText);
                if ($over === []) {
                    throw new HttpError('高级内容请写成「字段=值」，一行一条', 422);
                }
                $payload = array_merge($payload, $over);
            }
            $rawPayload = trim((string) ($in['payload_json'] ?? ''));
            if ($rawPayload !== '') {
                $decoded = json_decode($rawPayload, true);
                if (!is_array($decoded)) {
                    throw new HttpError('高级内容格式不对', 422);
                }
                $payload = $decoded;
            }

            // 条件：行式表单优先；高级 JSON 一旦填了，整套覆盖表单
            $conds = ['all' => []];
            if (is_array($in['cond'] ?? null)) {
                $conds = Variants::conditionsFromRows((array) $in['cond']);
            }
            if (trim((string) ($in['conditions_text'] ?? '')) !== '') {
                $conds = Conditions::fromRequest($in);
            } else {
                $rawConds = trim((string) ($in['conditions_json'] ?? ''));
                if ($rawConds !== '') {
                    $decoded = json_decode($rawConds, true);
                    if (!is_array($decoded)) {
                        throw new HttpError('高级条件格式不对', 422);
                    }
                    $conds = $decoded;
                }
            }

            $__snapData = [];
            if (is_array($in['payload'] ?? null)) {
                foreach ((array) ((Collections::get($sid, $collectionId)['fields']) ?? []) as $__f) {
                    $__s = (string) ($__f['slug'] ?? '');
                    if ($__s !== '') {
                        $__snapData[$__s] = $in['payload'][$__s] ?? '';
                    }
                }
            }
            $__inherit = [];
            if (is_array($in['inherit'] ?? null)) {
                foreach ($in['inherit'] as $__k => $__v) {
                    if (!empty($__v)) {
                        $__inherit[] = (string) $__k;
                    }
                }
            }
            if ($__snapData !== []) {
                $payload = ['__mode' => 'snapshot', 'data' => $__snapData, 'inherit' => array_values(array_unique($__inherit))];
            }
            Variants::create($sid, [
                'entry_id' => $entryId,
                'collection_id' => $collectionId,
                'target' => 'entry',
                'soul_id' => trim((string) ($in['soul_id'] ?? '')) ?: null,
                'name' => trim((string) ($in['name'] ?? '')),
                'priority' => (int) ($in['priority'] ?? 100),
                'status' => (string) ($in['status'] ?? 'active'),
                'is_fallback' => !empty($in['is_fallback']) ? 1 : 0,
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '分身已创建');
    }

    public static function variantToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '分身不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        try {
            Variants::update($sid, (string) $row['id'], ['status' => $next]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '分身状态已切换');
    }

    public static function variantDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '分身不存在');
            return;
        }
        Variants::remove($sid, (string) $row['id']);
        self::go((string) $c['site']['slug'], $back, '分身已删除');
    }

    public static function soulCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $back = self::safeBack($in, '/souls');
        try {
            $conds = ['all' => []];
            if (is_array($in['cond'] ?? null)) {
                $conds = Variants::conditionsFromRows((array) $in['cond']);
            }
            if (trim((string) ($in['conditions_text'] ?? '')) !== '') {
                $conds = Conditions::fromRequest($in);
            } else {
                $rawConds = trim((string) ($in['conditions_json'] ?? ''));
                if ($rawConds !== '') {
                    $decoded = json_decode($rawConds, true);
                    if (!is_array($decoded)) {
                        throw new HttpError('高级条件格式不对', 422);
                    }
                    $conds = $decoded;
                }
            }
            Souls::create($sid, [
                'name' => (string) ($in['name'] ?? ''),
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'note' => (string) ($in['note'] ?? ''),
                'status' => (string) ($in['status'] ?? 'active'),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '灵魂已创建');
    }

    public static function soulEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $soul = Souls::get($sid, (string) $args['id']);
        if ($soul === null) {
            self::go((string) $c['site']['slug'], '/souls', '', '受众不存在');
            return;
        }
        $opLabels = [
            'eq' => '等于', 'neq' => '不等于', 'in' => '属于其中之一', 'not_in' => '不属于',
            'contains' => '包含', 'starts_with' => '开头是', 'ends_with' => '结尾是',
            'between' => '在两个值之间', 'gt' => '大于', 'gte' => '不小于',
            'lt' => '小于', 'lte' => '不大于', 'exists' => '存在',
            'is_true' => '为真', 'is_false' => '为假',
        ];
        Res::html(Views::admin('soul_edit', [
            'site' => $c['site'], 'soul' => $soul, 'opLabels' => $opLabels, 'fields' => Context::FIELDS,
        ], $c, '编辑受众'));
    }

    public static function soulUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $id = (string) $args['id'];
        try {
            $conds = ['all' => []];
            if (is_array($in['cond'] ?? null)) {
                $conds = Variants::conditionsFromRows((array) $in['cond']);
            }
            Souls::update($sid, $id, [
                'name' => (string) ($in['name'] ?? ''),
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'status' => (string) ($in['status'] ?? 'active'),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], '/souls/' . rawurlencode($id), '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/souls', '受众已更新');
    }

    public static function soulToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/souls');
        $row = Souls::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '灵魂不存在');
            return;
        }
        try {
            Souls::toggle($sid, (string) $row['id']);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '灵魂状态已切换');
    }

    public static function soulDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/souls');
        $row = Souls::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '灵魂不存在');
            return;
        }
        Souls::remove($sid, (string) $row['id']);
        self::go((string) $c['site']['slug'], $back, '灵魂已删除');
    }

    private static function goEntries(string $siteSlug, string $collection = '', string $ok = '', string $err = ''): void
    {
        $q = [];
        if ($collection !== '') {
            $q[] = 'collection=' . rawurlencode($collection);
        }
        if ($ok !== '') {
            $q[] = 'ok=' . rawurlencode($ok);
        }
        if ($err !== '') {
            $q[] = 'err=' . rawurlencode($err);
        }
        $url = '/admin/s/' . rawurlencode($siteSlug) . '/entries';
        if ($q !== []) {
            $url .= '?' . implode('&', $q);
        }
        Res::redirect($url);
    }


    /* ============================================================
     * 块编辑器（古登堡式）+ 组件分身
     * ============================================================ */

    /** 页面编辑器：块列表 + 组件库 + 该条目的组件分身 */
    public static function entryBlocks(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        if ($entry === null) {
            self::goEntries((string) $c['site']['slug'], '', '', '内容不存在');
            return;
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $blocks = Blocks::documentOf($entry);

        $options = [];
        foreach ($blocks as $i => $b) {
            $def = Blocks::def((string) ($b['type'] ?? ''));
            $label = '第 ' . ($i + 1) . ' 块 · ' . ($def['label'] ?? (string) ($b['type'] ?? ''));
            $sum = Blocks::summary($b);
            if ($sum !== '') {
                $label .= ' · ' . $sum;
            }
            $options[] = ['id' => (string) ($b['id'] ?? ''), 'label' => $label];
        }

        $variants = [];
        foreach (Variants::listOf($sid) as $v) {
            if ((string) ($v['target'] ?? '') === 'block' && (string) ($v['entry_id'] ?? '') === (string) $entry['id']) {
                $variants[] = $v;
            }
        }

        // 条件字段：访客维度拿运行时上下文，内容维度拿组件里可能出现的字段名
        $sampleFields = [];
        foreach (array_keys(Context::collect()) as $k) {
            $sampleFields[(string) $k] = true;
        }
        foreach (['country', 'device', 'path', 'referer', 'lang', 'utm_source', 'utm_campaign', 'is_mobile', 'hour'] as $k) {
            $sampleFields[$k] = true;
        }
        unset($sampleFields['is_bot'], $sampleFields['bot_score'], $sampleFields['risk_score']);

        Res::html(Views::admin('entry_blocks', [
            'site' => $c['site'],
            'entry' => $entry,
            'collection' => $collection ?? ['slug' => '', 'name' => ''],
            'blocks' => $blocks,
            'groups' => Blocks::grouped(),
            'blockOptions' => array_values(array_filter($options, static fn($o): bool => $o['id'] !== '')),
            'variants' => $variants,
            'opLabels' => self::opLabels(),
            'sampleFields' => $sampleFields,
            'aiEnabled' => Ai::enabled($sid),
            'aiReady' => Ai::ready($sid, 'writer'),
            'aiPending' => AiRuns::pending($sid, (string) $entry['id']),
            'aiMaterials' => Ai::materials($sid),
            'aiRunsCount' => AiRuns::countByStatus($sid),
        ], $c, '页面编辑'));
    }

    /** 保存整页块结构（按表单顺序） */
    public static function entryBlocksSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $entry = Entries::get($sid, (string) $args['id']);
        if ($entry === null) {
            self::goEntries((string) $c['site']['slug'], '', '', '内容不存在');
            return;
        }
        $back = '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        $raw = is_array($in['blocks'] ?? null) ? (array) $in['blocks'] : [];
        try {
            $blocks = Blocks::normalizeDocument($raw);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        $rev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($rev === false) {
            self::go((string) $c['site']['slug'], $back, '', '这条内容刚被别人改过，刷新页面再保存');
            return;
        }
        self::go((string) $c['site']['slug'], $back, '页面已保存，共 ' . count($blocks) . ' 块');
    }

    /** 新建组件分身：target=block，target_ref=块 id */
    public static function blockVariantSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $back = self::safeBack($in, '/entries');
        try {
            $entryId = trim((string) ($in['entry_id'] ?? ''));
            $entry = $entryId !== '' ? Entries::get($sid, $entryId) : null;
            if ($entry === null) {
                throw new HttpError('先选一条内容', 422);
            }
            $back = '/entries/' . rawurlencode($entryId) . '/blocks';
            $ref = trim((string) ($in['target_ref'] ?? ''));
            if ($ref === '') {
                throw new HttpError('选一个块，分身才有地方落', 422);
            }
            $block = null;
            foreach (Blocks::documentOf($entry) as $b) {
                if ((string) ($b['id'] ?? '') === $ref) {
                    $block = $b;
                    break;
                }
            }
            if ($block === null) {
                throw new HttpError('这个块已经不在页面里了，刷新再选', 422);
            }

            // 一行一个 k=v，只收该组件认识的字段
            if (!empty($in['snapshot'])) {
                $payload = ['__mode' => 'snapshot', 'block' => [
                    'type' => (string) ($block['type'] ?? ''),
                    'data' => (array) ($block['data'] ?? []),
                    'style' => is_array($block['style'] ?? null) ? $block['style'] : [],
                ], 'inherit' => []];
            } else {
                $draft = [];
                foreach (preg_split('/\r?\n/', (string) ($in['payload_text'] ?? '')) as $line) {
                    $line = trim((string) $line);
                    if ($line === '' || !str_contains($line, '=')) {
                        continue;
                    }
                    [$k, $v] = explode('=', $line, 2);
                    $k = trim($k);
                    if ($k !== '') {
                        $draft[$k] = trim($v);
                    }
                }
                $payload = Blocks::cleanPayload($draft, (string) ($block['type'] ?? ''));
            }
            if ($payload === []) {
                throw new HttpError('至少写一个要替换的字段，比如 title=限时五折', 422);
            }

            $conds = ['all' => []];
            if (is_array($in['cond'] ?? null)) {
                $conds = Variants::conditionsFromRows((array) $in['cond']);
            }

            Variants::create($sid, [
                'entry_id' => $entryId,
                'target' => 'block',
                'target_ref' => $ref,
                'name' => trim((string) ($in['name'] ?? '')),
                'priority' => (int) ($in['priority'] ?? 100),
                'status' => (string) ($in['status'] ?? 'active'),
                'is_fallback' => !empty($in['is_fallback']) ? 1 : 0,
                'conditions_json' => json_encode($conds, JSON_UNESCAPED_UNICODE),
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '组件分身已创建');
    }

    public static function blockVariantEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        $back = '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        if ($v === null || (string) ($v['target'] ?? '') !== 'block') {
            self::go((string) $c['site']['slug'], $back, '', '版本不存在');
            return;
        }
        $payload = json_decode((string) ($v['payload_json'] ?? '{}'), true) ?: [];
        $block = null;
        if (($payload['__mode'] ?? '') === 'snapshot' && is_array($payload['block'] ?? null)) {
            $block = (array) $payload['block'];
        } else {
            foreach (Blocks::documentOf($entry) as $b) {
                if ((string) ($b['id'] ?? '') === (string) ($v['target_ref'] ?? '')) {
                    $block = $b;
                    break;
                }
            }
        }
        if ($block === null) {
            $block = ['type' => 'paragraph', 'data' => [], 'style' => []];
        }
        $col = Collections::get($sid, (string) $entry['collection_id']);
        $path = '/post/' . rawurlencode((string) $entry['slug']);
        $pat = (string) ($col['url_pattern'] ?? '');
        if ($pat !== '' && str_contains($pat, '{slug}')) {
            $path = str_replace('{slug}', rawurlencode((string) $entry['slug']), $pat);
        } elseif ((string) ($col['slug'] ?? '') === 'pages') {
            $path = '/p/' . rawurlencode((string) $entry['slug']);
        }
        Res::html(Views::admin('block_variant_edit', [
            'site' => $c['site'], 'entry' => $entry, 'variant' => $v, 'block' => $block,
            'defs' => Blocks::defs(), 'inherit' => (array) ($payload['inherit'] ?? []),
            'souls' => Souls::listOf($sid), 'soul_id' => (string) ($v['soul_id'] ?? ''),
            'previewPath' => $path,
        ], $c, '编辑版本'));
    }

    public static function blockVariantEditSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        $back = '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        if ($v === null) {
            self::go((string) $c['site']['slug'], $back, '', '版本不存在');
            return;
        }
        $in = Req::body();
        $type = (string) ($in['type'] ?? 'paragraph');
        if (Blocks::def($type) === null) {
            self::go((string) $c['site']['slug'], $back, '', '未知组件类型');
            return;
        }
        $data = Blocks::cleanPayload(is_array($in['data'] ?? null) ? (array) $in['data'] : [], $type);
        $style = Blocks::cleanStyle(is_array($in['style'] ?? null) ? (array) $in['style'] : []);
        $inheritIn = is_array($in['inherit'] ?? null) ? $in['inherit'] : [];
        $inherit = array_values(array_map('strval', array_keys(array_filter($inheritIn))));
        $payload = ['__mode' => 'snapshot', 'block' => ['type' => $type, 'data' => $data, 'style' => $style], 'inherit' => $inherit];
        $soulId = trim((string) ($in['soul_id'] ?? ''));
        Variants::update($sid, (string) $v['id'], ['payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'soul_id' => $soulId !== '' ? $soulId : null]);
        Audit::log('variant.snapshot.update', $sid, 'variant', (string) $v['id'], ['type' => $type]);
        self::go((string) $c['site']['slug'], $back, '版本已保存（快照）');
    }

    public static function blockVariantToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null || (string) ($row['target'] ?? '') !== 'block') {
            self::go((string) $c['site']['slug'], $back, '', '组件分身不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        try {
            Variants::update($sid, (string) $row['id'], ['status' => $next]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, $next === 'active' ? '组件分身已启用' : '组件分身已暂停');
    }

    public static function blockVariantDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null || (string) ($row['target'] ?? '') !== 'block') {
            self::go((string) $c['site']['slug'], $back, '', '组件分身不存在');
            return;
        }
        Variants::remove($sid, (string) $row['id']);
        self::go((string) $c['site']['slug'], $back, '组件分身已删除');
    }

    /** 条件操作符的中文标签（写库仍用英文 op） */
    private static function opLabels(): array
    {
        return [
            'eq' => '等于',
            'neq' => '不等于',
            'in' => '属于其中之一',
            'not_in' => '不属于',
            'contains' => '包含',
            'starts_with' => '开头是',
            'ends_with' => '结尾是',
            'between' => '在两个值之间',
            'gt' => '大于',
            'gte' => '不小于',
            'lt' => '小于',
            'lte' => '不大于',
            'exists' => '存在',
            'is_true' => '为真',
            'is_false' => '为假',
        ];
    }

    /* ---------------- 整页设计器 ---------------- */

    public static function pageDesigns(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('page_designs', [
            'designs' => PageDesign::listOf($sid),
        ], $c, '整页设计'));
    }

    public static function pageDesignCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $slugIn = Str::h((string) ($_POST['slug'] ?? ''));
        $nameIn = Str::h((string) ($_POST['name'] ?? ''));
        if ($slugIn === '' && $nameIn === '') {
            self::go((string) $c['site']['slug'], '/page-designs', '请填写 slug 或名称', 'error');
            return;
        }
        if (Str::slugOf($slugIn !== '' ? $slugIn : $nameIn) === PageDesign::HOME_SLUG) {
            self::go((string) $c['site']['slug'], '/page-designs', '', '首页设计请点「首页设计」入口创建');
            return;
        }
        try {
            PageDesign::create($sid, $slugIn, $nameIn);
            self::go((string) $c['site']['slug'], '/page-designs', '整页设计已创建');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/page-designs', $e->getMessage(), 'error');
        }
    }

    /** 首页设计入口：没有就建一条草稿，然后直接进编辑器 */
    public static function pageDesignHome(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $d = PageDesign::getOrCreateHome((string) $c['site']['id']);
        self::go((string) $c['site']['slug'], '/page-designs/' . $d['id'] . '/edit');
    }

    public static function pageDesignStatus(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $slug = (string) $c['site']['slug'];
        $status = (string) Req::input('status', 'draft');
        $exists = PageDesign::get((string) $args['id']);
        $isHome = $exists !== null && (string) $exists['slug'] === PageDesign::HOME_SLUG;
        try {
            PageDesign::setStatus((string) $c['site']['id'], (string) $args['id'], $status);
            self::go($slug, '/page-designs', ($isHome ? '首页设计' : '设计') . ($status === 'published' ? '已发布' : '已下线'));
        } catch (HttpError $e) {
            self::go($slug, '/page-designs', $e->getMessage(), 'error');
        }
    }

    public static function pageDesignEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $d = PageDesign::get((string) $args['id']);
        if (!$d || (string) $d['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/page-designs', '设计不存在', 'error');
            return;
        }
        Res::html(Views::admin('page_design_edit', [
            'design' => $d,
            'doc' => json_decode((string) $d['blocks_json'], true) ?: ['sections' => []],
            'settings' => json_decode((string) $d['settings_json'], true) ?: [],
            'tokens' => \Templates::SLOTS,
        ], $c, '编辑整页设计'));
    }

    public static function pageDesignSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $d = PageDesign::get((string) $args['id']);
        if (!$d || (string) $d['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/page-designs', '设计不存在', 'error');
            return;
        }
        $data = [];
        if (isset($_POST['name'])) {
            $data['name'] = Str::h((string) $_POST['name']);
        }
        if (isset($_POST['blocks_json'])) {
            $data['blocks_json'] = json_decode((string) $_POST['blocks_json'], true);
        }
        if (isset($_POST['settings_json'])) {
            $data['settings_json'] = json_decode((string) $_POST['settings_json'], true);
        }
        if (isset($_POST['status']) && in_array($_POST['status'], ['draft', 'published', 'trashed'], true)) {
            $data['status'] = $_POST['status'];
        }
        try {
            PageDesign::update((string) $args['id'], $data, (int) $d['_rev']);
            self::go((string) $c['site']['slug'], '/page-designs', '已保存');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/page-designs/' . $args['id'] . '/edit', $e->getMessage(), 'error');
        }
    }

    public static function pageDesignDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $d = PageDesign::get((string) $args['id']);
        if (!$d || (string) $d['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/page-designs', '设计不存在', 'error');
            return;
        }
        PageDesign::delete((string) $args['id']);
        self::go((string) $c['site']['slug'], '/page-designs', '已删除');
    }

    /* ---------------- 通知中心（渠道 / 投递日志 / 联系留言） ---------------- */

    public static function notifications(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $editId = trim((string) (Req::query('edit') ?? ''));
        $editChannel = $editId !== '' ? Notifications::channel($sid, $editId) : null;
        Res::html(Views::admin('notifications', [
            'site' => $c['site'],
            'channels' => Notifications::listChannels($sid, true),
            'editChannel' => $editChannel,
            'smtp' => Notifications::smtpMasked(),
            'smtpReady' => Notifications::smtpReady(),
            'deliveries' => Notifications::deliveries($sid, 30),
            'messages' => Contact::messages($sid, 30),
            'kinds' => Notifications::kindMeta(),
            'events' => Notifications::EVENTS,
            'ctx' => $c,
        ], $c, '通知中心'));
    }

    public static function notifyChannelSave(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        $post = Req::body();
        $id = trim((string) ($post['id'] ?? ''));
        $kind = strtolower(trim((string) ($post['kind'] ?? 'email')));
        if ($id !== '') {
            $existing = Notifications::channel($sid, $id);
            if ($existing === null) {
                self::go($slug, '/notifications', '', '通知渠道不存在');
                return;
            }
            $kind = (string) $existing['kind'];
        }
        $cfg = [];
        if ($kind === 'email') {
            $cfg = ['to' => (string) ($post['to'] ?? ''), 'subject_prefix' => (string) ($post['subject_prefix'] ?? '')];
        } elseif ($kind === 'webhook') {
            $cfg = ['url' => (string) ($post['url'] ?? ''), 'secret' => (string) ($post['secret'] ?? '')];
        } elseif ($kind === 'telegram') {
            $cfg = ['bot_token' => (string) ($post['bot_token'] ?? ''), 'chat_id' => (string) ($post['chat_id'] ?? '')];
        }
        $data = [
            'kind' => $kind,
            'name' => trim((string) ($post['name'] ?? '')),
            'config' => $cfg,
            'events' => (array) ($post['events'] ?? []),
            'enabled' => array_key_exists('enabled', $post) ? '1' : '0',
        ];
        try {
            if ($id === '') {
                Notifications::createChannel($sid, $data);
                Audit::log('notify.channel.create', $sid, 'notification_channel', null, ['kind' => $kind]);
                self::go($slug, '/notifications', '通知渠道已创建');
            } else {
                Notifications::updateChannel($sid, $id, $data);
                Audit::log('notify.channel.update', $sid, 'notification_channel', $id, ['kind' => $kind]);
                self::go($slug, '/notifications', '通知渠道已更新');
            }
        } catch (HttpError $e) {
            self::go($slug, '/notifications', '', '保存失败：' . $e->getMessage());
        }
    }

    public static function notifyChannelToggle(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        $ch = Notifications::channel($sid, (string) $args['id']);
        if ($ch === null) {
            self::go($slug, '/notifications', '', '通知渠道不存在');
            return;
        }
        Notifications::updateChannel($sid, (string) $args['id'], ['enabled' => $ch['enabled'] ? '0' : '1'], false);
        self::go($slug, '/notifications', $ch['enabled'] ? '渠道已停用' : '渠道已启用');
    }

    public static function notifyChannelDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        Notifications::deleteChannel($sid, (string) $args['id']);
        self::go((string) $c['site']['slug'], '/notifications', '通知渠道已删除');
    }

    public static function notifyChannelTest(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        try {
            $res = Notifications::testChannel($sid, (string) $args['id']);
            if (!empty($res['ok'])) {
                self::go($slug, '/notifications', '测试通知已发送');
            } else {
                $err = (string) ($res['delivery']['error'] ?? '未知错误');
                self::go($slug, '/notifications', '', '测试发送失败：' . $err);
            }
        } catch (HttpError $e) {
            self::go($slug, '/notifications', '', $e->getMessage());
        }
    }

    public static function notifyDeliveryRetry(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        try {
            $res = Notifications::retryDelivery($sid, (string) $args['id']);
            if (($res['status'] ?? '') === 'sent') {
                self::go($slug, '/notifications', '重发成功');
            } else {
                self::go($slug, '/notifications', '', '重发失败：' . (string) ($res['error'] ?? '未知错误'));
            }
        } catch (HttpError $e) {
            self::go($slug, '/notifications', '', $e->getMessage());
        }
    }

    public static function contactMessageStatus(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        try {
            Contact::updateStatus($sid, (string) $args['id'], (string) ($post['status'] ?? 'read'));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/notifications', '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], '/notifications', '留言状态已更新');
    }

    public static function contactMessageDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'notifications');
        Contact::delete((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/notifications', '留言已删除');
    }
}

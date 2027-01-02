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
                'title' => '建第一篇文章',
                'done' => $entries > 0,
                'desc' => $entries > 0
                    ? '已经有 ' . $entries . ' 篇文章了。'
                    : ($collections > 0
                        ? '内容类型已就绪，直接写第一篇，前台就有一个真页面。'
                        : '先定一类页面（内容类型），再写第一篇。'),
                'cta' => $collections > 0
                    ? ['label' => '写一篇内容', 'path' => '/entries/new']
                    : ['label' => '先建内容类型', 'path' => '/collections'],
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

    /**
     * 仪表盘「快速接入 Meta 广告」警示面板状态：
     * 按连接/令牌/凭据三态决定显示哪种警示与 CTA，已关闭且非强制的不再弹。
     * @return array{show:bool,kind:nonready|expired|soon|notready|connected,reason:string,cta:string,accounts:int}
     */
    public static function metaWarnState(array $site): array
    {
        $sid = (string) $site['id'];
        $base = '/admin/s/' . rawurlencode((string) $site['slug']);
        if (!class_exists('AdsMeta') || !AdsMeta::ready()) {
            // 未配 .env 凭据：强制显示（部署问题，不记忆关闭），CTA 指向部署方配置向导
            return [
                'show' => true,
                'kind' => 'notready',
                'reason' => '想让广告自动统计，需部署方一次性配置 Meta 应用。点「了解如何开启」看截图式步骤。',
                'cta' => $base . '/ads/meta/wizard',
                'accounts' => 0,
            ];
        }
        $st = AdsMeta::status($sid);
        $ts = (array) ($st['token_state'] ?? []);
        $accounts = count((array) ($st['accounts'] ?? []));
        $dismissed = (string) (Settings::all($sid)['meta_dash_dismissed'] ?? '') === '1';
        $kind = 'connected';
        $reason = 'Meta 已连接 ' . $accounts . ' 个账户。';
        $cta = $base . '/ads/meta';
        if (empty($st['connected'])) {
            $kind = 'notconnected';
            $reason = '尚未一键接入 Meta 广告，接入后转化自动双通道上报。';
            $cta = $base . '/ads/meta/oauth/start';
        } elseif (!empty($ts['expired'])) {
            $kind = 'expired';
            $reason = 'Meta 令牌已过期，CAPI 服务端转发已失效，需重新接入。';
            $cta = $base . '/ads/meta/oauth/start';
            $dismissed = false; // 过期强制显示，忽略关闭记忆
        } elseif (!empty($ts['soon'])) {
            $kind = 'soon';
            $reason = 'Meta 令牌 ' . (int) ($ts['days_left'] ?? 0) . ' 天内到期，建议尽快重新接入。';
            $cta = $base . '/ads/meta/oauth/start';
        }
        // 正常连接且非过期：尊重关闭记忆
        if ($dismissed && $kind === 'connected') {
            return ['show' => false, 'kind' => 'connected', 'reason' => '', 'cta' => $cta, 'accounts' => $accounts];
        }
        return ['show' => true, 'kind' => $kind, 'reason' => $reason, 'cta' => $cta, 'accounts' => $accounts];
    }

    /** 关闭仪表盘 Meta 警示面板（站点级记忆，仅正常态可关；过期/未配置强制显示不可关） */
    public static function dismissMetaDash(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'dashboard');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        Settings::set($sid, 'meta_dash_dismissed', '1');
        Res::json(['ok' => true]);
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
            'metaWarn' => self::metaWarnState($site),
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
        ], $c, '内容类型'));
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
                'choices' => (string) ($row['choices'] ?? ''),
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
        ], $c, '新建内容类型'));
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
        exit;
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
            self::go((string) $c['site']['slug'], '/collections', '', '内容类型标识和显示名都必须填');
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
        self::go((string) $c['site']['slug'], '/collections/' . rawurlencode((string) $created['id']), '内容类型「' . $name . '」已创建');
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
        $want = (string) ($args['collection'] ?? (Req::query('collection') ?? ''));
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
            Res::html(Views::admin('collections', ['site' => $c['site'], 'collections' => []], $c, '内容类型'));
            return;
        }
        // 文章 / 页面 独立高亮：按 collection slug 决定导航 active（WP 式两个菜单）
        $c['active'] = (($collection['slug'] ?? '') === 'pages') ? 'pages' : 'entries';
        $page = max(1, (int) (Req::query('page') ?? 1));
        $q = trim((string) (Req::query('q') ?? ''));
        $status = trim((string) (Req::query('status') ?? ''));
        if (!in_array($status, ['', 'all', 'published', 'draft', 'trashed'], true)) {
            $status = '';
        }
        $from = trim((string) (Req::query('from') ?? ''));
        $to = trim((string) (Req::query('to') ?? ''));
        $term = trim((string) (Req::query('term') ?? ''));
        $list = Entries::adminList($sid, $collection, $page, 20, $q, $status, $from, $to, $term);
        $termsMap = Taxonomy::termsForEntries($sid, array_map(static fn($e) => (string) $e['id'], $list['items']));
        $parentMap = [];
        if (($collection['slug'] ?? '') === 'pages') {
            foreach (Db::all('SELECT slug, data_json, draft_json FROM entries WHERE site_id = ? AND collection_id = ? AND deleted_at IS NULL', [$sid, (string) $collection['id']]) as $pr) {
                $pd = json_decode((string) ($pr['draft_json'] ?? 'null'), true);
                if (!is_array($pd)) {
                    $pd = json_decode((string) $pr['data_json'], true) ?: [];
                }
                $parentMap[(string) $pr['slug']] = trim((string) ($pd['parent'] ?? ''));
            }
        }
        $treeMode = (($collection['slug'] ?? '') === 'pages') && (string) (Req::query('tree') ?? '') === '1';
        $pageTree = $treeMode ? Entries::pageTree($sid, $collection, $q, $status, $from, $to, $term) : [];
        Res::html(Views::admin('entries', [
            'site' => $c['site'],
            'collection' => $collection,
            'collections' => $collections,
            'list' => $list,
            'q' => $q,
            'status' => $status,
            'from' => $from,
            'to' => $to,
            'term' => $term,
            'termsMap' => $termsMap,
            'termOptions' => Taxonomy::listOf($sid),
            'parentMap' => $parentMap,
            'treeMode' => $treeMode,
            'pageTree' => $pageTree,
            'counts' => Entries::statusCounts($sid, $collection),
            'pendingCount' => Entries::dirtyCount($sid, $collection),
            'filteredPendingCount' => Entries::dirtyCount($sid, $collection, [
                'q' => $q, 'status' => $status, 'from' => $from, 'to' => $to, 'term' => $term,
            ]),
            'home_id' => Home::currentEntryId($sid),
            'variants' => Variants::listOf($sid),
            'souls' => Souls::listOf($sid),
            'entry_titles' => self::entryTitles($sid),
            'doppel_pools' => self::doppelPools($sid),
        ], $c, (string) $collection['name']));
    }

    /** 站点内所有条目的可读标题（分身列表里要显示"给哪条内容做分身"） */
    /** 响应组摘要：本站所有投放位下的响应组（只读，建改在动态响应页） */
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
        $data['variants'] = $entry !== null
            ? self::variantBar((string) $c['site']['id'], $entry, (string) $c['site']['slug'])
            : ['total' => 0, 'items' => [], 'url' => '', 'direct' => ''];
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
        ]), $c, $entry === null ? '新建文章' : '编辑文章'), $status);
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
        // 默认编辑 = Elementor 式块编辑器（HTML 模块内提供「元素化编辑」/媒体替换）；?basic=1 才走基础字段 / SEO 表单
        $basic = (string) (Req::query('basic') ?? '') === '1' || (string) (Req::query('partial') ?? '') === '1';
        if (!$basic) {
            self::entryBlocks($args);
            return;
        }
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
        self::go((string) $c['site']['slug'], '/entries/' . rawurlencode((string) $entry['id']) . '?basic=1', $publish ? '已保存并发布' : '草稿已保存');
    }

    public static function entryPublish(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        Entries::publish($sid, (string) $entry['id']);
        $after = Entries::get($sid, (string) $entry['id']);
        $accept = (string) Req::header('accept');
        $ctype = (string) Req::header('content-type');
        if (str_contains($accept, 'json') || str_contains($ctype, 'json') || Req::header('x-elementor') !== null) {
            Res::json(['ok' => true, 'status' => 'published', 'rev' => (int) $after['rev']]);
        }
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

    /** 从回收站恢复为草稿（WP 式「还原」） */
    public static function entryRestore(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [(string) $args['id'], $sid]);
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '条目不存在');
            return;
        }
        Entries::restore($sid, (string) $entry['id']);
        $slug = (string) (Collections::get($sid, (string) $entry['collection_id'])['slug'] ?? 'posts');
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode($slug) . '&status=trashed', '已恢复为草稿');
    }

    /** 永久删除（不可恢复） */
    public static function entryForceDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [(string) $args['id'], $sid]);
        if ($entry === null) {
            self::go((string) $c['site']['slug'], '/entries', '', '条目不存在');
            return;
        }
        Entries::forceDelete($sid, (string) $entry['id']);
        $slug = (string) (Collections::get($sid, (string) $entry['collection_id'])['slug'] ?? 'posts');
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode($slug) . '&status=trashed', '已永久删除');
    }

    /** 批量操作：trash / restore / publish / unpublish / delete */
    /** 一键发布当前集合里所有「已发布但有改动」的条目 */
    public static function entriesPublishDirty(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $colSlug = trim((string) ($in['collection'] ?? 'posts'));
        $collection = Collections::get($sid, $colSlug);
        $filters = [
            'q' => trim((string) ($in['q'] ?? '')),
            'status' => trim((string) ($in['status'] ?? '')),
            'from' => trim((string) ($in['from'] ?? '')),
            'to' => trim((string) ($in['to'] ?? '')),
            'term' => trim((string) ($in['term'] ?? '')),
        ];
        $filtered = implode('', $filters) !== '';
        $n = Entries::publishDirty($sid, $collection, $filters);
        self::go(
            (string) $c['site']['slug'],
            '/entries?collection=' . rawurlencode($colSlug),
            $n > 0 ? '已发布 ' . $n . ' 条改动' . ($filtered ? '（按当前筛选）' : '') : '没有待发布的改动'
        );
    }
    public static function entriesBulk(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $action = (string) ($in['bulk_action'] ?? '');
        $colSlug = trim((string) ($in['collection'] ?? 'posts'));
        $ids = $in['ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [];
        }
        $ids = array_values(array_filter(array_map('strval', $ids), static fn($v) => $v !== ''));
        $n = 0;
        foreach ($ids as $id) {
            $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [$id, $sid]);
            if ($entry === null) {
                continue;
            }
            switch ($action) {
                case 'trash':
                    Entries::trash($sid, $id);
                    $n++;
                    break;
                case 'restore':
                    Entries::restore($sid, $id);
                    $n++;
                    break;
                case 'publish':
                    try { Entries::publish($sid, $id); $n++; } catch (\Throwable $e) {}
                    break;
                case 'unpublish':
                    try { Entries::unpublish($sid, $id); $n++; } catch (\Throwable $e) {}
                    break;
                case 'delete':
                    Entries::forceDelete($sid, $id);
                    $n++;
                    break;
            }
        }
        $label = ['trash' => '已移入回收站', 'restore' => '已恢复', 'publish' => '已发布', 'unpublish' => '已转为草稿', 'delete' => '已永久删除'][$action] ?? '已完成';
        self::go((string) $c['site']['slug'], '/entries?collection=' . rawurlencode($colSlug), $label . ($n ? '（' . $n . ' 条）' : ''));
    }

    /** 拖动改父级：设置某页面 parent（仅 pages）。POST /entries/{id}/parent（CSRF，返回 JSON） */
    public static function entrySetParent(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [(string) $args['id'], $sid]);
        if ($entry === null) {
            Res::json(['ok' => false, 'error' => '条目不存在'], 404);
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        if (($collection['slug'] ?? '') !== 'pages') {
            Res::json(['ok' => false, 'error' => '仅页面支持层级'], 422);
        }
        $in = Req::body();
        $parent = trim((string) ($in['parent'] ?? ''));
        if ($parent === (string) $entry['slug']) {
            Res::json(['ok' => false, 'error' => '不能设自己为父页面'], 422);
        }
        if ($parent !== '') {
            $ok = Db::one('SELECT 1 FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND deleted_at IS NULL', [$sid, (string) $collection['id'], $parent]);
            if ($ok === null) {
                Res::json(['ok' => false, 'error' => '父页面不存在'], 422);
            }
        }
        $base = is_array($entry['draft'] ?? null) && ($entry['draft'] ?? []) !== []
            ? $entry['draft']
            : (json_decode((string) ($entry['data_json'] ?? '{}'), true) ?: []);
        $base['parent'] = $parent;
        try {
            Entries::update($sid, $collection, (string) $entry['id'], $base, (int) ($entry['rev'] ?? 0), true);
        } catch (\Throwable $e) {
            Res::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        Res::json(['ok' => true, 'parent' => $parent]);
    }

    /** 同级排序：把某页面在同级里上移/下移（renumber sort，仅 pages）。POST /entries/{id}/move（CSRF，JSON） */
    public static function entryMove(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [(string) $args['id'], $sid]);
        if ($entry === null) {
            Res::json(['ok' => false, 'error' => '条目不存在'], 404);
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        if (($collection['slug'] ?? '') !== 'pages') {
            Res::json(['ok' => false, 'error' => '仅页面支持排序'], 422);
        }
        $dir = (string) (Req::body()['dir'] ?? '');
        if (!in_array($dir, ['up', 'down'], true)) {
            Res::json(['ok' => false, 'error' => '方向无效'], 422);
        }
        $rows = Db::all('SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND deleted_at IS NULL', [$sid, (string) $collection['id']]);
        $parentOf = [];
        $sortOf = [];
        $idOf = [];
        $revOf = [];
        $dataOf = [];
        foreach ($rows as $r) {
            $slug = (string) $r['slug'];
            $d = json_decode((string) ($r['draft_json'] ?? 'null'), true);
            if (!is_array($d)) {
                $d = json_decode((string) ($r['data_json'] ?? '{}'), true) ?: [];
            }
            $parentOf[$slug] = trim((string) ($d['parent'] ?? ''));
            $sortOf[$slug] = (int) ($d['sort'] ?? 0);
            $idOf[$slug] = (string) $r['id'];
            $revOf[$slug] = (int) ($r['rev'] ?? 0);
            $dataOf[$slug] = $d;
        }
        $self = (string) $entry['slug'];
        $parent = $parentOf[$self] ?? '';
        $sibs = [];
        foreach ($rows as $r) {
            $s = (string) $r['slug'];
            if (($parentOf[$s] ?? '') === $parent) {
                $sibs[] = $s;
            }
        }
        usort($sibs, static fn($a, $b) => (($sortOf[$a] ?? 0) <=> ($sortOf[$b] ?? 0)) ?: strcmp($a, $b));
        $idx = array_search($self, $sibs, true);
        if ($idx === false) {
            Res::json(['ok' => false, 'error' => '未找到同级'], 422);
        }
        $target = $dir === 'up' ? $idx - 1 : $idx + 1;
        if ($target < 0 || $target >= count($sibs)) {
            Res::json(['ok' => true, 'moved' => false]);
        }
        $tmp = $sibs[$idx];
        $sibs[$idx] = $sibs[$target];
        $sibs[$target] = $tmp;
        foreach ($sibs as $i => $s) {
            if (($sortOf[$s] ?? 0) !== $i) {
                $d = $dataOf[$s];
                $d['sort'] = $i;
                try {
                    Entries::update($sid, $collection, $idOf[$s], $d, $revOf[$s], true);
                } catch (\Throwable $e) {
                    // 单条失败不阻塞其余
                }
            }
        }
        Res::json(['ok' => true, 'moved' => true]);
    }

    /** 拖拽插到同级具体位置：把某页面移到目标页同级、置于其 before/after（renumber sort）。POST /entries/{id}/reorder（JSON） */
    public static function entryReorder(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [(string) $args['id'], $sid]);
        if ($entry === null) {
            Res::json(['ok' => false, 'error' => '条目不存在'], 404);
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        if (($collection['slug'] ?? '') !== 'pages') {
            Res::json(['ok' => false, 'error' => '仅页面支持排序'], 422);
        }
        $in = Req::body();
        $ref = trim((string) ($in['ref'] ?? ''));
        $pos = (string) ($in['pos'] ?? 'before');
        if (!in_array($pos, ['before', 'after'], true)) {
            $pos = 'before';
        }
        $self = (string) $entry['slug'];
        if ($ref === '' || $ref === $self) {
            Res::json(['ok' => false, 'error' => '目标无效'], 422);
        }
        $rows = Db::all('SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND deleted_at IS NULL', [$sid, (string) $collection['id']]);
        $parentOf = [];
        $sortOf = [];
        $idOf = [];
        $revOf = [];
        $dataOf = [];
        foreach ($rows as $r) {
            $slug = (string) $r['slug'];
            $d = json_decode((string) ($r['draft_json'] ?? 'null'), true);
            if (!is_array($d)) {
                $d = json_decode((string) ($r['data_json'] ?? '{}'), true) ?: [];
            }
            $parentOf[$slug] = trim((string) ($d['parent'] ?? ''));
            $sortOf[$slug] = (int) ($d['sort'] ?? 0);
            $idOf[$slug] = (string) $r['id'];
            $revOf[$slug] = (int) ($r['rev'] ?? 0);
            $dataOf[$slug] = $d;
        }
        if (!isset($parentOf[$ref])) {
            Res::json(['ok' => false, 'error' => '目标不存在'], 422);
        }
        $newParent = $parentOf[$ref];
        $sibs = [];
        foreach ($rows as $r) {
            $s = (string) $r['slug'];
            if ($s === $self) {
                continue;
            }
            if (($parentOf[$s] ?? '') === $newParent) {
                $sibs[] = $s;
            }
        }
        usort($sibs, static fn($a, $b) => (($sortOf[$a] ?? 0) <=> ($sortOf[$b] ?? 0)) ?: strcmp($a, $b));
        $ti = array_search($ref, $sibs, true);
        if ($ti === false) {
            Res::json(['ok' => false, 'error' => '目标不在同级'], 422);
        }
        $insertAt = $pos === 'before' ? $ti : $ti + 1;
        array_splice($sibs, $insertAt, 0, [$self]);
        foreach ($sibs as $i => $s) {
            $d = $dataOf[$s];
            $changed = false;
            if ($s === $self && ($parentOf[$s] ?? '') !== $newParent) {
                $d['parent'] = $newParent;
                $changed = true;
            }
            if (($sortOf[$s] ?? 0) !== $i) {
                $d['sort'] = $i;
                $changed = true;
            }
            if ($changed) {
                try {
                    Entries::update($sid, $collection, $idOf[$s], $d, $revOf[$s], true);
                } catch (\Throwable $e) {
                }
            }
        }
        Res::json(['ok' => true]);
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
        $logPage = max(1, (int) (Req::query('page') ?? 1));
        $filters = [
            'days' => $days,
            'country' => trim((string) (Req::query('country') ?? '')),
            'status' => trim((string) (Req::query('log_status') ?? '')),
            'bot' => (string) (Req::query('bot') ?? ''),
            'path' => trim((string) (Req::query('log_path') ?? '')),
              'log_tag' => trim((string) (Req::query('log_tag') ?? '')),
              'variant' => trim((string) (Req::query('log_variant') ?? '')),
          ];
        $log = Analytics::recentEvents($sid, $filters, $logPage, $limit);
        Res::html(Views::admin('analytics', [
            'site' => $c['site'],
            'summary' => Analytics::summary($sid, $days),
            'daily' => Analytics::daily($sid, $days),
            'topPaths' => Analytics::topPaths($sid, $days, 10),
            'refs' => Analytics::referrers($sid, $days, 8),
            'devices' => Analytics::devices($sid, $days),
            'crawler' => Analytics::crawlerStats($sid, $days),
            'events' => $log['items'],
            'logTotal' => $log['total'],
            'logPage' => $log['page'],
            'logPer' => $log['per'],
            'filters' => $filters,
            'countries' => Analytics::countries($sid, $days),
            'breakdown' => Analytics::eventBreakdown($sid, $days),
            'adAttribution' => Analytics::adAttribution($sid, $days, 20),
            'offsite' => Analytics::offsiteClickStats($sid, $days, 20),
            'pageHeat' => Analytics::pageHeat($sid, null, $days),
              'days' => $days,
              'limit' => $limit,
              'retentionDays' => Analytics::retentionDays($sid),
          ], $c, '访问统计'));
      }

    /** 保存访问日志保留期（0=永久；只清明细） */
    public static function analyticsRetention(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'analytics');
        Auth::assertCsrf();
        $in = Req::body();
        $days = (int) ($in['retention_days'] ?? 0);
        if (!in_array($days, [0, 30, 90, 180, 365, 730], true)) {
            $days = 0;
        }
        Analytics::setRetention((string) $c['site']['id'], $days);
        self::goAnalytics(
            (string) $c['site']['slug'],
            $days === 0 ? '已设为永久保留（不自动清理）' : '已设为保留 ' . $days . ' 天，每天自动清理一次明细'
        );
    }

    /** 手动清理 N 天前的访问日志明细 */
    public static function analyticsPrune(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'analytics');
        Auth::assertCsrf();
        $in = Req::body();
        $days = max(1, min(3650, (int) ($in['days'] ?? 90)));
        $n = Analytics::prune((string) $c['site']['id'], $days);
        self::goAnalytics((string) $c['site']['slug'], '已清理 ' . $n . ' 条 ' . $days . ' 天前的访问日志（聚合数据不受影响）');
    }

    /* ---------------- 扩展（插件） ---------------- */

    public static function plugins(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'plugins');
        $root = self::appRoot();
        Res::html(Views::admin('plugins', [
            'site' => $c['site'],
            'plugins' => PluginManager::scan($root),
            'appVersion' => PluginManager::appVersion($root),
        ], $c, '扩展'));
    }

    public static function pluginToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'plugins');
        Auth::assertCsrf();
        $in = Req::body();
        $id = trim((string) ($in['id'] ?? ''));
        $on = (string) ($in['enabled'] ?? '0') === '1';
        $url = '/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/plugins';
        try {
            PluginManager::setEnabled(self::appRoot(), $id, $on);
        } catch (HttpError $e) {
            Res::redirect($url . '?err=' . rawurlencode($e->getMessage()), 303);
            return;
        }
        Res::redirect($url . '?ok=' . rawurlencode(($on ? '已启用 ' : '已停用 ') . $id . '，下一次请求生效'), 303);
    }

    /** 应用根目录：CLI / 测试里 APP_ROOT 可能没定义 */
    private static function appRoot(): string
    {
        return defined('APP_ROOT') ? (string) APP_ROOT : dirname(__DIR__, 2);
    }
    private static function goAnalytics(string $siteSlug, string $ok = '', string $err = ''): void
    {
        $q = ['tab=log'];
        if ($ok !== '') {
            $q[] = 'ok=' . rawurlencode($ok);
        }
        if ($err !== '') {
            $q[] = 'err=' . rawurlencode($err);
        }
        Res::redirect('/admin/s/' . rawurlencode($siteSlug) . '/analytics?' . implode('&', $q), 303);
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
        $c['platform'] = AdsMeta::platformMasked();
        $c['platformEnv'] = [
            'app_id' => trim((string) Env::get('META_APP_ID', '')) !== '',
            'app_secret' => trim((string) Env::get('META_APP_SECRET', '')) !== '',
            'redirect_uri' => trim((string) Env::get('META_REDIRECT_URI', '')) !== '',
        ];
        $c['platformRole'] = Access::roleOf($sid, (string) $c['user']['id']);
        $c['canEditPlatform'] = in_array($c['platformRole'], ['owner', 'admin'], true);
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
            'platform' => $c['platform'],
            'platformEnv' => $c['platformEnv'],
            'platformRole' => $c['platformRole'],
            'canEditPlatform' => $c['canEditPlatform'],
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
                'heat_tracking_enabled' => 'flag',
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
            self::go($slug, '/ads/meta/wizard', '', '一键接入未启用：请先在「Meta 配置向导」填写 App ID / App Secret（或用 meta_platform_set 配置平台级凭据）');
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
            self::go($slug, '/ads/meta/wizard', '', '一键接入未启用：请先配置 Meta 应用 App ID / App Secret');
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

    /**
     * Meta 一键接入状态/管理页（跳转页）。
     * 展示连接状态 + 令牌有效期 + 多 Meta 账户列表（启用/停用），
     * 并挂起/发起/断开一键接入。
     */
    public static function metaStatus(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        Res::html(Views::admin('ads_meta', [
            'site' => $c['site'],
            'status' => AdsMeta::status($sid),
            'platform' => AdsMeta::platformMasked(),
            'platformEnv' => AdsMeta::envConfigured(),
            'canEditPlatform' => in_array(Access::roleOf($sid, (string) $c['user']['id']), ['owner', 'admin'], true),
            'platformRole' => Access::roleOf($sid, (string) $c['user']['id']),
            'csrf' => Auth::csrf(),
        ], $c, 'Meta 一键接入'));
    }

    /**
     * 部署方专用「Meta 应用一次性配置向导」：把建 Meta 开发者应用的截图式步骤 +
     * 可复制的 .env 配置块（自动算好的 META_REDIRECT_URI 回调地址）+ 唯一人工步骤展示出来。
     * GET /admin/s/{site}/ads/meta/wizard。
     */
    public static function metaWizard(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $redirect = AdsMeta::redirectUri();
        $envBlock = "META_APP_ID=\nMETA_APP_SECRET=\nMETA_REDIRECT_URI={$redirect}";
        $plat = AdsMeta::platformMasked();
        Res::html(Views::admin('ads_meta_wizard', [
            'site' => $c['site'],
            'ready' => AdsMeta::ready(),
            'wizard_app_ready' => AdsMeta::wizardAppReady($sid),
            'redirect' => $redirect,
            'env_block' => $envBlock,
            'platform' => $plat,
            'status' => AdsMeta::status($sid),
            'csrf' => Auth::csrf(),
        ], $c, 'Meta 应用配置向导'));
    }

    /**
     * 向导页表单保存：把 Meta 应用凭据（App ID / Secret / 可选回调）写平台级配置，
     * 替代「复制 .env 交给部署方」这一步——小白在界面直接填，保存即可。
     * POST /admin/s/{site}/ads/meta/wizard（owner/admin + CSRF）。
     */
    public static function metaWizardSave(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            self::go((string) $c['site']['slug'], '/ads/meta/wizard', '', '仅站点所有者或管理员可配置 Meta 应用');
            return;
        }
        $post = Req::body();
        // 第 1 步“我已完成”确认：不写平台凭据，只记录站点级向导状态，让用户从第 1 步进入第 2 步
        if (!empty($post['wizard_ack_app_ready'])) {
            AdsMeta::markWizardAppReady($sid);
            Audit::log('platform.meta_app.wizard_ack_app_ready', $sid, 'settings', null, ['role' => $role]);
            self::go((string) $c['site']['slug'], '/ads/meta/wizard', '已确认第 1 步，请填写 App ID / App Secret');
            return;
        }
        AdsMeta::setPlatform([
            'app_id' => (string) ($post['meta_app_id'] ?? ''),
            'app_secret' => (string) ($post['meta_app_secret'] ?? ''),
            'redirect_uri' => (string) ($post['meta_redirect_uri'] ?? ''),
        ]);
        AdsMeta::markWizardAppReady($sid);
        Audit::log('platform.meta_app.wizard_save', $sid, 'settings', null, ['role' => $role]);
        $msg = AdsMeta::ready() ? 'Meta 应用凭据已保存，可进入第 3 步一键接入' : '已保存；请确认 App ID 与 App Secret 都填写后保存';
        self::go((string) $c['site']['slug'], '/ads/meta/wizard', $msg);
    }

    /** 保存平台级 Meta 应用配置；只有 owner/admin 可改，secret 留空保持原值 */
    public static function metaPlatformSettingsSave(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            self::go((string) $c['site']['slug'], '/settings#ads', '', '仅站点所有者或管理员可修改平台级 Meta 应用配置');
            return;
        }
        $post = Req::body();
        AdsMeta::setPlatform([
            'app_id' => (string) ($post['meta_app_id'] ?? ''),
            'app_secret' => (string) ($post['meta_app_secret'] ?? ''),
            'redirect_uri' => (string) ($post['meta_redirect_uri'] ?? ''),
        ]);
        Audit::log('platform.meta_app.save', $sid, 'settings', null, ['role' => $role]);
        self::go((string) $c['site']['slug'], '/settings#ads', '平台级 Meta 应用配置已保存');
    }

    /**
     * 启用/停用单个 Meta 账户（多账户管理）。
     * 通过 POST /admin/s/{site}/ads/meta/accounts/{id}/toggle 触发，CSRF 保护。
     */
    public static function metaAccountToggle(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $acctId = (string) $args['id'];
        $acct = Ads::account($sid, $acctId, true);
        if ($acct === null) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '账户不存在');
            return;
        }
        $nowEnabled = (bool) ($acct['enabled'] ?? true);
        if ($nowEnabled) {
            Ads::disableAccount($sid, $acctId);
            self::go((string) $c['site']['slug'], '/ads/meta', '已停用账户 ' . (string) ($acct['label'] ?? $acctId));
        } else {
            // 重新启用：通过 upsertAccount 把 enabled 置 1（保留原配置）
            Ads::upsertAccount($sid, 'meta', ['enabled' => 1], $acctId);
            self::go((string) $c['site']['slug'], '/ads/meta', '已启用账户 ' . (string) ($acct['label'] ?? $acctId));
        }
    }

    /**
     * 添加一个 Meta 账户（Pixel ID + CAPI 令牌）。一个页面管理多个账户，加几个就是几行。
     * 无需 OAuth、无需申请 ads_management 权限；保存即建/更新账户并启用 CAPI + 打开广告跟踪。
     * POST /admin/s/{site}/ads/meta/manual（owner/admin + CSRF）。
     */
    public static function metaManualSave(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '仅站点所有者或管理员可配置 Meta');
            return;
        }
        $post = Req::body();
        $pixelId = trim((string) ($post['meta_pixel_id'] ?? ''));
        $token = trim((string) ($post['meta_capi_token'] ?? ''));
        if ($pixelId === '' || !preg_match('/^\d{5,20}$/', $pixelId)) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', 'Pixel ID 无效（应为数字，如 1234567890123456）');
            return;
        }
        if ($token === '') {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '请填写 CAPI 访问令牌');
            return;
        }
        $label = trim((string) ($post['meta_label'] ?? ''));
        if ($label === '') {
            $label = 'Meta Pixel ' . $pixelId;
        }
        $testCode = trim((string) ($post['meta_test_event_code'] ?? ''));
        try {
            Ads::upsertAccount($sid, 'meta', [
                'label' => $label,
                'pixel_id' => $pixelId,
                'capi_token' => $token,
                'capi_enabled' => 1,
                'test_event_code' => $testCode,
                'enabled' => 1,
            ]);
        } catch (Throwable $e) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '保存失败：' . $e->getMessage());
            return;
        }
        // 同步旧 settings（兼容旧逻辑回退）+ 打开广告跟踪，使账户即刻生效
        Settings::set($sid, 'ads_meta_pixel_id', $pixelId);
        Settings::set($sid, 'ads_meta_capi_token', $token);
        Settings::set($sid, 'ads_meta_capi_enabled', '1');
        Settings::set($sid, 'ads_tracking_enabled', '1');
        Audit::log('ads.meta.account.save', $sid, 'site_ad_accounts', null, ['pixel_id' => $pixelId]);
        self::go((string) $c['site']['slug'], '/ads/meta', '已添加 Meta 账户：Pixel ' . $pixelId . '（已启用 CAPI 与广告跟踪）');
    }

    /**
     * 删除一个 Meta 账户（多账户列表用）。
     * POST /admin/s/{site}/ads/meta/accounts/{id}/delete（owner/admin + CSRF）。
     */
    public static function metaAccountDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '仅站点所有者或管理员可删除 Meta 账户');
            return;
        }
        $acctId = (string) ($args['id'] ?? '');
        if ($acctId === '' || $acctId === 'legacy') {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '该账户不可删除');
            return;
        }
        Ads::deleteAccount($sid, $acctId);
        self::go((string) $c['site']['slug'], '/ads/meta', '已删除 Meta 账户');
    }

    /** 单个 Meta 账户编辑表单（GET）。POST 到 /ads/meta/accounts/{id}/edit 保存。 */
    public static function metaAccountEditForm(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $acctId = (string) ($args['id'] ?? '');
        $acct = $acctId !== '' ? Ads::account($sid, $acctId, true) : null;
        if ($acct === null) {
            self::go((string) $c['site']['slug'], '/ads/meta', '', '账户不存在');
            return;
        }
        Res::html(Views::admin('ads_meta_account_edit', [
            'site' => $c['site'],
            'account' => $acct,
            'cfg' => (array) ($acct['config'] ?? []),
            'csrf' => Auth::csrf(),
        ], $c, '编辑 Meta 账户'));
    }

    /**
     * 编辑一个 Meta 账户（Pixel/令牌/名称/测试码/启用）。令牌留空=保持原值。
     * POST /admin/s/{site}/ads/meta/accounts/{id}/edit（owner/admin + CSRF）。
     */
    public static function metaAccountUpdate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        $role = Access::roleOf($sid, (string) $c['user']['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            self::go($slug, '/ads/meta', '', '仅站点所有者或管理员可编辑 Meta 账户');
            return;
        }
        $acctId = (string) ($args['id'] ?? '');
        if ($acctId === '' || $acctId === 'legacy') {
            self::go($slug, '/ads/meta', '', '该账户不可编辑');
            return;
        }
        $acct = Ads::account($sid, $acctId, true);
        if ($acct === null) {
            self::go($slug, '/ads/meta', '', '账户不存在');
            return;
        }
        $post = Req::body();
        $pixelId = trim((string) ($post['meta_pixel_id'] ?? ''));
        if ($pixelId === '' || !preg_match('/^\d{5,20}$/', $pixelId)) {
            self::go($slug, '/ads/meta/accounts/' . rawurlencode($acctId) . '/edit', '', 'Pixel ID 无效（应为数字）');
            return;
        }
        $token = trim((string) ($post['meta_capi_token'] ?? ''));
        if ($token === '') {
            $token = (string) (($acct['config'] ?? [])['capi_token'] ?? ''); // 留空保持原令牌
        }
        if ($token === '') {
            self::go($slug, '/ads/meta/accounts/' . rawurlencode($acctId) . '/edit', '', '请填写 CAPI 访问令牌');
            return;
        }
        $label = trim((string) ($post['meta_label'] ?? ''));
        if ($label === '') {
            $label = 'Meta Pixel ' . $pixelId;
        }
        $testCode = trim((string) ($post['meta_test_event_code'] ?? ''));
        $enabled = array_key_exists('meta_enabled', $post)
            ? (!empty($post['meta_enabled']) ? 1 : 0)
            : (!empty($acct['enabled']) ? 1 : 0);
        Ads::upsertAccount($sid, 'meta', [
            'label' => $label,
            'pixel_id' => $pixelId,
            'capi_token' => $token,
            'capi_enabled' => 1,
            'test_event_code' => $testCode,
            'enabled' => $enabled,
        ], $acctId);
        Audit::log('ads.meta.account.update', $sid, 'site_ad_accounts', $acctId, ['pixel_id' => $pixelId]);
        self::go($slug, '/ads/meta', '已更新账户：Pixel ' . $pixelId);
    }

    /* ---------------- 广告转发渠道（DB 化） ---------------- */

    /**
     * 广告转发渠道管理页：列表 + 新建表单 + 行内编辑/删除。
     * GET /admin/s/{site}/ads/channels。渠道凭据存 DB（auth_header），不读 .env META_APP_*。
     */
    public static function adChannels(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('ads_channels', [
            'site' => $c['site'],
            'channels' => AdChannels::listOf($sid),
            'csrf' => Auth::csrf(),
        ], $c, '广告转发渠道'));
    }

    /** 新建渠道。POST /admin/s/{site}/ads/channels（CSRF）。 */
    public static function adChannelCreate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        try {
            $row = AdChannels::create($sid, [
                'name' => (string) ($post['name'] ?? ''),
                'channel_type' => (string) ($post['channel_type'] ?? 'official'),
                'platform' => (string) ($post['platform'] ?? 'meta'),
                'endpoint' => isset($post['endpoint']) ? (string) $post['endpoint'] : null,
                'auth_header' => isset($post['auth_header']) ? (string) $post['auth_header'] : null,
                'payload_json' => isset($post['payload_json']) ? (string) $post['payload_json'] : null,
                'dedup_key' => (string) ($post['dedup_key'] ?? ''),
                'enabled' => isset($post['enabled']) ? (int) $post['enabled'] : 1,
                'priority' => isset($post['priority']) ? (int) $post['priority'] : 100,
                'status' => (string) ($post['status'] ?? 'active'),
            ]);
            self::go((string) $c['site']['slug'], '/ads/channels', '渠道已创建 ' . (string) $row['id']);
        } catch (Throwable $e) {
            self::go((string) $c['site']['slug'], '/ads/channels', '', '创建渠道失败：' . $e->getMessage());
        }
    }

    /** 更新渠道。POST /admin/s/{site}/ads/channels/{id}/update（CSRF）。 */
    public static function adChannelUpdate(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $post = Req::body();
        $id = (string) $args['id'];
        $data = [];
        foreach (['name', 'channel_type', 'platform', 'endpoint', 'auth_header', 'payload_json', 'dedup_key', 'enabled', 'priority', 'status'] as $k) {
            if (isset($post[$k])) {
                $data[$k] = $post[$k];
            }
        }
        try {
            AdChannels::update($sid, $id, $data);
            self::go((string) $c['site']['slug'], '/ads/channels', '渠道已更新 ' . $id);
        } catch (Throwable $e) {
            self::go((string) $c['site']['slug'], '/ads/channels', '', '更新渠道失败：' . $e->getMessage());
        }
    }

    /** 删除渠道。POST /admin/s/{site}/ads/channels/{id}/delete（CSRF）。 */
    public static function adChannelDelete(array $args): void
    {
        Auth::assertCsrf();
        $c = self::ctx((string) $args['site'], 'settings');
        $sid = (string) $c['site']['id'];
        $id = (string) $args['id'];
        AdChannels::delete($sid, $id);
        self::go((string) $c['site']['slug'], '/ads/channels', '渠道已删除 ' . $id);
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
        Res::html(Views::admin('site_theme_edit', [
            'site' => $c['site'],
            'tpl' => [
                'id' => '',
                'name' => '新模板',
                'key' => '',
                'tokens' => Templates::defaults(),
                'css' => '',
            ],
            'slots' => \Templates::SLOTS,
            'isNew' => true,
        ], $c, '新建站点外观模板'));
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
        Res::html(Views::admin('site_theme_edit', [
            'site' => $c['site'],
            'tpl' => $tpl,
            'slots' => \Templates::SLOTS,
            'isNew' => false,
            'aiEnabled' => Ai::enabled($sid),
            'aiReady' => Ai::ready($sid, 'styler'),
            'aiSkinRuns' => AiRuns::pendingByTarget($sid, 'tpl:' . (string) $tpl['id']),
        ], $c, '编辑站点外观模板'));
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
                'parent_id' => (string) ($in['parent_id'] ?? $in['origin_id'] ?? ''),
                'group_key' => (string) ($in['group_key'] ?? $in['group'] ?? $in['pool_key'] ?? ''),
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

    /** 响应编辑页：本体/分身共用一张表单，改哪个就只动哪个 */
    public static function responseEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        $sid = (string) $c['site']['id'];
        $row = ResponsePool::get($sid, (string) $args['id']);
        if ($row === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应不存在');
            return;
        }
        $slotId = (string) $row['slot_id'];
        $origins = [];
        $kidsCount = 0;
        foreach (ResponsePool::listOf($sid, $slotId) as $r) {
            $pid = (string) ($r['parent_id'] ?? '');
            if ($pid === (string) $row['id']) {
                $kidsCount++;
            }
            if ($pid === '') {
                $origins[] = $r;
            }
        }
        $conds = json_decode((string) ($row['conditions_json'] ?? '{"all":[]}'), true);
        Res::html(Views::admin('response_edit', [
            'site' => $c['site'],
            'slot' => Db::one('SELECT * FROM response_slots WHERE id = ? AND site_id = ?', [$slotId, $sid]),
            'row' => $row,
            'origins' => $origins,
            'groups' => ResponsePool::groups($slotId),
            'kidsCount' => $kidsCount,
            'condsText' => is_array($conds) ? Conditions::toText($conds) : '',
        ], $c, '编辑响应'));
    }

    public static function responseUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'responses');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $row = ResponsePool::get($sid, (string) $args['id']);
        if ($row === null) {
            self::goResponses((string) $c['site']['slug'], '', '', '响应不存在');
            return;
        }
        $slotRef = self::slotRefOf($sid, (string) $row['slot_id']);
        $in = Req::body();
        $data = [
            'name' => (string) ($in['name'] ?? ''),
            'status' => (string) ($in['status'] ?? 'active'),
            'priority' => (int) ($in['priority'] ?? 100),
            'weight' => (int) ($in['weight'] ?? 100),
            'is_fallback' => (int) ($in['is_fallback'] ?? 0) === 1 ? 1 : 0,
            'group_key' => (string) ($in['group_key'] ?? $in['group'] ?? $in['pool_key'] ?? ''),
        ];
        if (array_key_exists('parent_id', $in) || array_key_exists('origin_id', $in)) {
            $data['parent_id'] = (string) ($in['parent_id'] ?? $in['origin_id'] ?? '');
        }
        try {
            $payload = self::payloadFromForm($in);
            if ($payload !== '') {
                $data['payload_json'] = $payload;
            }
            if ($data['is_fallback'] !== 1) {
                $conds = Conditions::fromRequest($in);
                $data['conditions_json'] = json_encode($conds, JSON_UNESCAPED_UNICODE);
            }
            ResponsePool::update($sid, (string) $row['id'], $data);
        } catch (HttpError | ConditionsException $e) {
            self::goResponses((string) $c['site']['slug'], $slotRef, '', $e->getMessage());
            return;
        }
        self::goResponses((string) $c['site']['slug'], $slotRef, '响应已更新', '');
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

    /* ---------------- 内容变体（条目级变体）与受众条件组（条件组） ---------------- */

    /* ---------------- 内容变体（条目级变体）与受众条件组（条件组） ---------------- */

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
        ], $c, '内容变体 · ' . (string) $entry['slug']));
    }

    /** 受众条件组（可复用条件组）独立页 */
    public static function soulsPage(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'souls');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('souls', [
            'site' => $c['site'],
            'souls' => Souls::listOf($sid),
            'variants' => Variants::listOf($sid),
            'back' => '/souls',
        ], $c, '受众条件组'));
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
                throw new HttpError('请先选择要给哪篇文章做内容变体', 422);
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
                'soul_id' => trim((string) ($in['soul_id'] ?? $in['audience_group_id'] ?? '')) ?: null,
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
        self::go((string) $c['site']['slug'], $back, '内容变体已创建');
    }

    public static function variantToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '内容变体不存在');
            return;
        }
        $next = (string) $row['status'] === 'active' ? 'paused' : 'active';
        try {
            Variants::update($sid, (string) $row['id'], ['status' => $next]);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '内容变体状态已切换');
    }

    public static function variantDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/entries');
        $row = Variants::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '内容变体不存在');
            return;
        }
        Variants::remove($sid, (string) $row['id']);
        self::go((string) $c['site']['slug'], $back, '内容变体已删除');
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
        self::go((string) $c['site']['slug'], $back, '受众条件组已创建');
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
            self::go((string) $c['site']['slug'], $back, '', '受众条件组不存在');
            return;
        }
        try {
            Souls::toggle($sid, (string) $row['id']);
        } catch (HttpError | ConditionsException $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        self::go((string) $c['site']['slug'], $back, '受众条件组状态已切换');
    }

    public static function soulDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $back = self::safeBack(Req::body(), '/souls');
        $row = Souls::get($sid, (string) $args['id']);
        if ($row === null) {
            self::go((string) $c['site']['slug'], $back, '', '受众条件组不存在');
            return;
        }
        Souls::remove($sid, (string) $row['id']);
        self::go((string) $c['site']['slug'], $back, '受众条件组已删除');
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
    /* ---------------- 内容变体（分身）：编辑页入口 ---------------- */

    /** 编辑页/变体页共用的「本体 + 分身」清单 */
    private static function variantBar(string $sid, ?array $entry, string $siteSlug): array
    {
        $url = '/admin/s/' . $siteSlug . '/entries/' . (string) ($entry['id'] ?? '') . '/variants';
        if ($entry === null) {
            return ['total' => 0, 'items' => [], 'url' => $url, 'direct' => '', 'entry' => '', 'new' => ''];
        }
        $soulIndex = [];
        foreach (Souls::listOf($sid) as $s) {
            $soulIndex[(string) $s['id']] = (string) $s['name'];
        }
        $items = [];
        foreach (Variants::listOf($sid, (string) $entry['id']) as $v) {
            $vid = (string) $v['id'];
            $target = (string) ($v['target'] ?? 'entry');
            $ref = (string) ($v['target_ref'] ?? '');
            $edit = $url;
            if ($target === 'entry') {
                $edit = '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'] . '/variants/' . $vid . '/edit';
            } elseif ($target === 'block' && $ref !== '') {
                $edit = '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'] . '/blocks/variants/' . $vid . '/edit';
            }
            $items[] = [
                'id' => $vid,
                'name' => (string) $v['name'],
                'status' => (string) $v['status'],
                'target' => $target,
                'soul' => $soulIndex[(string) ($v['soul_id'] ?? '')] ?? '',
                'edit' => $edit,
                'editor' => $target === 'entry' ? '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'] . '?variant=' . $vid : '',
                'preview' => $target === 'entry'
                    ? '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'] . '/variants/' . $vid . '/preview'
                    : '',
            ];
        }
        return [
            'total' => count($items),
            'items' => $items,
            'url' => $url,
            'direct' => count($items) === 1 ? (string) $items[0]['edit'] : '',
            'entry' => '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'],
            'new' => '/admin/s/' . $siteSlug . '/entries/' . (string) $entry['id'] . '/variants/new',
        ];
    }

    /** 新建内容变体（target=entry）：从编辑页直接建分身 */
    public static function entryVariantNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        if ($entry === null) {
            self::goEntries((string) $c['site']['slug'], '', '', '内容不存在');
            return;
        }
        Res::html(Views::admin('entry_variant_edit', [
            'site' => $c['site'],
            'collection' => Collections::get($sid, (string) $entry['collection_id']),
            'entry' => $entry,
            'variant' => null,
            'payload' => [],
            'souls' => Souls::listOf($sid),
            'condsText' => '',
        ], $c, '新建分身'));
    }

    public static function entryVariantCreate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $newUrl = '/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/entries/' . rawurlencode((string) ($entry['id'] ?? '')) . '/variants/new';
        if ($entry === null) {
            self::goEntries((string) $c['site']['slug'], '', '', '内容不存在');
            return;
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $in = Req::body();
        $payload = [];
        foreach ((array) ($collection['fields'] ?? []) as $f) {
            $slug = (string) ($f['slug'] ?? '');
            if ($slug === '' || !array_key_exists('pv_' . $slug, $in)) {
                continue;
            }
            $val = trim((string) $in['pv_' . $slug]);
            if ($val !== '') {
                $payload[$slug] = $val;
            }
        }
        $adv = trim((string) ($in['payload_json'] ?? ''));
        if ($adv !== '') {
            $decoded = json_decode($adv, true);
            if (!is_array($decoded)) {
                Res::redirect($newUrl . '?err=' . rawurlencode('高级 JSON 不是合法对象'), 303);
                return;
            }
            $payload = $decoded;
        }
        $data = [
            'entry_id' => (string) $entry['id'],
            'collection_id' => (string) $entry['collection_id'],
            'target' => 'entry',
            'name' => (string) ($in['name'] ?? ''),
            'priority' => (int) ($in['priority'] ?? 100),
            'status' => (string) ($in['status'] ?? 'active'),
            'soul_id' => (string) ($in['soul_id'] ?? ''),
            'payload_json' => $payload,
            'conditions_json' => ['all' => []],
        ];
        if ((string) ($in['soul_id'] ?? '') === '' && trim((string) ($in['conditions_text'] ?? '')) !== '') {
            try {
                $data['conditions_json'] = Conditions::fromRequest($in);
            } catch (HttpError | ConditionsException $e) {
                Res::redirect($newUrl . '?err=' . rawurlencode($e->getMessage()), 303);
                return;
            }
        }
        try {
            $v = Variants::create($sid, $data);
        } catch (HttpError | ConditionsException $e) {
            Res::redirect($newUrl . '?err=' . rawurlencode($e->getMessage()), 303);
            return;
        }
        Res::redirect(
            '/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/entries/' . rawurlencode((string) $entry['id'])
            . '/variants/' . rawurlencode((string) $v['id']) . '/edit?ok=' . rawurlencode('分身已创建，可继续改内容'),
            303
        );
    }
    /** 编辑内容变体的内容（target=entry：覆盖整篇字段） */
    public static function entryVariantEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        if ($entry === null || $v === null || (string) $v['entry_id'] !== (string) $entry['id']) {
            self::goEntries((string) $c['site']['slug'], '', '', '变体不存在');
            return;
        }
        if ((string) ($v['target'] ?? 'entry') !== 'entry') {
            Res::redirect('/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/entries/' . rawurlencode((string) $entry['id']) . '/variants', 303);
            return;
        }
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $payload = json_decode((string) ($v['payload_json'] ?? '{}'), true);
        Res::html(Views::admin('entry_variant_edit', [
            'site' => $c['site'],
            'collection' => $collection,
            'entry' => $entry,
            'variant' => $v,
            'payload' => is_array($payload) ? $payload : [],
            'souls' => Souls::listOf($sid),
            'condsText' => Conditions::toText(Variants::conditions($v)),
        ], $c, '编辑分身'));
    }

    public static function entryVariantEditSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        $back = '/admin/s/' . rawurlencode((string) $c['site']['slug']) . '/entries/' . rawurlencode((string) ($entry['id'] ?? '')) . '/variants/' . rawurlencode((string) ($v['id'] ?? '')) . '/edit';
        if ($entry === null || $v === null || (string) $v['entry_id'] !== (string) $entry['id']) {
            self::goEntries((string) $c['site']['slug'], '', '', '变体不存在');
            return;
        }
        $in = Req::body();
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $payload = json_decode((string) ($v['payload_json'] ?? '{}'), true);
        $payload = is_array($payload) ? $payload : [];
        // 字段留空 = 不覆盖（沿用本体）；填了 = 该字段用分身的内容
        foreach ((array) ($collection['fields'] ?? []) as $f) {
            $slug = (string) ($f['slug'] ?? '');
            if ($slug === '' || !array_key_exists('pv_' . $slug, $in)) {
                continue;
            }
            $val = trim((string) $in['pv_' . $slug]);
            if ($val === '') {
                unset($payload[$slug]);
            } else {
                $payload[$slug] = $val;
            }
        }
        $adv = trim((string) ($in['payload_json'] ?? ''));
        if ($adv !== '') {
            $decoded = json_decode($adv, true);
            if (!is_array($decoded)) {
                Res::redirect($back . '?err=' . rawurlencode('高级 JSON 不是合法对象'), 303);
                return;
            }
            $payload = $decoded;
        }
        $data = [
            'name' => (string) ($in['name'] ?? ''),
            'priority' => (int) ($in['priority'] ?? 100),
            'status' => (string) ($in['status'] ?? 'active'),
            'soul_id' => (string) ($in['soul_id'] ?? ''),
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ((string) ($in['soul_id'] ?? '') === '' && trim((string) ($in['conditions_text'] ?? '')) !== '') {
            try {
                $data['conditions_json'] = json_encode(Conditions::fromRequest($in), JSON_UNESCAPED_UNICODE);
            } catch (HttpError | ConditionsException $e) {
                Res::redirect($back . '?err=' . rawurlencode($e->getMessage()), 303);
                return;
            }
        }
        try {
            Variants::update($sid, (string) $v['id'], $data);
        } catch (HttpError $e) {
            Res::redirect($back . '?err=' . rawurlencode($e->getMessage()), 303);
            return;
        }
        Res::redirect($back . '?ok=' . rawurlencode('分身已保存（下一次受众命中生效）'), 303);
    }

    /** 编辑器以分身身份保存：把块文档写回变体内容（payload body + _blocks） */
    public static function entryVariantBlocksSave(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        }
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        if ($entry === null || $v === null || (string) $v['entry_id'] !== (string) $entry['id']) {
            self::jsonError('变体不存在', 404, 'NOT_FOUND');
        }
        $in = Req::body();
        if (!array_key_exists('doc', $in) && !array_key_exists('blocks', $in) && !array_key_exists('blocks_json', $in)) {
            self::jsonError('缺少 doc 或 blocks', 422, 'DOC_REQUIRED');
        }
        try {
            [$blocks] = self::entryBlocksFromPayload($in, true);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        }
        $html = Blocks::renderDocument($blocks, Context::collect($c['site']), $sid, (string) $entry['id']);
        $payload = json_decode((string) ($v['payload_json'] ?? '{}'), true);
        $payload = is_array($payload) ? $payload : [];
        $payload['body'] = $html;
        $payload['_blocks'] = $blocks;
        try {
            Variants::update($sid, (string) $v['id'], ['payload_json' => $payload]);
        } catch (HttpError | ConditionsException $e) {
            self::jsonError($e->getMessage(), $e->status ?? 422, 'SAVE_FAILED');
        }
        self::jsonOk(['ok' => true, 'blocks' => count($blocks), 'updated_at' => Str::now()]);
    }
    /** 分身预览：把变体套到本体上渲染正文（仅整篇变体） */
    public static function entryVariantPreview(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'entries');
        $sid = (string) $c['site']['id'];
        $entry = Entries::get($sid, (string) $args['id']);
        $v = Variants::get($sid, (string) $args['vid']);
        if ($entry === null || $v === null || (string) $v['entry_id'] !== (string) $entry['id']) {
            Res::html('<!doctype html><meta charset="utf-8"><p>变体不存在</p>', 404);
            return;
        }
        // 走真实渲染通道：/preview/{site}{publicUrl} + 签名 overrides 强制这个分身，
        // 主题 CSS / 模板 / 布局都和线上一致，不再拼裸 HTML。
        $collection = Collections::get($sid, (string) $entry['collection_id']);
        $publicUrl = '/post/' . rawurlencode((string) $entry['slug']);
        $pat = (string) ($collection['url_pattern'] ?? '');
        if ($pat !== '' && str_contains($pat, '{slug}')) {
            $publicUrl = str_replace('{slug}', rawurlencode((string) $entry['slug']), $pat);
        } elseif ((string) ($collection['slug'] ?? '') === 'pages') {
            $publicUrl = '/p/' . rawurlencode((string) $entry['slug']);
        }
        Res::redirect(Preview::urlFor($c['site'], $publicUrl, ['variant' => (string) $v['id']]), 303);
    }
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
        // ?variant={vid}：以这个分身的身份打开编辑器（内容来自变体覆盖，保存写回变体）
        $variantId = trim((string) (Req::query('variant') ?? ''));
        $editVariant = null;
        if ($variantId !== '') {
            $v = Variants::get($sid, $variantId);
            if ($v !== null && (string) $v['entry_id'] === (string) $entry['id'] && (string) ($v['target'] ?? 'entry') === 'entry') {
                $editVariant = $v;
            }
        }
        $working = $entry;
        $blocks = [];
        if ($editVariant !== null) {
            $payload = json_decode((string) ($editVariant['payload_json'] ?? '{}'), true);
            $payload = is_array($payload) ? $payload : [];
            $working['data'] = array_merge((array) $entry['data'], $payload);
            $working['draft'] = [];
            if (is_array($payload['_blocks'] ?? null)) {
                $blocks = $payload['_blocks'];
            }
        } else {
            $blocks = Blocks::documentOf($entry);
        }
        if ($blocks === []) {
            $legacy = self::legacyEntryBlocks($working, $collection);
            if ($legacy === null) {
                // 旧版 body 无法无损转成块（如含 variant-slot）：回落基础字段表单，避免空白画布
                self::renderEntryEdit($c, $collection, $entry, $entry['draft'] ?: $entry['data'], null);
                return;
            }
            $blocks = $legacy;
        }
        $doc = ElementDocument::fromEntryBlocks($blocks);
        $base = '/admin/s/' . rawurlencode((string) $c['site']['slug']);
        $publicUrl = '/post/' . rawurlencode((string) $entry['slug']);
        $pat = (string) ($collection['url_pattern'] ?? '');
        if ($pat !== '' && str_contains($pat, '{slug}')) {
            $publicUrl = str_replace('{slug}', rawurlencode((string) $entry['slug']), $pat);
        } elseif ((string) ($collection['slug'] ?? '') === 'pages') {
            $publicUrl = '/p/' . rawurlencode((string) $entry['slug']);
        }
        // 画布预览 iframe 走受控 /preview/{site_slug}{publicUrl}：带登录态 + 明确站点上下文，
        // 避免直接打公网 /post/{slug} 在非同主域/租户/域名未绑定时命中错站或 404 导致「预览错乱」。
        // ?entry_preview={id} 让预览读到正在编辑的草稿（所见即所得），而非只读已发布内容。
        $previewPath = $editVariant !== null
            ? Preview::urlFor($c['site'], $publicUrl, ['variant' => (string) $editVariant['id']])
            : '/preview/' . rawurlencode((string) $c['site']['slug']) . $publicUrl . '?entry_preview=' . rawurlencode((string) $entry['id']);
        $entryTitle = (string) ($working['data']['title'] ?? $entry['slug']);
        $colSlugBack = (string) ($collection['slug'] ?? 'posts');
        $editLabel = $colSlugBack === 'pages' ? '编辑页面' : '编辑文章';
        if ($editVariant !== null) {
            $editLabel = '编辑分身';
            $entryTitle = (string) $editVariant['name'];
        }
        $saveUrl = $editVariant !== null
            ? $base . '/entries/' . rawurlencode((string) $entry['id']) . '/variants/' . rawurlencode((string) $editVariant['id']) . '/blocks'
            : $base . '/entries/' . rawurlencode((string) $entry['id']) . '/blocks';
        $backUrl = $editVariant !== null
            ? $base . '/entries/' . rawurlencode((string) $entry['id']) . '/variants/' . rawurlencode((string) $editVariant['id']) . '/edit'
            : $base . '/entries?collection=' . rawurlencode($colSlugBack);
        Res::html(Views::admin('elementor_editor', [
            'mode' => 'entry_blocks',
            'entity' => $entry,
            'editVariant' => $editVariant !== null ? ['id' => (string) $editVariant['id'], 'name' => (string) $editVariant['name']] : null,
            'variants' => self::variantBar($sid, $entry, (string) $c['site']['slug']),
            'doc' => $doc,
            'settings' => [],
            'tokens' => DesignTokens::resolve($sid, []),
            'rev' => (int) $entry['rev'],
            'saveUrl' => $saveUrl,
            'publishUrl' => $editVariant !== null ? '' : $base . '/entries/' . rawurlencode((string) $entry['id']) . '/publish',
            'renderUrl' => $base . '/elementor/render',
            'configUrl' => $base . '/elementor/config',
            'previewUrl' => $previewPath,
            'revisionsUrl' => $base . '/elementor/revisions',
            'backUrl' => $backUrl,
            'title' => $editLabel . ' · ' . $entryTitle,
            'csrf' => Auth::csrf(),
            'canPublish' => $editVariant === null,
            'previewUrls' => ['desktop' => $previewPath, 'tablet' => $previewPath, 'mobile' => $previewPath, 'entry' => $previewPath],
            'context' => ['entry_id' => (string) $entry['id']],
            'site' => $c['site'],
            'templateMeta' => null,
        ], $c, '编辑文章'));
    }

    /**
     * 旧版条目正文 → 初始块文档（仅用于打开编辑器时展示，保存后写入 _blocks）。
     * string HTML → 单个 html 块；portableText 数组 → 映射为基础块；
     * 含 variant-slot 等无法静态转换的 → 返回 null（上层回落基础字段表单）。
     */
    private static function legacyEntryBlocks(array $entry, array $collection): ?array
    {
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        $draft = is_array($entry['draft'] ?? null) ? $entry['draft'] : [];
        $body = array_key_exists('body', $draft) ? $draft['body'] : ($data['body'] ?? null);
        if ($body === null || $body === '') {
            return [];
        }
        if (is_string($body)) {
            $blk = Blocks::normalize(['id' => 'blk_legacy', 'type' => 'html', 'data' => ['html' => $body]]);
            return $blk === null ? null : [$blk];
        }
        if (!is_array($body)) {
            return [];
        }
        $out = [];
        $n = 0;
        $nextId = static function (string $type) use (&$n): string {
            $n++;
            return 'blk_legacy_' . $type . '_' . $n;
        };
        $textOf = static function ($v): string {
            if (is_string($v)) {
                return $v;
            }
            if (is_array($v)) {
                $parts = [];
                foreach ($v as $x) {
                    if (is_string($x)) {
                        $parts[] = $x;
                    } elseif (is_array($x) && isset($x['text']) && is_scalar($x['text'])) {
                        $parts[] = (string) $x['text'];
                    }
                }
                return implode(' ', $parts);
            }
            return is_scalar($v) ? (string) $v : '';
        };
        foreach ($body as $item) {
            if (is_string($item)) {
                if (trim($item) !== '') {
                    $b = Blocks::normalize(['id' => $nextId('p'), 'type' => 'paragraph', 'data' => ['text' => $item]]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                }
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $type = strtolower((string) ($item['type'] ?? 'paragraph'));
            if ($type === 'variant-slot') {
                return null;
            }
            switch ($type) {
                case 'h1':
                case 'h2':
                case 'h3':
                case 'h4':
                case 'heading':
                    $level = $type === 'h3' ? '3' : ($type === 'h4' ? '4' : '2');
                    $text = $textOf($item['text'] ?? ($item['content'] ?? ''));
                    if (trim($text) === '') {
                        break;
                    }
                    $b = Blocks::normalize(['id' => $nextId('heading'), 'type' => 'heading', 'data' => ['text' => $text, 'level' => $level]]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                case 'quote':
                case 'blockquote':
                    $text = $textOf($item['text'] ?? ($item['quote'] ?? ''));
                    if (trim($text) === '') {
                        break;
                    }
                    $b = Blocks::normalize(['id' => $nextId('quote'), 'type' => 'quote', 'data' => ['text' => $text]]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                case 'ul':
                case 'ol':
                case 'list':
                    $rawItems = $item['items'] ?? ($item['list'] ?? []);
                    $listItems = [];
                    if (is_array($rawItems)) {
                        foreach ($rawItems as $li) {
                            $t = $textOf($li);
                            if (trim($t) !== '') {
                                $listItems[] = ['text' => $t];
                            }
                        }
                    }
                    if ($listItems === []) {
                        break;
                    }
                    $b = Blocks::normalize(['id' => $nextId('list'), 'type' => 'list', 'data' => ['ordered' => $type === 'ol', 'items' => $listItems]]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                case 'image':
                case 'media':
                    $src = (string) ($item['src'] ?? ($item['url'] ?? ''));
                    if ($src === '') {
                        break;
                    }
                    $b = Blocks::normalize(['id' => $nextId('image'), 'type' => 'image', 'data' => [
                        'src' => $src, 'alt' => $textOf($item['alt'] ?? ''), 'caption' => $textOf($item['caption'] ?? ''),
                    ]]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                case 'hr':
                case 'divider':
                    $b = Blocks::normalize(['id' => $nextId('divider'), 'type' => 'divider', 'data' => ['style' => 'line']]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                case 'code':
                case 'pre':
                    $code = (string) ($item['text'] ?? ($item['code'] ?? ''));
                    if (trim($code) === '') {
                        break;
                    }
                    $b = Blocks::normalize(['id' => $nextId('html'), 'type' => 'html', 'data' => ['html' => '<pre>' . htmlspecialchars($code, ENT_QUOTES) . '</pre>']]);
                    if ($b !== null) {
                        $out[] = $b;
                    }
                    break;
                default:
                    $text = $textOf($item['text'] ?? ($item['content'] ?? ''));
                    if (trim($text) !== '') {
                        $b = Blocks::normalize(['id' => $nextId('p'), 'type' => 'paragraph', 'data' => ['text' => $text]]);
                        if ($b !== null) {
                            $out[] = $b;
                        }
                    }
            }
        }
        return $out;
    }

    /** 保存整页块结构（按表单顺序） */
    public static function entryBlocksSave(array $args): void
    {
        if (self::expectsJson()) {
            try {
                $c = self::elementorCtx((string) $args['site']);
                Auth::assertCsrf();
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
            $sid = (string) $c['site']['id'];
            $entryId = (string) $args['id'];
            try {
                $entry = Entries::get($sid, $entryId);
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
            $in = Req::body();
            $revRaw = $in['_rev'] ?? ($in['rev'] ?? null);
            if (!is_numeric($revRaw)) {
                self::jsonError('缺少 rev', 422, 'REV_REQUIRED');
            }
            $rev = (int) $revRaw;
            if ($rev !== (int) $entry['rev']) {
                self::jsonError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT', ['rev' => (int) $entry['rev']]);
            }
            if (!array_key_exists('doc', $in) && !array_key_exists('blocks_json', $in) && !array_key_exists('blocks', $in)) {
                self::jsonError('缺少 doc 或 blocks', 422, 'DOC_REQUIRED');
            }
            try {
                [$blocks, $snapshot] = self::entryBlocksFromPayload($in, true);
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
            $newRev = Blocks::saveDocument($sid, $entry, $blocks);
            if ($newRev === false) {
                $fresh = Entries::get($sid, $entryId);
                self::jsonError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT', ['rev' => (int) $fresh['rev']]);
            }
            ElementRevisions::record($sid, 'entry_blocks', $entryId, (int) $newRev, $snapshot, [], 'update');
            $fresh = Entries::get($sid, $entryId);
            self::jsonOk([
                'rev' => (int) $newRev,
                'updated_at' => (string) ($fresh['updated_at'] ?? ''),
                'blocks' => count($blocks),
            ]);
            return;
        }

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
        if (isset($in['_rev']) && is_numeric($in['_rev']) && (int) $in['_rev'] !== (int) $entry['rev']) {
            self::go((string) $c['site']['slug'], $back, '', '这条内容刚被别人改过，刷新页面再保存');
            return;
        }
        try {
            [$blocks, $snapshot] = self::entryBlocksFromPayload($in, false);
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], $back, '', $e->getMessage());
            return;
        }
        $rev = Blocks::saveDocument($sid, $entry, $blocks);
        if ($rev === false) {
            self::go((string) $c['site']['slug'], $back, '', '这条内容刚被别人改过，刷新页面再保存');
            return;
        }
        ElementRevisions::record($sid, 'entry_blocks', (string) $entry['id'], (int) $rev, $snapshot, [], 'update');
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
        $soulId = trim((string) ($in['soul_id'] ?? $in['audience_group_id'] ?? ''));
        Variants::update($sid, (string) $v['id'], ['payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'soul_id' => $soulId !== '' ? $soulId : null]);
        Audit::log('variant.snapshot.update', $sid, 'variant', (string) $v['id'], ['type' => $type]);
        self::go((string) $c['site']['slug'], $back, '内容变体已保存（快照）');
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
        self::pageDesignEdit(['site' => (string) $args['site'], 'id' => (string) $d['id']]);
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
        $doc = json_decode((string) $d['blocks_json'], true);
        if (!is_array($doc) || $doc === []) {
            $doc = ['version' => 2, 'sections' => []];
        }
        $settings = json_decode((string) $d['settings_json'], true);
        $isHome = (string) ($d['slug'] ?? '') === PageDesign::HOME_SLUG;
        $base = '/admin/s/' . rawurlencode((string) $c['site']['slug']);
        $designName = html_entity_decode((string) ($d['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        Res::html(Views::admin('elementor_editor', [
            'mode' => 'page_design',
            'entity' => $d,
            'doc' => $doc,
            'settings' => is_array($settings) ? $settings : [],
            'tokens' => DesignTokens::resolve($sid, is_array($settings) ? $settings : []),
            'rev' => (int) $d['_rev'],
            'saveUrl' => $base . '/page-designs/' . rawurlencode((string) $d['id']),
            'renderUrl' => $base . '/elementor/render',
            'configUrl' => $base . '/elementor/config',
            'previewUrl' => $isHome ? '/' : '/design/' . rawurlencode((string) $d['slug']),
            'revisionsUrl' => $base . '/elementor/revisions',
            'backUrl' => $base . '/page-designs',
            'title' => ($isHome ? '首页设计' : '整页设计') . ($designName !== '' ? ' · ' . $designName : ''),
            'csrf' => Auth::csrf(),
            'canPublish' => true,
            'previewUrls' => [],
            'context' => [],
            'site' => $c['site'],
            'templateMeta' => null,
        ], $c, $isHome ? '首页设计' : '编辑整页设计'));
    }

    public static function pageDesignSave(array $args): void
    {
        if (self::expectsJson()) {
            try {
                $c = self::elementorCtx((string) $args['site']);
                Auth::assertCsrf();
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
            $sid = (string) $c['site']['id'];
            $d = PageDesign::get((string) $args['id']);
            if (!$d || (string) $d['site_id'] !== $sid) {
                self::jsonError('设计不存在', 404, 'NOT_FOUND');
            }
            $in = Req::body();
            $revRaw = $in['_rev'] ?? ($in['rev'] ?? null);
            if (!is_numeric($revRaw)) {
                self::jsonError('缺少 _rev', 422, 'REV_REQUIRED');
            }
            $rev = (int) $revRaw;
            if ($rev !== (int) $d['_rev']) {
                self::jsonError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT', ['rev' => (int) $d['_rev']]);
            }
            try {
                $data = self::pageDesignPayload($in);
                $updated = PageDesign::update((string) $args['id'], $data, $rev);
            } catch (HttpError $e) {
                $extra = [];
                if ($e->status === 409) {
                    $fresh = PageDesign::get((string) $args['id']);
                    $extra['rev'] = (int) ($fresh['_rev'] ?? $rev);
                }
                self::jsonError($e->getMessage(), $e->status, $e->errorCode ?: 'BAD_REQUEST', $extra);
            } catch (Throwable $e) {
                Log::error('page_design_save_failed', ['msg' => $e->getMessage()]);
                self::jsonError('保存失败，请稍后重试', 500, 'INTERNAL');
            }
            self::jsonOk([
                'rev' => (int) $updated['_rev'],
                'updated_at' => (string) ($updated['updated_at'] ?? ''),
            ]);
            return;
        }

        $c = self::ctx((string) $args['site'], 'settings');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $d = PageDesign::get((string) $args['id']);
        if (!$d || (string) $d['site_id'] !== $sid) {
            self::go((string) $c['site']['slug'], '/page-designs', '设计不存在', 'error');
            return;
        }
        $in = Req::body();
        $rev = isset($in['_rev']) && is_numeric($in['_rev']) ? (int) $in['_rev'] : (int) $d['_rev'];
        try {
            $data = self::pageDesignPayload($in);
            PageDesign::update((string) $args['id'], $data, $rev);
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

    /* ============================================================
     * Elementor 统一编辑器 JSON 端点与保存契约
     * ============================================================ */

    private static function expectsJson(): bool
    {
        if ((string) (Req::header('x-elementor') ?? '') === '1') {
            return true;
        }
        $accept = (string) (Req::header('accept') ?? '');
        if (stripos($accept, 'application/json') !== false) {
            return true;
        }
        $ctype = (string) (Req::header('content-type') ?? '');
        return stripos($ctype, 'application/json') !== false;
    }

    private static function jsonOk(array $data): never
    {
        Res::json(array_merge(['ok' => true], $data));
    }

    private static function jsonError(string $message, int $status = 400, string $code = 'BAD_REQUEST', array $extra = []): never
    {
        Res::json(array_merge(['ok' => false, 'error' => $message, 'code' => $code], $extra), $status);
    }

    private static function jsonHttpError(HttpError $e): never
    {
        self::jsonError($e->getMessage(), $e->status, $e->errorCode ?: 'BAD_REQUEST');
    }

    /**
     * JSON 端点的鉴权 + 站点归属/权限上下文；未登录 401、无权 403，均返回 JSON。
     */
    private static function elementorCtx(string $siteSlug): array
    {
        $user = Auth::user();
        if ($user === null) {
            self::jsonError('未登录', 401, 'UNAUTHENTICATED');
        }
        try {
            $site = SiteContext::resolve($siteSlug, (string) $user['id']);
        } catch (HttpError $e) {
            if ($e->status === 404) {
                self::jsonError('站点不存在或无权访问', 403, 'FORBIDDEN');
            }
            self::jsonHttpError($e);
        }
        try {
            Access::guardSite((string) $site['id'], $user);
        } catch (AccessException $e) {
            self::jsonError($e->getMessage(), 403, 'ACCESS_DENIED');
        }
        return ['user' => $user, 'site' => $site];
    }

    /** pageDesignSave 的 JSON/表单通用载荷解析 */
    private static function pageDesignPayload(array $in): array
    {
        $data = [];
        if (array_key_exists('name', $in)) {
            $data['name'] = (string) $in['name'];
        }
        $doc = null;
        if (array_key_exists('doc', $in)) {
            $doc = $in['doc'];
        } elseif (array_key_exists('blocks_json', $in)) {
            $doc = $in['blocks_json'];
        }
        if ($doc !== null) {
            if (is_string($doc)) {
                $decoded = json_decode($doc, true);
                if (!is_array($decoded)) {
                    throw new HttpError('文档 JSON 不合法', 422, 'INVALID_DOC');
                }
                $doc = $decoded;
            }
            if (!is_array($doc)) {
                throw new HttpError('文档必须是对象', 422, 'INVALID_DOC');
            }
            $data['blocks_json'] = $doc;
        }
        $settings = null;
        if (array_key_exists('settings', $in)) {
            $settings = $in['settings'];
        } elseif (array_key_exists('settings_json', $in)) {
            $settings = $in['settings_json'];
        }
        if ($settings !== null) {
            if (is_string($settings)) {
                $decoded = json_decode($settings, true);
                if (!is_array($decoded)) {
                    throw new HttpError('settings JSON 不合法', 422, 'INVALID_SETTINGS');
                }
                $settings = $decoded;
            }
            if (!is_array($settings)) {
                throw new HttpError('settings 必须是对象', 422, 'INVALID_SETTINGS');
            }
            $data['settings_json'] = $settings;
        }
        if (isset($in['status']) && is_string($in['status']) && in_array($in['status'], ['draft', 'published', 'trashed'], true)) {
            $data['status'] = $in['status'];
        }
        return $data;
    }

    /**
     * entryBlocksSave 的 JSON/表单通用载荷解析。
     * 返回 [扁平 blocks 数组, 规范化文档快照]。
     * @return array{0:array<int,array>,1:array}
     */
    private static function entryBlocksFromPayload(array $in, bool $strict): array
    {
        $raw = null;
        $fromDocKey = false;
        if (array_key_exists('doc', $in)) {
            $raw = $in['doc'];
            $fromDocKey = true;
        } elseif (array_key_exists('blocks_json', $in)) {
            $raw = $in['blocks_json'];
            $fromDocKey = true;
        } elseif (array_key_exists('blocks', $in)) {
            $raw = $in['blocks'];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new HttpError('文档 JSON 不合法', 422, 'INVALID_DOC');
            }
            $raw = $decoded;
        }
        if ($raw === null) {
            if ($strict) {
                throw new HttpError('缺少 doc 或 blocks', 422, 'DOC_REQUIRED');
            }
            $raw = [];
        }
        if (!is_array($raw)) {
            throw new HttpError('文档必须是对象或数组', 422, 'INVALID_DOC');
        }
        if ($fromDocKey && !array_is_list($raw) && (isset($raw['sections']) || isset($raw['version']))) {
            $normalized = ElementDocument::normalizeDoc($raw, true);
            $blocks = ElementDocument::toEntryBlocks($normalized);
            return [$blocks, $normalized];
        }
        if (array_is_list($raw)) {
            $normalized = ElementDocument::fromEntryBlocks($raw);
            $blocks = is_array($normalized['sections'][0]['columns'][0]['blocks'] ?? null)
                ? $normalized['sections'][0]['columns'][0]['blocks']
                : [];
            return [$blocks, $normalized];
        }
        $normalized = ElementDocument::normalizeDoc($raw, true);
        $blocks = ElementDocument::toEntryBlocks($normalized);
        return [$blocks, $normalized];
    }

    private static function assertRevisionTargetInSite(string $sid, string $type, string $tid): void
    {
        if (!in_array($type, ElementRevisions::TARGETS, true) || $tid === '') {
            throw new HttpError('非法的修订目标', 422, 'INVALID_TARGET');
        }
        $exists = match ($type) {
            'template' => Db::one('SELECT id FROM element_templates WHERE id = ? AND site_id = ?', [$tid, $sid]) !== null,
            'page_design' => Db::one('SELECT id FROM page_designs WHERE id = ? AND site_id = ?', [$tid, $sid]) !== null,
            'entry_blocks' => Db::one('SELECT id FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$tid, $sid]) !== null,
            default => false,
        };
        if (!$exists) {
            throw new HttpError('目标不存在或不属于当前站点', 404, 'NOT_FOUND');
        }
    }

    public static function elementorConfig(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            $sid = (string) $c['site']['id'];

            $widgets = [];
            foreach (Blocks::defs() as $type => $def) {
                $widgets[(string) $type] = [
                    'type' => (string) $type,
                    'label' => (string) $def['label'],
                    'group' => (string) $def['group'],
                    'icon' => (string) $def['icon'],
                    'desc' => (string) $def['desc'],
                    'fields' => $def['fields'],
                    'supports' => ['responsive' => true, 'bindings' => true, 'style' => true],
                ];
            }
            $templates = [];
            foreach (ElementTemplates::listOf($sid, ['kind' => 'library']) as $tpl) {
                $templates[] = [
                    'id' => (string) $tpl['id'],
                    'kind' => (string) $tpl['kind'],
                    'type' => (string) $tpl['type'],
                    'name' => (string) $tpl['name'],
                    'status' => (string) $tpl['status'],
                    'priority' => (int) $tpl['priority'],
                    'doc' => is_array($tpl['doc'] ?? null) ? $tpl['doc'] : [],
                ];
            }
            $collections = [];
            try {
                foreach (Collections::listOf($sid) as $col) {
                    $collections[] = ['slug' => (string) $col['slug'], 'name' => (string) $col['name']];
                }
            } catch (Throwable) {
                $collections = [];
            }
            self::jsonOk([
                'site' => ['id' => $sid, 'slug' => (string) $c['site']['slug'], 'name' => (string) $c['site']['name']],
                'widgets' => $widgets,
                'presets' => ElementPresets::all(),
                'collections' => $collections,
                'groups' => Blocks::grouped(),
                'structures' => [
                    'section' => ['label' => '区块', 'settings' => ['bg', 'padding', 'max_width', 'gap']],
                    'column' => ['label' => '列', 'width' => ['min' => 1, 'max' => ElementDocument::MAX_COLS]],
                    'container' => ['label' => '容器', 'fields' => ['direction', 'gap', 'align', 'justify', 'wrap', 'max_width']],
                    'template_ref' => ['label' => '模板引用', 'fields' => ['template_id']],
                    'loop' => ['label' => '循环容器', 'fields' => ['collection', 'limit', 'offset', 'order']],
                ],
                'styleSlots' => [
                    'bg' => ['label' => '背景色', 'type' => 'color'],
                    'color' => ['label' => '文字色', 'type' => 'color'],
                    'font_size' => ['label' => '字号', 'type' => 'range', 'min' => 12, 'max' => 72, 'unit' => 'px'],
                    'font_family' => ['label' => '字体', 'type' => 'choice', 'options' => ['sans' => '无衬线', 'serif' => '衬线', 'mono' => '等宽']],
                    'line_height' => ['label' => '行高', 'type' => 'range', 'min' => 10, 'max' => 25, 'step' => 1, 'hint' => '值/10 生效'],
                    'padding' => ['label' => '内边距', 'type' => 'range', 'min' => 0, 'max' => 120, 'unit' => 'px'],
                    'margin' => ['label' => '外边距', 'type' => 'range', 'min' => 0, 'max' => 120, 'unit' => 'px'],
                    'radius' => ['label' => '圆角', 'type' => 'range', 'min' => 0, 'max' => 48, 'unit' => 'px'],
                    'max_width' => ['label' => '最大宽度', 'type' => 'range', 'min' => 320, 'max' => 1400, 'unit' => 'px'],
                    'align' => ['label' => '对齐', 'type' => 'choice', 'options' => ['left' => '左', 'center' => '中', 'right' => '右']],
                ],
                'tokens' => DesignTokens::slots(),
                'modes' => ['entry_blocks', 'page_design', 'template_library', 'theme_template', 'site_theme'],
                'templates' => $templates,
                'limits' => [
                    'sections' => ElementDocument::MAX_SECTIONS,
                    'columns' => ElementDocument::MAX_COLS,
                    'blocks' => ElementDocument::MAX_BLOCKS,
                    'nodes' => ElementDocument::MAX_NODES,
                    'container_depth' => ElementDocument::MAX_CONTAINER_DEPTH,
                    'template_depth' => ElementDocument::MAX_TEMPLATE_DEPTH,
                    'loop_limit' => ElementDocument::MAX_LOOP_LIMIT,
                    'doc_bytes' => ElementDocument::MAX_BYTES,
                    'entry_bytes' => ElementDocument::ENTRY_MAX_BYTES,
                    'history' => 50,
                    'revisions_keep' => ElementRevisions::KEEP,
                ],
            ]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_config_failed', ['msg' => $e->getMessage()]);
            self::jsonError('加载编辑器配置失败', 500, 'INTERNAL');
        }
    }

    public static function elementorRender(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            if (strlen((string) json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > ElementPortability::MAX_IMPORT_BYTES) {
                throw new HttpError('请求超过大小上限', 413, 'TOO_LARGE');
            }
            if (!is_array($in['doc'] ?? null)) {
                throw new HttpError('缺少文档 doc', 422, 'DOC_REQUIRED');
            }
            $modeIn = is_string($in['mode'] ?? null) ? trim($in['mode']) : 'page_design';
            $modeMap = [
                'page_design' => 'page',
                'page' => 'page',
                'entry_blocks' => 'entry',
                'entry' => 'entry',
                'template_library' => 'template',
                'theme_template' => 'template',
                'template' => 'template',
            ];
            if (!isset($modeMap[$modeIn])) {
                throw new HttpError('不支持的渲染模式：' . $modeIn, 422, 'INVALID_MODE');
            }
            $rendererMode = $modeMap[$modeIn];
            $normalized = ElementDocument::normalizeDoc($in['doc'], $rendererMode === 'entry');
            $settings = is_array($in['settings'] ?? null) ? $in['settings'] : [];
            $ctxIn = is_array($in['context'] ?? null) ? $in['context'] : [];
            $entry = null;
            if (!empty($ctxIn['entry_id']) && is_scalar($ctxIn['entry_id'])) {
                try {
                    $entry = Entries::get($sid, (string) $ctxIn['entry_id']);
                } catch (Throwable) {
                    $entry = null;
                }
            }
            $lang = is_scalar($ctxIn['lang'] ?? null) ? (string) $ctxIn['lang'] : '';
            $tokensIn = is_array($in['tokens'] ?? null) ? $in['tokens'] : null;
            $conditionCtx = Context::collect();
            $result = ElementRenderer::renderResult($normalized, [
                'site' => $c['site'],
                'siteId' => $sid,
                'ctx' => $conditionCtx,
                'entry' => $entry,
                'loopItem' => null,
                'term' => null,
                'locale' => $lang,
                'tokens' => $tokensIn,
                'docSettings' => $settings,
            ], ['mode' => $rendererMode, 'editor' => true]);
            $outHtml = $result['html'];
            if (str_contains($outHtml, '[[')) {
                $outHtml = Shortcodes::render($outHtml, $c['site']);
            }
            self::jsonOk(['html' => $outHtml, 'diagnostics' => $result['diagnostics']]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_render_failed', ['msg' => $e->getMessage()]);
            self::jsonError('渲染失败', 500, 'INTERNAL');
        }
    }

    public static function elementorHtml(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            $action = is_string($in['action'] ?? null) ? trim($in['action']) : 'scan';
            $html = is_string($in['html'] ?? null) ? $in['html'] : '';
            if (strlen($html) > 260000) {
                throw new HttpError('HTML 内容超过大小上限', 413, 'TOO_LARGE');
            }
            if ($action === 'slots') {
                $ex = HtmlSlots::extract($html);
                self::jsonOk(['slots' => $ex['slots'], 'html_anchored' => $ex['html_anchored']]);
            }
            if ($action === 'slots_apply') {
                $values = is_array($in['values'] ?? null) ? $in['values'] : [];
                if ($values === []) {
                    throw new HttpError('缺少 values（槽位新值）', 422, 'VALUES_REQUIRED');
                }
                $res = HtmlSlots::apply($html, $values);
                self::jsonOk(['html' => $res['html'], 'changed' => (int) $res['changed'], 'missing' => $res['missing']]);
            }
            if ($action === 'edit_text') {
                $path = is_array($in['path'] ?? null) ? $in['path'] : [];
                $value = is_string($in['value'] ?? null) ? $in['value'] : null;
                if ($path === [] || $value === null) {
                    throw new HttpError('缺少 path 或 value', 422, 'INVALID_ARGUMENT');
                }
                $res = HtmlNodeEdit::setTextAtPath($html, $path, $value);
                if (!$res['ok']) {
                    throw new HttpError($res['error'], 422, $res['code']);
                }
                self::jsonOk(['html' => $res['html']]);
            }
            if ($action === 'edit_media') {
                $path = is_array($in['path'] ?? null) ? $in['path'] : [];
                $url = is_string($in['url'] ?? null) ? trim($in['url']) : '';
                if ($path === [] || $url === '') {
                    throw new HttpError('缺少 path 或 url', 422, 'INVALID_ARGUMENT');
                }
                $res = HtmlNodeEdit::setMediaAtPath($html, $path, $url);
                if (!$res['ok']) {
                    throw new HttpError($res['error'], 422, $res['code']);
                }
                self::jsonOk(['html' => $res['html'], 'url' => $res['url']]);
            }
            if ($action === 'fix') {
                $res = HtmlAssets::fix($html);
                self::jsonOk(['html' => $res['html'], 'changes' => $res['changes'], 'issues' => $res['issues']]);
            }
            if ($action === 'replace') {
                $map = is_array($in['map'] ?? null) ? $in['map'] : [];
                $res = HtmlAssets::replace($html, $map);
                if ($res['replaced'] === 0) {
                    throw new HttpError('未找到可替换的媒体地址', 422, 'NOTHING_REPLACED');
                }
                self::jsonOk(['html' => $res['html'], 'replaced' => $res['replaced']]);
            }
            $scan = HtmlAssets::scan($html);
            $media = [];
            $rows = [];
            try {
                $rows = Media::listOf($sid, 1, 200)['items'] ?? [];
            } catch (Throwable) {
                $rows = [];
            }
            foreach ($rows as $m) {
                $mime = (string) ($m['mime'] ?? '');
                $kind = str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : ''));
                if ($kind === '') {
                    continue;
                }
                $media[] = [
                    'id' => (string) $m['id'],
                    'url' => '/media/' . rawurlencode((string) $m['id']),
                    'filename' => (string) ($m['filename'] ?? ''),
                    'mime' => $mime,
                    'kind' => $kind,
                ];
            }
            self::jsonOk([
                'assets' => $scan['assets'],
                'total' => $scan['total'],
                'unique' => $scan['unique'],
                'media' => $media,
            ]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_html_failed', ['msg' => $e->getMessage()]);
            self::jsonError('HTML 资源分析失败', 500, 'INTERNAL');
        }
    }

    /** 媒体库一行 → 画布替换媒体弹窗用结构 */
    private static function canvasMediaItem(array $m): ?array
    {
        $mime = (string) ($m['mime'] ?? '');
        $kind = str_starts_with($mime, 'image/') ? 'image'
            : (str_starts_with($mime, 'video/') ? 'video'
                : (str_starts_with($mime, 'audio/') ? 'audio' : ''));
        if ($kind === '') {
            return null;
        }
        return [
            'id' => (string) ($m['id'] ?? ''),
            'url' => '/media/' . rawurlencode((string) ($m['id'] ?? '')),
            'filename' => (string) ($m['filename'] ?? ''),
            'mime' => $mime,
            'kind' => $kind,
        ];
    }

    /** GET /admin/s/{site}/elementor/media：画布「点击替换媒体」的媒体库列表 */
    public static function elementorMedia(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            $sid = (string) $c['site']['id'];
            $rows = [];
            try {
                $rows = Media::listOf($sid, 1, 300)['items'] ?? [];
            } catch (Throwable) {
                $rows = [];
            }
            $media = [];
            foreach ($rows as $m) {
                $item = self::canvasMediaItem($m);
                if ($item !== null) {
                    $media[] = $item;
                }
            }
            self::jsonOk(['media' => $media]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_media_failed', ['msg' => $e->getMessage()]);
            self::jsonError('读取媒体库失败', 500, 'INTERNAL');
        }
    }

    /** POST /admin/s/{site}/elementor/media/upload：画布替换媒体时直接上传并返回媒体地址 */
    public static function elementorMediaUpload(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new HttpError('未收到上传文件', 422, 'UPLOAD_MISSING');
            }
            if ((int) ($file['size'] ?? 0) > 32 * 1024 * 1024) {
                throw new HttpError('单个文件不超过 32MB', 413, 'TOO_LARGE');
            }
            $mime = (string) ($file['type'] ?? '');
            if ($mime === '') {
                $mime = (string) (mime_content_type((string) $file['tmp_name']) ?: '');
            }
            if (!preg_match('#^(image/(png|jpeg|webp|gif|avif)|video/mp4)$#i', $mime)) {
                throw new HttpError('仅支持 PNG / JPG / WEBP / GIF / AVIF 图片或 MP4 视频', 415, 'MIME_NOT_ALLOWED');
            }
            $m = Media::storeFromPath($sid, (string) $file['tmp_name'], (string) ($file['name'] ?? 'upload'), $mime);
            $item = self::canvasMediaItem($m);
            if ($item === null) {
                throw new HttpError('媒体保存失败', 500, 'MEDIA_SAVE_FAILED');
            }
            self::jsonOk(['media' => $item]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_media_upload_failed', ['msg' => $e->getMessage()]);
            self::jsonError('上传媒体失败', 500, 'INTERNAL');
        }
    }

    /**
     * 元素化编辑：提取条目 body 里的可编辑命名槽位。
     * GET /admin/s/{site}/entries/{id}/slots → { slots, html_anchored, rev }
     */
    public static function entrySlots(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            $sid = (string) $c['site']['id'];
            $entry = Entries::get($sid, (string) $args['id']);
            $body = (string) (($entry['draft']['body'] ?? '') !== '' ? ($entry['draft']['body'] ?? '') : ($entry['data']['body'] ?? ''));
            $ex = HtmlSlots::extract($body);
            self::jsonOk([
                'slots' => $ex['slots'],
                'html_anchored' => $ex['html_anchored'],
                'rev' => (int) $entry['rev'],
            ]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('entry_slots_failed', ['msg' => $e->getMessage()]);
            self::jsonError('提取可编辑元素失败', 500, 'INTERNAL');
        }
    }

    /**
     * 元素化编辑：把命名槽位新值写回条目 body（按 data-as-slot 锚点局部替换）。
     * POST /admin/s/{site}/entries/{id}/slots  body={values:{key:val}, _rev}
     *   text 槽位传字符串；link 传 {text,href}；image 传 {src,alt}。
     */
    public static function entrySlotsSave(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $entryId = (string) $args['id'];
            $entry = Entries::get($sid, $entryId);
            $in = Req::body();
            $values = is_array($in['values'] ?? null) ? $in['values'] : [];
            if ($values === []) {
                throw new HttpError('缺少 values（槽位新值）', 422, 'VALUES_REQUIRED');
            }
            $revRaw = $in['_rev'] ?? ($in['rev'] ?? null);
            if (!is_numeric($revRaw)) {
                throw new HttpError('缺少 _rev', 422, 'REV_REQUIRED');
            }
            $rev = (int) $revRaw;
            if ($rev !== (int) $entry['rev']) {
                self::jsonError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT', ['rev' => (int) $entry['rev']]);
            }
            $collection = Collections::get($sid, (string) $entry['collection_id']);
            $body = (string) (($entry['draft']['body'] ?? '') !== '' ? ($entry['draft']['body'] ?? '') : ($entry['data']['body'] ?? ''));
            $res = HtmlSlots::apply($body, $values);
            $publish = !empty($in['publish']);
            try {
                $saved = Entries::update($sid, $collection, $entryId, ['body' => $res['html']], $rev, false);
                if ($publish) {
                    $saved = Entries::publish($sid, $entryId, (int) $saved['rev']);
                }
            } catch (HttpError $e) {
                if ($e->errorCode === 'REV_CONFLICT') {
                    $fresh = Entries::get($sid, $entryId);
                    self::jsonError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT', ['rev' => (int) $fresh['rev']]);
                }
                throw $e;
            }
            Audit::log('content.entry.slots', $sid, 'entry', $entryId, ['keys' => array_keys($values), 'changed' => (int) $res['changed'], 'missing' => $res['missing'], 'publish' => $publish]);
            self::jsonOk([
                'rev' => (int) $saved['rev'],
                'changed' => (int) $res['changed'],
                'missing' => $res['missing'],
                'published' => $publish,
                'body' => $res['html'],
            ]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('entry_slots_save_failed', ['msg' => $e->getMessage()]);
            self::jsonError('保存可编辑元素失败', 500, 'INTERNAL');
        }
    }

    public static function designTokensSave(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            if (!is_array($in['tokens'] ?? null)) {
                throw new HttpError('缺少 tokens 对象', 422, 'TOKENS_REQUIRED');
            }
            $input = $in['tokens'];
            $sanitized = DesignTokens::sanitize($input);
            $slots = DesignTokens::slots();
            $provided = [];
            foreach ($input as $key => $value) {
                $key = (string) $key;
                if (isset($slots[$key]) && array_key_exists($key, $sanitized)) {
                    $provided[$key] = $sanitized[$key];
                }
            }
            $settings = Settings::all($sid);
            $current = is_array($settings[DesignTokens::SITE_SETTINGS_KEY] ?? null) ? $settings[DesignTokens::SITE_SETTINGS_KEY] : [];
            $merged = array_merge($current, $provided);
            Settings::set($sid, DesignTokens::SITE_SETTINGS_KEY, $merged);
            Audit::log('design.tokens.save', $sid, 'site', $sid, ['keys' => array_keys($provided)]);
            self::jsonOk(['tokens' => DesignTokens::resolve($sid)]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('design_tokens_save_failed', ['msg' => $e->getMessage()]);
            self::jsonError('保存全局样式失败', 500, 'INTERNAL');
        }
    }

    public static function elementorRevisions(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            $sid = (string) $c['site']['id'];
            $type = trim((string) (Req::query('target_type') ?? ''));
            $tid = trim((string) (Req::query('target_id') ?? ''));
            self::assertRevisionTargetInSite($sid, $type, $tid);
            $rows = [];
            foreach (ElementRevisions::listFor($sid, $type, $tid, '') as $row) {
                $rows[] = [
                    'id' => (string) $row['id'],
                    'target_type' => (string) $row['target_type'],
                    'target_id' => (string) $row['target_id'],
                    'rev' => (int) $row['rev'],
                    'label' => (string) ($row['label'] ?? ''),
                    'created_at' => (string) ($row['created_at'] ?? ''),
                    'doc' => is_array($row['doc'] ?? null) ? $row['doc'] : [],
                    'settings' => is_array($row['settings'] ?? null) ? $row['settings'] : [],
                ];
            }
            self::jsonOk(['revisions' => $rows]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_revisions_failed', ['msg' => $e->getMessage()]);
            self::jsonError('读取修订失败', 500, 'INTERNAL');
        }
    }

    public static function elementorRevisionRestore(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            $type = is_string($in['target_type'] ?? null) ? trim($in['target_type']) : '';
            $tid = is_string($in['target_id'] ?? null) ? trim($in['target_id']) : '';
            $rid = trim((string) ($args['rid'] ?? ''));
            if ($rid === '') {
                throw new HttpError('缺少修订 ID', 422, 'REVISION_REQUIRED');
            }
            self::assertRevisionTargetInSite($sid, $type, $tid);
            if ($type === 'template') {
                $updated = ElementTemplates::restoreRevision($sid, $tid, $rid);
                $rev = (int) $updated['_rev'];
            } elseif ($type === 'page_design') {
                $updated = PageDesign::restoreRevision($sid, $tid, $rid);
                $rev = (int) $updated['_rev'];
            } else {
                $revision = ElementRevisions::find($sid, 'entry_blocks', $tid, $rid, '');
                if ($revision === null) {
                    throw new HttpError('修订不存在', 404, 'NOT_FOUND');
                }
                $entry = Entries::get($sid, $tid);
                $blocks = ElementDocument::toEntryBlocks(is_array($revision['doc'] ?? null) ? $revision['doc'] : []);
                $newRev = Blocks::saveDocument($sid, $entry, $blocks);
                if ($newRev === false) {
                    throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
                }
                ElementRevisions::record($sid, 'entry_blocks', $tid, (int) $newRev, ElementDocument::fromEntryBlocks($blocks), [], 'restore');
                Audit::log('entry_blocks.restore_revision', $sid, 'entry', $tid, ['revision_id' => $rid]);
                $rev = (int) $newRev;
            }
            self::jsonOk(['rev' => $rev, 'target_type' => $type, 'target_id' => $tid]);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_revision_restore_failed', ['msg' => $e->getMessage()]);
            self::jsonError('恢复修订失败', 500, 'INTERNAL');
        }
    }

    public static function elementorExport(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            $options = [];
            foreach (['template_ids', 'page_design_ids'] as $key) {
                if (isset($in[$key]) && is_array($in[$key])) {
                    $options[$key] = array_values(array_map('strval', $in[$key]));
                }
            }
            foreach (['kind', 'type'] as $key) {
                if (isset($in[$key]) && is_string($in[$key])) {
                    $options[$key] = $in[$key];
                }
            }
            foreach (['include_templates', 'include_page_designs'] as $key) {
                if (array_key_exists($key, $in)) {
                    $options[$key] = (bool) $in[$key];
                }
            }
            $envelope = ElementPortability::export($sid, $options);
            if (!empty($in['download'])) {
                Res::header('Content-Disposition', 'attachment; filename="elementor-export-' . date('Ymd-His') . '.json"');
            }
            Res::json(array_merge(['ok' => true], $envelope));
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_export_failed', ['msg' => $e->getMessage()]);
            self::jsonError('导出失败', 500, 'INTERNAL');
        }
    }

    public static function elementorImport(array $args): void
    {
        try {
            $c = self::elementorCtx((string) $args['site']);
            Auth::assertCsrf();
            $sid = (string) $c['site']['id'];
            $in = Req::body();
            $mode = is_string($in['mode'] ?? null) && $in['mode'] !== '' ? $in['mode'] : 'copy';
            $payload = $in['payload'] ?? ($in['json'] ?? null);
            if (is_string($payload)) {
                $result = ElementPortability::importJson($sid, $payload, $mode);
            } elseif (is_array($payload)) {
                $result = ElementPortability::import($sid, $payload, $mode);
            } else {
                throw new HttpError('缺少导入内容 payload', 422, 'PAYLOAD_REQUIRED');
            }
            Res::json($result, !empty($result['ok']) ? 200 : 422);
        } catch (HttpError $e) {
            self::jsonHttpError($e);
        } catch (Throwable $e) {
            Log::error('elementor_import_failed', ['msg' => $e->getMessage()]);
            self::jsonError('导入失败', 500, 'INTERNAL');
        }
    }

    /* ============================================================
     * Elementor 模板库 / 主题模板 / 导入导出 页面与保存
     * ============================================================ */

    private static function elementorNotFound(string $message = '模板不存在或不属于当前站点'): never
    {
        Res::html('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>404</title></head><body><h1>404</h1><p>' . Str::h($message) . '</p></body></html>', 404);
    }

    private static function templatePayloadDoc(array $in): ?array
    {
        if (!array_key_exists('doc', $in)) {
            return null;
        }
        $doc = $in['doc'];
        if (is_string($doc)) {
            $decoded = json_decode($doc, true);
            if (!is_array($decoded)) {
                throw new HttpError('文档 JSON 不合法', 422, 'INVALID_DOC');
            }
            return $decoded;
        }
        if (!is_array($doc)) {
            throw new HttpError('文档必须是对象', 422, 'INVALID_DOC');
        }
        return $doc;
    }

    private static function templatePayloadConditions(array $in): array
    {
        if (array_key_exists('conditions', $in)) {
            $cond = $in['conditions'];
            if (is_array($cond)) {
                return $cond;
            }
            if ($cond === null || $cond === '') {
                return [];
            }
        }
        if (array_key_exists('conditions_json', $in)) {
            $raw = $in['conditions_json'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                return [];
            }
            if (is_array($raw)) {
                return $raw;
            }
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpError('显示条件 JSON 不合法', 422, 'INVALID_CONDITIONS');
                }
                return $decoded;
            }
        }
        return [];
    }

    private static function templateEditorData(array $c, ?array $tpl, string $kind, bool $isNew): array
    {
        $site = $c['site'];
        $sid = (string) $site['id'];
        $slug = (string) $site['slug'];
        $isTheme = $kind === 'theme';
        $base = '/admin/s/' . rawurlencode($slug);
        $id = $tpl !== null ? (string) $tpl['id'] : '';
        $doc = ($tpl !== null && is_array($tpl['doc'] ?? null)) ? $tpl['doc'] : ['version' => 2, 'sections' => []];
        $settings = ($tpl !== null && is_array($tpl['settings'] ?? null)) ? $tpl['settings'] : [];
        $conditions = ($tpl !== null && is_array($tpl['conditions'] ?? null)) ? $tpl['conditions'] : [];
        $type = $tpl !== null ? (string) $tpl['type'] : ($isTheme ? 'header' : 'section');
        $status = $tpl !== null ? (string) $tpl['status'] : 'draft';
        $priority = $tpl !== null ? (int) $tpl['priority'] : 100;
        $savePath = $isTheme ? '/templates/theme' : '/templates/library';
        $saveUrl = $isNew ? $base . $savePath . '/save' : $base . $savePath . '/' . rawurlencode($id) . '/save';
        $previewUrl = $isNew ? '' : $base . $savePath . '/' . rawurlencode($id) . '/preview';
        return [
            'mode' => $isTheme ? 'theme_template' : 'template_library',
            'entity' => $tpl ?? ['id' => '', 'kind' => $kind, 'type' => $type, 'name' => '', 'status' => 'draft', 'priority' => 100],
            'doc' => $doc,
            'settings' => $settings,
            'tokens' => DesignTokens::resolve($sid, $settings),
            'rev' => $tpl !== null ? (int) $tpl['_rev'] : 1,
            'saveUrl' => $saveUrl,
            'renderUrl' => $base . '/elementor/render',
            'configUrl' => $base . '/elementor/config',
            'previewUrl' => $previewUrl,
            'revisionsUrl' => $base . '/elementor/revisions',
            'backUrl' => $base . $savePath,
            'title' => $isNew ? ($isTheme ? '新建主题模板' : '新建模板') : (($isTheme ? '主题模板 · ' : '模板 · ') . (string) ($tpl['name'] ?? '')),
            'csrf' => Auth::csrf(),
            'canPublish' => true,
            'previewUrls' => [],
            'context' => [],
            'site' => $site,
            'templateMeta' => [
                'id' => $id,
                'kind' => $kind,
                'type' => $type,
                'name' => $tpl !== null ? (string) ($tpl['name'] ?? '') : '',
                'status' => $status,
                'priority' => $priority,
                'conditions_json' => json_encode($conditions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'isNew' => $isNew,
            ],
        ];
    }

    public static function templateLibrary(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'template-library');
        $sid = (string) $c['site']['id'];
        $filters = [
            'q' => trim((string) (Req::query('q') ?? '')),
            'type' => trim((string) (Req::query('type') ?? '')),
            'status' => trim((string) (Req::query('status') ?? '')),
        ];
        $templates = ElementTemplates::listOf($sid, array_merge($filters, ['kind' => 'library']));
        Res::html(Views::admin('elementor_library', [
            'site' => $c['site'],
            'templates' => $templates,
            'filters' => $filters,
            'base' => '/admin/s/' . rawurlencode((string) $c['site']['slug']),
        ], $c, '模板库'));
    }

    public static function templateLibraryNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'template-library');
        Res::html(Views::admin('elementor_editor', self::templateEditorData($c, null, 'library', true), $c, '新建模板'));
    }

    public static function templateLibraryEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'template-library');
        $sid = (string) $c['site']['id'];
        $tpl = ElementTemplates::get($sid, (string) $args['id']);
        if ($tpl === null || (string) $tpl['kind'] !== 'library') {
            self::elementorNotFound('模板不存在或不属于当前站点');
        }
        Res::html(Views::admin('elementor_editor', self::templateEditorData($c, $tpl, 'library', false), $c, '编辑模板'));
    }

    public static function templateLibrarySave(array $args): void
    {
        self::elementTemplateSave($args, 'library');
    }

    public static function templateLibraryDuplicate(array $args): void
    {
        self::elementTemplateAction($args, 'library', 'duplicate');
    }

    public static function templateLibraryDelete(array $args): void
    {
        self::elementTemplateAction($args, 'library', 'delete');
    }

    public static function templateLibraryPreview(array $args): void
    {
        self::elementTemplatePreview($args, 'library');
    }

    public static function themeTemplates(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'theme-templates');
        $sid = (string) $c['site']['id'];
        $filters = [
            'q' => trim((string) (Req::query('q') ?? '')),
            'type' => trim((string) (Req::query('type') ?? '')),
            'status' => trim((string) (Req::query('status') ?? '')),
        ];
        $templates = ElementTemplates::listOf($sid, array_merge($filters, ['kind' => 'theme']));
        Res::html(Views::admin('elementor_theme', [
            'site' => $c['site'],
            'templates' => $templates,
            'filters' => $filters,
            'base' => '/admin/s/' . rawurlencode((string) $c['site']['slug']),
        ], $c, '主题模板'));
    }

    public static function themeTemplateNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'theme-templates');
        Res::html(Views::admin('elementor_editor', self::templateEditorData($c, null, 'theme', true), $c, '新建主题模板'));
    }

    public static function themeTemplateEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'theme-templates');
        $sid = (string) $c['site']['id'];
        $tpl = ElementTemplates::get($sid, (string) $args['id']);
        if ($tpl === null || (string) $tpl['kind'] !== 'theme') {
            self::elementorNotFound('模板不存在或不属于当前站点');
        }
        Res::html(Views::admin('elementor_editor', self::templateEditorData($c, $tpl, 'theme', false), $c, '编辑主题模板'));
    }

    public static function themeTemplateSave(array $args): void
    {
        self::elementTemplateSave($args, 'theme');
    }

    public static function themeTemplateDuplicate(array $args): void
    {
        self::elementTemplateAction($args, 'theme', 'duplicate');
    }

    public static function themeTemplateDelete(array $args): void
    {
        self::elementTemplateAction($args, 'theme', 'delete');
    }

    public static function themeTemplatePreview(array $args): void
    {
        self::elementTemplatePreview($args, 'theme');
    }

    /** 模板保存（JSON 编辑器保存 + 表单属性保存）；创建失败/冲突返回对应 JSON 或重定向 */
    private static function elementTemplateSave(array $args, string $kind): void
    {
        $isJson = self::expectsJson();
        if ($isJson) {
            try {
                $c = self::elementorCtx((string) $args['site']);
                Auth::assertCsrf();
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
        } else {
            $c = self::ctx((string) $args['site'], $kind === 'theme' ? 'theme-templates' : 'template-library');
            Auth::assertCsrf();
        }
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        $listPath = $kind === 'theme' ? '/templates/theme' : '/templates/library';
        $in = Req::body();
        $id = trim((string) ($args['id'] ?? ($in['id'] ?? '')));

        if ($id === '') {
            try {
                $doc = self::templatePayloadDoc($in);
                if ($doc === null) {
                    $doc = ['version' => 2, 'sections' => []];
                }
                $type = is_string($in['type'] ?? null) && trim($in['type']) !== ''
                    ? trim($in['type'])
                    : ($kind === 'theme' ? 'header' : 'section');
                $name = is_scalar($in['name'] ?? null) ? (string) $in['name'] : '';
                $status = is_string($in['status'] ?? null) && in_array($in['status'], ElementTemplates::STATUSES, true)
                    ? $in['status']
                    : 'draft';
                $priority = isset($in['priority']) && is_numeric($in['priority']) ? (int) $in['priority'] : 100;
                $settings = is_array($in['settings'] ?? null) ? $in['settings'] : [];
                $conditions = self::templatePayloadConditions($in);
                $tpl = ElementTemplates::create($sid, $kind, $type, $name, $doc, $settings, $conditions, $status, $priority);
            } catch (HttpError $e) {
                if ($isJson) {
                    self::jsonHttpError($e);
                }
                self::go($slug, $listPath, '', $e->getMessage());
                return;
            }
            $editUrl = '/admin/s/' . rawurlencode($slug) . $listPath . '/' . rawurlencode((string) $tpl['id']) . '/edit';
            if ($isJson) {
                self::jsonOk([
                    'id' => (string) $tpl['id'],
                    'rev' => (int) $tpl['_rev'],
                    'template' => $tpl,
                    'redirect' => $editUrl,
                ]);
            }
            self::go($slug, $listPath . '/' . rawurlencode((string) $tpl['id']) . '/edit', '模板已创建');
            return;
        }

        $cur = ElementTemplates::get($sid, $id);
        if ($cur === null || (string) $cur['kind'] !== $kind) {
            if ($isJson) {
                self::jsonError('模板不存在', 404, 'NOT_FOUND');
            }
            self::go($slug, $listPath, '', '模板不存在');
            return;
        }
        try {
            $patch = [];
            $doc = self::templatePayloadDoc($in);
            if ($doc !== null) {
                $patch['doc'] = $doc;
            }
            if (array_key_exists('settings', $in)) {
                if (!is_array($in['settings'])) {
                    throw new HttpError('settings 必须是对象', 422, 'INVALID_SETTINGS');
                }
                $patch['settings'] = $in['settings'];
            }
            if (array_key_exists('name', $in)) {
                $patch['name'] = (string) $in['name'];
            }
            if (array_key_exists('priority', $in) && is_numeric($in['priority'])) {
                $patch['priority'] = (int) $in['priority'];
            }
            if (array_key_exists('status', $in)) {
                $patch['status'] = (string) $in['status'];
            }
            if (array_key_exists('conditions', $in) || array_key_exists('conditions_json', $in)) {
                $patch['conditions'] = self::templatePayloadConditions($in);
            }
            if ($isJson) {
                $revRaw = $in['_rev'] ?? ($in['rev'] ?? null);
                if (!is_numeric($revRaw)) {
                    throw new HttpError('缺少 _rev', 422, 'REV_REQUIRED');
                }
                $rev = (int) $revRaw;
            } else {
                $rev = isset($in['_rev']) && is_numeric($in['_rev']) ? (int) $in['_rev'] : (int) $cur['_rev'];
            }
            $updated = ElementTemplates::update($sid, $id, $patch, $rev);
        } catch (HttpError $e) {
            if ($isJson) {
                $extra = [];
                if ($e->status === 409) {
                    $fresh = ElementTemplates::get($sid, $id);
                    if ($fresh !== null) {
                        $extra['rev'] = (int) $fresh['_rev'];
                    }
                }
                self::jsonError($e->getMessage(), $e->status, $e->errorCode ?: 'BAD_REQUEST', $extra);
            }
            self::go($slug, $listPath . '/' . rawurlencode($id) . '/edit', $e->getMessage());
            return;
        }
        $editUrl = '/admin/s/' . rawurlencode($slug) . $listPath . '/' . rawurlencode($id) . '/edit';
        if ($isJson) {
            self::jsonOk([
                'id' => $id,
                'rev' => (int) $updated['_rev'],
                'updated_at' => (string) ($updated['updated_at'] ?? ''),
                'template' => $updated,
            ]);
        }
        self::go($slug, $listPath . '/' . rawurlencode($id) . '/edit', '模板已保存');
    }

    /** 模板复制/删除（JSON 与重定向双模式） */
    private static function elementTemplateAction(array $args, string $kind, string $action): void
    {
        $isJson = self::expectsJson();
        if ($isJson) {
            try {
                $c = self::elementorCtx((string) $args['site']);
                Auth::assertCsrf();
            } catch (HttpError $e) {
                self::jsonHttpError($e);
            }
        } else {
            $c = self::ctx((string) $args['site'], $kind === 'theme' ? 'theme-templates' : 'template-library');
            Auth::assertCsrf();
        }
        $sid = (string) $c['site']['id'];
        $slug = (string) $c['site']['slug'];
        $id = (string) $args['id'];
        $listPath = $kind === 'theme' ? '/templates/theme' : '/templates/library';
        $cur = ElementTemplates::get($sid, $id);
        if ($cur === null || (string) $cur['kind'] !== $kind) {
            if ($isJson) {
                self::jsonError('模板不存在', 404, 'NOT_FOUND');
            }
            self::go($slug, $listPath, '', '模板不存在');
            return;
        }
        try {
            if ($action === 'duplicate') {
                $copy = ElementTemplates::duplicate($sid, $id);
                if ($isJson) {
                    self::jsonOk(['id' => (string) $copy['id'], 'template' => $copy]);
                }
                self::go($slug, $listPath, '模板已复制');
            }
            ElementTemplates::remove($sid, $id);
            if ($isJson) {
                self::jsonOk(['id' => $id, 'deleted' => true]);
            }
            self::go($slug, $listPath, '模板已删除');
        } catch (HttpError $e) {
            if ($isJson) {
                self::jsonHttpError($e);
            }
            self::go($slug, $listPath, '', $e->getMessage());
        }
    }

    /** 模板/主题模板预览：统一渲染器 + 样例上下文，只读不写统计 */
    private static function elementTemplatePreview(array $args, string $kind): void
    {
        $c = self::ctx((string) $args['site'], $kind === 'theme' ? 'theme-templates' : 'template-library');
        $sid = (string) $c['site']['id'];
        $tpl = ElementTemplates::get($sid, (string) $args['id']);
        if ($tpl === null || (string) $tpl['kind'] !== $kind) {
            self::elementorNotFound('模板不存在或不属于当前站点');
        }
        $entry = null;
        $entryId = trim((string) (Req::query('entry_id') ?? ''));
        if ($entryId !== '') {
            try {
                $entry = Entries::get($sid, $entryId);
            } catch (Throwable) {
                $entry = null;
            }
        }
        $lang = trim((string) (Req::query('lang') ?? ''));
        $settings = is_array($tpl['settings'] ?? null) ? $tpl['settings'] : [];
        $result = ElementRenderer::renderResult(is_array($tpl['doc'] ?? null) ? $tpl['doc'] : [], [
            'site' => $c['site'],
            'siteId' => $sid,
            'ctx' => Context::collect(),
            'entry' => $entry,
            'loopItem' => null,
            'term' => null,
            'locale' => $lang,
            'tokens' => null,
            'docSettings' => $settings,
        ], ['mode' => 'template']);
        $theme = Templates::active($sid);
        $themeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
        $tokensCss = DesignTokens::css(DesignTokens::resolve($sid, $settings, $theme['tokens'] ?? []));
        $previewHtml = $result['html'];
        if (str_contains($previewHtml, '[[')) {
            $previewHtml = Shortcodes::render($previewHtml, $c['site']);
        }
        $html = '<!doctype html><html lang="' . Str::h($lang !== '' ? $lang : 'zh') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . Str::h((string) $tpl['name']) . ' 预览</title>'
            . ($themeCss !== '' ? '<style>' . $themeCss . '</style>' : '')
            . ($tokensCss !== '' ? '<style>' . $tokensCss . '</style>' : '')
            . '<link rel="stylesheet" href="' . Str::asset('/assets/app.css') . '">'
            . '</head><body class="el-template-preview">' . $previewHtml . '</body></html>';
        Res::html($html, 200);
    }

    public static function templateTransfer(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'template-transfer');
        $sid = (string) $c['site']['id'];
        Res::html(Views::admin('elementor_transfer', [
            'site' => $c['site'],
            'base' => '/admin/s/' . rawurlencode((string) $c['site']['slug']),
            'csrf' => Auth::csrf(),
            'libraryCount' => count(ElementTemplates::listOf($sid, ['kind' => 'library'])),
            'themeCount' => count(ElementTemplates::listOf($sid, ['kind' => 'theme'])),
            'pageDesignCount' => count(PageDesign::listOf($sid)),
        ], $c, '导入导出'));
    }

    /* ---------------- 商城（商品目录） ---------------- */

    public static function shopProducts(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        $sid = (string) $c['site']['id'];
        $catId = trim((string) (Req::query('category') ?? ''));
        $filters = [
            'tag' => trim((string) (Req::query('tag') ?? '')),
            'vendor' => trim((string) (Req::query('vendor') ?? '')),
            'type' => trim((string) (Req::query('type') ?? '')),
            'q' => trim((string) (Req::query('q') ?? '')),
        ];
        Res::html(Views::admin('shop_products', [
            'site' => $c['site'],
            'products' => Shop::list($sid, false, false, $catId, $filters),
            'currency' => Shop::settings($sid)['currency'],
            'categories' => Shop::categoryFlat($sid, false),
            'categoryId' => $catId,
            'filters' => $filters,
            'lowStockCount' => count(Shop::lowStockProducts($sid)),
        ], $c, '商品'));
    }

    public static function shopProductNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Res::html(Views::admin('shop_product_edit', [
            'site' => $c['site'],
            'product' => null,
            'currency' => Shop::settings((string) $c['site']['id'])['currency'],
            'attrs' => [],
            'images' => [],
            'categories' => Shop::categoryFlat((string) $c['site']['id'], false),
            'options' => [],
            'matrix' => [],
            'languages' => array_map(static fn(array $r): string => (string) $r['tag'], Sites::languages((string) $c['site']['id'])),
            'translations' => [],
        ], $c, '新建商品'));
    }

    public static function shopProductStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        $in = self::shopProductInput((string) $c['site']['id']);
        try {
            $created = Shop::create((string) $c['site']['id'], $in);
            self::go((string) $c['site']['slug'], '/shop/products/' . rawurlencode((string) $created['id']), '商品已创建');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/products/new', '', $e->getMessage());
            return;
        }
    }

    public static function shopProductEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        $sid = (string) $c['site']['id'];
        $product = Shop::get($sid, (string) $args['id']);
        if (!$product) {
            self::go((string) $c['site']['slug'], '/shop/products', '', '商品不存在或已删除');
            return;
        }
        Res::html(Views::admin('shop_product_edit', [
            'site' => $c['site'],
            'product' => $product,
            'currency' => (string) $product['currency'],
            'attrs' => json_decode((string) ($product['attrs_json'] ?? '{}'), true) ?: [],
            'images' => Shop::images($product),
            'categories' => Shop::categoryFlat($sid, false),
            'options' => Shop::options($product),
            'matrix' => Shop::variantMatrix($product),
            'logs' => Shop::inventoryLogs($sid, (string) $product['id']),
            'languages' => array_map(static fn(array $r): string => (string) $r['tag'], Sites::languages($sid)),
            'translations' => Shop::translations($sid, (string) $product['id']),
        ], $c, '编辑商品'));
    }

    public static function shopProductUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = self::shopProductInput($sid);
        try {
            Shop::update($sid, (string) $args['id'], $in);
            self::go((string) $c['site']['slug'], '/shop/products', '商品已保存');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/products/' . rawurlencode((string) $args['id']), '', $e->getMessage());
            return;
        }
    }

    public static function shopProductToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        try {
            $p = Shop::toggle((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/products', empty($p['enabled']) ? '商品已下架' : '商品已上架');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/products', '', $e->getMessage());
        }
    }

    public static function shopProductDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        try {
            Shop::delete((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/products', '商品已删除');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/products', '', $e->getMessage());
        }
    }

    /** 商品表单入参规整（新建/编辑共用）。表单价格单位是元（两位小数），入参时 ×100 落整数分。 */
    private static function shopProductInput(string $siteId): array
    {
        $in = Req::body();
        $attrs = [];
        $rawAttrs = is_array($in['attrs'] ?? null) ? $in['attrs'] : [];
        foreach ($rawAttrs as $k => $v) {
            if (!is_array($v)) {
                continue;
            }
            $key = trim((string) ($v['key'] ?? $k));
            $val = trim((string) ($v['value'] ?? ''));
            if ($key !== '') {
                $attrs[$key] = $val;
            }
        }
        // 图片：现有行（可删/改 alt/改排序）+ 媒体库 ID 追加 + 上传新图（落媒体库）
        $images = [];
        $tmp = [];
        $rawImages = is_array($in['images'] ?? null) ? $in['images'] : [];
        foreach ($rawImages as $k => $v) {
            if (!is_array($v) || !empty($v['remove'])) {
                continue;
            }
            $id = trim((string) ($v['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $tmp[] = [
                'id' => $id,
                'alt' => trim((string) ($v['alt'] ?? '')),
                'sort' => (int) ($v['sort'] ?? $k),
            ];
        }
        usort($tmp, static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
        foreach ($tmp as $t) {
            $images[] = ['id' => $t['id'], 'alt' => $t['alt']];
        }
        $add = trim((string) ($in['images_add'] ?? ''));
        if ($add !== '') {
            foreach (preg_split('/[\s,，]+/u', $add) ?: [] as $id) {
                if ($id !== '') {
                    $images[] = ['id' => $id, 'alt' => ''];
                }
            }
        }
        $files = $_FILES['images_upload'] ?? null;
        if (is_array($files) && is_array($files['name'] ?? null)) {
            $count = count($files['name']);
            for ($i = 0; $i < $count; $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                if ((int) ($files['size'][$i] ?? 0) > 32 * 1024 * 1024) {
                    continue;
                }
                $mime = (string) ($files['type'][$i] ?? '');
                if ($mime === '') {
                    $mime = (string) (mime_content_type((string) $files['tmp_name'][$i]) ?: '');
                }
                if (!preg_match('#^image/(png|jpeg|webp|gif|avif)$#i', $mime)) {
                    continue;
                }
                $m = Media::storeFromPath($siteId, (string) $files['tmp_name'][$i], (string) ($files['name'][$i] ?? 'upload'), $mime);
                $images[] = ['id' => (string) $m['id'], 'alt' => ''];
            }
        }
        // 选项定义（最多 3 个）+ 变体矩阵
        $options = [];
        $rawOptions = is_array($in['options'] ?? null) ? $in['options'] : [];
        foreach ($rawOptions as $o) {
            if (!is_array($o)) {
                continue;
            }
            $name = trim((string) ($o['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $options[] = ['name' => $name, 'values' => (string) ($o['values'] ?? '')];
        }
        $variants = [];
        $rawVariants = is_array($in['variants'] ?? null) ? $in['variants'] : [];
        foreach ($rawVariants as $v) {
            if (!is_array($v) || !empty($v['remove'])) {
                continue;
            }
            $opts = is_array($v['options'] ?? null) ? $v['options'] : [];
            $priceRaw = trim((string) ($v['price_cents'] ?? ''));
            $variants[] = [
                'id' => (string) ($v['id'] ?? ''),
                'options' => $opts,
                'price_cents' => $priceRaw === '' ? -1 : Shop::yuanToCents($priceRaw),
                'sku' => (string) ($v['sku'] ?? ''),
                'stock' => (string) ($v['stock'] ?? '-1'),
                'weight_g' => (string) ($v['weight_g'] ?? '0'),
                'enabled' => !empty($v['enabled']),
            ];
        }
        return [
            'slug' => (string) ($in['slug'] ?? ''),
            'name' => (string) ($in['name'] ?? ''),
            'summary' => (string) ($in['summary'] ?? ''),
            'body_html' => (string) ($in['body_html'] ?? ''),
            'price_cents' => (string) Shop::yuanToCents((string) ($in['price_cents'] ?? '0')),
            'currency' => (string) ($in['currency'] ?? ''),
            'sku' => (string) ($in['sku'] ?? ''),
            'stock' => (string) ($in['stock'] ?? '-1'),
            'weight_g' => (string) ($in['weight_g'] ?? '0'),
            'sort_order' => (string) ($in['sort_order'] ?? '0'),
            'enabled' => !empty($in['enabled']),
            'attrs' => $attrs,
            'images' => $images,
            'category_id' => (string) ($in['category_id'] ?? ''),
            'product_type' => (string) ($in['product_type'] ?? ''),
            'tags' => (string) ($in['tags'] ?? ''),
            'vendor' => (string) ($in['vendor'] ?? ''),
            'low_stock_threshold' => (string) ($in['low_stock_threshold'] ?? '0'),
            'allow_backorder' => !empty($in['allow_backorder']),
            'meta_title' => (string) ($in['meta_title'] ?? ''),
            'meta_description' => (string) ($in['meta_description'] ?? ''),
            'related' => (string) ($in['related'] ?? ''),
            'options' => $options,
            'variants' => $variants,
            'translations' => self::collectTranslations($in),
            'digital' => !empty($in['digital']),
            'digital_media_id' => (string) ($in['digital_media_id'] ?? ''),
            'download_limit' => (string) ($in['download_limit'] ?? '5'),
        ];
    }

    /** 收集多语言翻译输入：translations[<locale>][name|summary|meta_title|meta_description] */
    private static function collectTranslations(array $in): array
    {
        $raw = $in['translations'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $fields = ['name', 'summary', 'meta_title', 'meta_description'];
        foreach ($raw as $locale => $f) {
            if (!is_array($f)) {
                continue;
            }
            $loc = strtolower(trim((string) $locale));
            if ($loc === '') {
                continue;
            }
            $row = [];
            foreach ($fields as $fkey) {
                $row[$fkey] = trim((string) ($f[$fkey] ?? ''));
            }
            if (array_filter($row, static fn($v) => $v !== '') !== []) {
                $out[$loc] = $row;
            }
        }
        return $out;
    }

    /** 库存调整：POST delta + reason（可选 variant_id） */
    public static function shopProductStock(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        try {
            Shop::adjustStock(
                $sid,
                (string) $args['id'],
                (int) ($in['delta'] ?? 0),
                (string) ($in['reason'] ?? ''),
                (string) ($c['user']['email'] ?? ''),
                (string) ($in['variant_id'] ?? '')
            );
            self::go((string) $c['site']['slug'], '/shop/products/' . rawurlencode((string) $args['id']), '库存已调整');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/products/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    /* ---------------- 商城：商品分类 ---------------- */

    public static function shopCategories(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Res::html(Views::admin('shop_categories', [
            'site' => $c['site'],
            'categories' => Shop::categoryFlat((string) $c['site']['id'], false),
        ], $c, '商品分类'));
    }

    public static function shopCategoryNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Res::html(Views::admin('shop_category_edit', [
            'site' => $c['site'],
            'category' => null,
            'parents' => Shop::categoryFlat((string) $c['site']['id'], false),
        ], $c, '新建分类'));
    }

    public static function shopCategoryStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            Shop::createCategory((string) $c['site']['id'], [
                'name' => (string) ($in['name'] ?? ''),
                'slug' => (string) ($in['slug'] ?? ''),
                'parent_id' => (string) ($in['parent_id'] ?? ''),
                'description' => (string) ($in['description'] ?? ''),
                'sort_order' => (string) ($in['sort_order'] ?? '0'),
                'enabled' => !empty($in['enabled']),
            ]);
            self::go((string) $c['site']['slug'], '/shop/categories', '分类已创建');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/categories/new', '', $e->getMessage());
            return;
        }
    }

    public static function shopCategoryEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        $cat = Shop::category((string) $c['site']['id'], (string) $args['id']);
        if (!$cat) {
            self::go((string) $c['site']['slug'], '/shop/categories', '', '分类不存在或已删除');
            return;
        }
        Res::html(Views::admin('shop_category_edit', [
            'site' => $c['site'],
            'category' => $cat,
            'parents' => Shop::categoryFlat((string) $c['site']['id'], false),
        ], $c, '编辑分类'));
    }

    public static function shopCategoryUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $cat = Shop::category($sid, (string) $args['id']);
        if (!$cat) {
            self::go((string) $c['site']['slug'], '/shop/categories', '', '分类不存在或已删除');
            return;
        }
        $in = Req::body();
        try {
            Shop::updateCategory($sid, (string) $cat['id'], [
                'name' => (string) ($in['name'] ?? ''),
                'slug' => (string) ($in['slug'] ?? ''),
                'parent_id' => (string) ($in['parent_id'] ?? ''),
                'description' => (string) ($in['description'] ?? ''),
                'sort_order' => (string) ($in['sort_order'] ?? '0'),
                'enabled' => !empty($in['enabled']),
            ]);
            self::go((string) $c['site']['slug'], '/shop/categories', '分类已保存');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/categories/' . rawurlencode((string) $cat['id']), '', $e->getMessage());
            return;
        }
    }

    public static function shopCategoryToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Auth::assertCsrf();
        try {
            $cat = Shop::toggleCategory((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/categories', empty($cat['enabled']) ? '分类已停用' : '分类已启用');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/categories', '', $e->getMessage());
        }
    }

    public static function shopCategoryDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-categories');
        Auth::assertCsrf();
        try {
            Shop::deleteCategory((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/categories', '分类已删除（其商品归为未分类）');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/categories', '', $e->getMessage());
        }
    }

    /* ---------------- 商城：运费分区 ---------------- */

    public static function shopShippingZones(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Res::html(Views::admin('shop_shipping', [
            'site' => $c['site'],
            'zones' => Shop::shippingZones((string) $c['site']['id'], false),
        ], $c, '运费分区'));
    }

    public static function shopShippingZoneNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Res::html(Views::admin('shop_shipping_edit', [
            'site' => $c['site'],
            'zone' => null,
        ], $c, '新建运费分区'));
    }

    public static function shopShippingZoneStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Auth::assertCsrf();
        try {
            Shop::createShippingZone((string) $c['site']['id'], self::shopShippingZoneInput(Req::body()));
            self::go((string) $c['site']['slug'], '/shop/shipping', '分区已创建');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/shipping/new', '', $e->getMessage());
            return;
        }
    }

    public static function shopShippingZoneEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        $zone = Shop::shippingZone((string) $c['site']['id'], (string) $args['id']);
        if (!$zone) {
            self::go((string) $c['site']['slug'], '/shop/shipping', '', '分区不存在或已删除');
            return;
        }
        Res::html(Views::admin('shop_shipping_edit', [
            'site' => $c['site'],
            'zone' => $zone,
        ], $c, '编辑运费分区'));
    }

    public static function shopShippingZoneUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $zone = Shop::shippingZone($sid, (string) $args['id']);
        if (!$zone) {
            self::go((string) $c['site']['slug'], '/shop/shipping', '', '分区不存在或已删除');
            return;
        }
        try {
            Shop::updateShippingZone($sid, (string) $zone['id'], self::shopShippingZoneInput(Req::body()));
            self::go((string) $c['site']['slug'], '/shop/shipping', '分区已保存');
            return;
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/shipping/' . rawurlencode((string) $zone['id']), '', $e->getMessage());
            return;
        }
    }

    public static function shopShippingZoneToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Auth::assertCsrf();
        try {
            $z = Shop::toggleShippingZone((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/shipping', empty($z['enabled']) ? '分区已停用' : '分区已启用');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/shipping', '', $e->getMessage());
        }
    }

    public static function shopShippingZoneDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-shipping');
        Auth::assertCsrf();
        try {
            Shop::deleteShippingZone((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/shipping', '分区已删除');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/shipping', '', $e->getMessage());
        }
    }

    /** 运费分区表单入参（金额字段元 → 分） */
    private static function shopShippingZoneInput(array $in): array
    {
        return [
            'name' => (string) ($in['name'] ?? ''),
            'cities' => (string) ($in['cities'] ?? ''),
            'mode' => (string) ($in['mode'] ?? 'flat'),
            'flat_cents' => (string) Shop::yuanToCents((string) ($in['flat_yuan'] ?? '0')),
            'per_item_cents' => (string) Shop::yuanToCents((string) ($in['per_item_yuan'] ?? '0')),
            'per_kg_cents' => (string) Shop::yuanToCents((string) ($in['per_kg_yuan'] ?? '0')),
            'free_threshold_cents' => (string) Shop::yuanToCents((string) ($in['free_threshold_yuan'] ?? '0')),
            'sort_order' => (string) ($in['sort_order'] ?? '0'),
            'enabled' => !empty($in['enabled']),
        ];
    }

    /* ---------------- 商城：评价 ---------------- */

    public static function shopReviews(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-reviews');
        $sid = (string) $c['site']['id'];
        $status = trim((string) (Req::query('status') ?? ''));
        if ($status !== '' && !in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $status = '';
        }
        $rows = Shop::reviews($sid, '', $status);
        $names = [];
        foreach (array_unique(array_column($rows, 'product_id')) as $pid) {
            $p = Shop::get($sid, (string) $pid);
            if ($p !== null) {
                $names[(string) $pid] = (string) $p['name'];
            }
        }
        Res::html(Views::admin('shop_reviews', [
            'site' => $c['site'],
            'reviews' => $rows,
            'status' => $status,
            'productNames' => $names,
        ], $c, '评价'));
    }

    public static function shopReviewApprove(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-reviews');
        Auth::assertCsrf();
        try {
            Shop::setReviewStatus((string) $c['site']['id'], (string) $args['id'], 'approved');
            self::go((string) $c['site']['slug'], '/shop/reviews', '评价已通过');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/reviews', '', $e->getMessage());
        }
    }

    public static function shopReviewReject(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-reviews');
        Auth::assertCsrf();
        try {
            Shop::setReviewStatus((string) $c['site']['id'], (string) $args['id'], 'rejected');
            self::go((string) $c['site']['slug'], '/shop/reviews', '评价已拒绝');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/reviews', '', $e->getMessage());
        }
    }

    public static function shopReviewDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-reviews');
        Auth::assertCsrf();
        try {
            Shop::deleteReview((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/reviews', '评价已删除');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/reviews', '', $e->getMessage());
        }
    }

    /* ---------------- 商城：订单 / 优惠券 / 设置 ---------------- */

    public static function shopOrders(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        $sid = (string) $c['site']['id'];
        $status = trim((string) (Req::query('status') ?? ''));
        $allowed = ['pending', 'paid', 'shipped', 'cancelled', 'refunded'];
        if ($status !== '' && !in_array($status, $allowed, true)) {
            $status = '';
        }
        $q = trim((string) (Req::query('q') ?? ''));
        $page = max(1, (int) (Req::query('page') ?? 1));
        $pg = Shop::ordersPage($sid, $status, $q, $page, 20);
        Res::html(Views::admin('shop_orders', [
            'site' => $c['site'],
            'orders' => $pg['items'],
            'total' => $pg['total'],
            'page' => $pg['page'],
            'pages' => $pg['pages'],
            'q' => $q,
            'status' => $status,
            'currency' => Shop::settings($sid)['currency'],
        ], $c, '订单'));
    }

    /** 订单备注：POST 添加时间线备注 */
    public static function shopOrderNote(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        try {
            Shop::addOrderNote($sid, (string) $args['id'], (string) ($in['note'] ?? ''), (string) ($c['user']['email'] ?? ''));
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '备注已添加');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    /** 订单编辑：POST 收件信息 */
    public static function shopOrderUpdateShipping(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        try {
            Shop::updateOrderShipping($sid, (string) $args['id'], [
                'buyer_name' => (string) ($in['buyer_name'] ?? ''),
                'buyer_email' => (string) ($in['buyer_email'] ?? ''),
                'buyer_phone' => (string) ($in['buyer_phone'] ?? ''),
                'ship_city' => (string) ($in['ship_city'] ?? ''),
                'ship_province' => (string) ($in['ship_province'] ?? ''),
                'ship_country' => (string) ($in['ship_country'] ?? ''),
                'ship_postcode' => (string) ($in['ship_postcode'] ?? ''),
                'ship_address' => (string) ($in['ship_address'] ?? ''),
                'ship_note' => (string) ($in['ship_note'] ?? ''),
            ]);
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '订单信息已保存');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    /** 订单发票（打印友好独立页） */
    public static function shopOrderInvoice(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        $sid = (string) $c['site']['id'];
        $order = Shop::order($sid, (string) $args['id']);
        if (!$order) {
            self::go((string) $c['site']['slug'], '/shop/orders', '', '订单不存在或已删除');
            return;
        }
        $body = Views::render('pages/shop_order_invoice', [
            'site' => $c['site'],
            'order' => $order,
            'currency' => Shop::settings($sid)['currency'],
        ]);
        Res::html('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>发票 ' . Str::h((string) $order['order_no']) . '</title>'
            . '<style>body{font-family:-apple-system,"Segoe UI",sans-serif;color:#111;max-width:720px;margin:32px auto;padding:0 16px}'
            . 'table{width:100%;border-collapse:collapse;margin:12px 0}th,td{padding:8px 6px;border-bottom:1px solid #e5e7eb;text-align:left}'
            . '.num{text-align:right;font-variant-numeric:tabular-nums}.tot{font-weight:700}'
            . '@media print{.no-print{display:none}}</style></head><body>' . $body . '</body></html>');
    }

    public static function shopOrderEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        $order = Shop::order((string) $c['site']['id'], (string) $args['id']);
        if (!$order) {
            self::go((string) $c['site']['slug'], '/shop/orders', '', '订单不存在或已删除');
            return;
        }
        Res::html(Views::admin('shop_order_edit', [
            'site' => $c['site'],
            'order' => $order,
            'currency' => Shop::settings((string) $c['site']['id'])['currency'],
            'refunds' => Shop::refunds((string) $c['site']['id'], (string) $order['id']),
            'notes' => Shop::orderNotes((string) $c['site']['id'], (string) $order['id']),
        ], $c, '订单 ' . (string) $order['order_no']));
    }

    /** 订单退款：金额（元）+ 原因 + 是否回补库存 */
    public static function shopOrderRefund(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $in = Req::body();
        $amount = Shop::yuanToCents((string) ($in['amount_yuan'] ?? '0'));
        try {
            Shop::createRefund($sid, (string) $args['id'], $amount, (string) ($in['reason'] ?? ''), !empty($in['restock']), (string) ($c['user']['email'] ?? ''));
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '退款已记录');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    /** 订单状态流转：?to=paid|shipped|cancelled|refunded&ref=…（手动核销/发货） */
    public static function shopOrderStatus(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        Auth::assertCsrf();
        $to = trim((string) Req::input('to', ''));
        $ref = trim((string) Req::input('ref', ''));
        try {
            Shop::setOrderStatus((string) $c['site']['id'], (string) $args['id'], $to, $ref);
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '订单已更新');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/orders/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    /* ---------------- 优惠券 ---------------- */

    public static function shopCoupons(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Res::html(Views::admin('shop_coupons', [
            'site' => $c['site'],
            'coupons' => Shop::coupons((string) $c['site']['id']),
        ], $c, '优惠券'));
    }

    public static function shopCouponNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Res::html(Views::admin('shop_coupon_edit', ['site' => $c['site'], 'coupon' => null, 'values' => []], $c, '新建优惠券'));
    }

    public static function shopCouponStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Auth::assertCsrf();
        $in = self::shopCouponInput();
        try {
            Shop::createCoupon((string) $c['site']['id'], $in);
            self::go((string) $c['site']['slug'], '/shop/coupons', '优惠券已创建');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/coupons/new', '', $e->getMessage());
        }
    }

    public static function shopCouponEdit(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        $coupon = Shop::coupon((string) $c['site']['id'], (string) $args['id']);
        if (!$coupon) {
            self::go((string) $c['site']['slug'], '/shop/coupons', '', '优惠券不存在');
            return;
        }
        Res::html(Views::admin('shop_coupon_edit', [
            'site' => $c['site'],
            'coupon' => $coupon,
            'values' => ['percent' => '折扣（% 0-100）', 'fixed' => '立减（分）'],
        ], $c, '编辑优惠券'));
    }

    public static function shopCouponUpdate(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Auth::assertCsrf();
        $in = self::shopCouponInput();
        try {
            Shop::updateCoupon((string) $c['site']['id'], (string) $args['id'], $in);
            self::go((string) $c['site']['slug'], '/shop/coupons', '优惠券已保存');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/coupons/' . rawurlencode((string) $args['id']), '', $e->getMessage());
        }
    }

    public static function shopCouponToggle(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Auth::assertCsrf();
        try {
            $cp = Shop::toggleCoupon((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/coupons', empty($cp['enabled']) ? '优惠券已停用' : '优惠券已启用');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/coupons', '', $e->getMessage());
        }
    }

    public static function shopCouponDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-coupons');
        Auth::assertCsrf();
        try {
            Shop::deleteCoupon((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/coupons', '优惠券已删除');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/coupons', '', $e->getMessage());
        }
    }

    private static function shopCouponInput(): array
    {
        $in = Req::body();
        return [
            'code' => (string) ($in['code'] ?? ''),
            'type' => (string) ($in['type'] ?? 'fixed'),
            'value' => (string) ($in['value'] ?? '0'),
            'min_total_cents' => (string) Shop::yuanToCents((string) ($in['min_total_yuan'] ?? '0')),
            'max_uses' => (string) ($in['max_uses'] ?? '0'),
            'per_customer_limit' => (string) ($in['per_customer_limit'] ?? '0'),
            'applies_to' => (string) ($in['applies_to'] ?? 'all'),
            'applies_ids' => (string) ($in['applies_ids'] ?? ''),
            'auto' => !empty($in['auto']),
            'starts_at' => (string) ($in['starts_at'] ?? ''),
            'ends_at' => (string) ($in['ends_at'] ?? ''),
            'enabled' => !empty($in['enabled']),
        ];
    }

    /* ---------------- 商城设置（开关 / 货币 / 运费 / 下单通知） ---------------- */

    public static function shopSettings(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-settings');
        $sid = (string) $c['site']['id'];
        $settings = Shop::settings($sid);
        $settings['market_currencies_list'] = Shop::marketCurrencies($sid);
        $settings['fx_rates_arr'] = json_decode((string) ($settings['fx_rates'] ?? ''), true) ?: [];
        Res::html(Views::admin('shop_settings', [
            'site' => $c['site'],
            'settings' => $settings,
        ], $c, '商城设置'));
    }

    /** 客户列表（只读；按邮箱/姓名/手机搜索） */
    public static function shopCustomers(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-customers');
        $sid = (string) $c['site']['id'];
        $q = trim((string) (Req::query('q') ?? ''));
        $rows = Shop::customers($sid, $q, 200);
        Res::html(Views::admin('shop_customers', [
            'site' => $c['site'],
            'customers' => $rows,
            'q' => $q,
        ], $c, '客户'));
    }

    /** 客户详情（只读：基础信息 + 地址簿 + 心愿单 + 订单数） */
    public static function shopCustomerDetail(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-customers');
        $sid = (string) $c['site']['id'];
        $cid = trim((string) $args['id']);
        $row = Db::one('SELECT * FROM shop_customers WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$cid, $sid]);
        if (!$row) {
            self::go((string) $c['site']['slug'], '/shop/customers', '', '客户不存在或已删除');
            return;
        }
        $orders = Db::all('SELECT COUNT(*) AS n, COALESCE(SUM(total_cents),0) AS total FROM shop_orders WHERE site_id = ? AND buyer_email = ? AND deleted_at IS NULL', [$sid, (string) $row['email']]);
        Res::html(Views::admin('shop_customer_detail', [
            'site' => $c['site'],
            'customer' => $row,
            'addresses' => Shop::addresses($sid, $cid),
            'wishlist' => Shop::wishlistItems($sid, $cid, (string) $row['email'], 100),
            'order_stats' => $orders,
        ], $c, '客户详情'));
    }

    /* ---------------- 弃单挽回（S23） ---------------- */

    /** 弃单列表（有商品未下单的购物车） */
    public static function shopAbandoned(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-abandoned');
        $sid = (string) $c['site']['id'];
        $q = trim((string) (Req::query('q') ?? ''));
        $minAge = max(0, (int) (Req::query('min_age_minutes') ?? 0));
        $rows = Shop::abandonedCarts($sid, $minAge, 200, $q);
        $settings = Shop::settings($sid);
        Res::html(Views::admin('shop_abandoned', [
            'site' => $c['site'],
            'carts' => $rows,
            'q' => $q,
            'min_age_minutes' => $minAge,
            'abandoned_remind_enabled' => $settings['abandoned_remind_enabled'] === '1',
            'currency' => $settings['currency'],
        ], $c, '弃单'));
    }

    /** 发弃单提醒邮件（需车有 buyer_email 或显式邮箱） */
    public static function shopAbandonedRemind(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-abandoned');
        $sid = (string) $c['site']['id'];
        Auth::assertCsrf();
        $cartId = trim((string) Req::input('cart_id', ''));
        $email = trim((string) Req::input('email', ''));
        $res = Shop::remindAbandonedCart($sid, $cartId, $email !== '' ? $email : null);
        $msg = $res['sent'] ? '已发送弃单提醒' : ($res['ok'] ? '未发送：' . $res['error'] : '失败：' . $res['error']);
        Audit::log('shop.cart.abandoned_remind', $sid, 'shop_cart', $cartId, ['email' => $email, 'sent' => $res['sent']]);
        self::go((string) $c['site']['slug'], '/shop/abandoned', $msg);
    }

    /** 标记弃单状态（ignored） */
    public static function shopAbandonedMark(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-abandoned');
        $sid = (string) $c['site']['id'];
        Auth::assertCsrf();
        $cartId = trim((string) Req::input('cart_id', ''));
        Shop::setAbandonedStatus($sid, $cartId, 'ignored');
        self::go((string) $c['site']['slug'], '/shop/abandoned', '已标记忽略');
    }

    /**
     * 线上支付网关入站 Webhook（Stripe / PayPal）。
     * CSRF 豁免：不走 ctx()，显式按 slug 解析站点 + 网关签名校验。
     * 成功 → setOrderStatus(paid, ref)；失败/未识别 → 404。
     */
    public static function shopPaymentWebhook(array $args): void
    {
        // 非 ctx()（不 requireUser）：直接按 slug 解析站点，校验网关签名
        $slug = rawurldecode((string) $args['site']);
        $site = Db::one('SELECT * FROM sites WHERE slug = ? AND deleted_at IS NULL', [$slug]);
        if (!$site) {
            Res::json(['ok' => false, 'error' => 'site not found'], 404);
            return;
        }
        $sid = (string) $site['id'];
        $s = Shop::settings($sid);
        $gwId = (string) ($s['payment_gateway'] ?? 'manual');
        $gw = Shop::gateway($sid, $gwId);
        if ($gw === null) {
            Res::json(['ok' => false, 'error' => 'gateway not configured'], 404);
            return;
        }
        $req = [
            'signature' => (string) (Req::header('X-Stripe-Signature') ?? ''),
            'transmission_id' => (string) (Req::header('PAYPAL-TRANSMISSION-ID') ?? ''),
            'raw_body' => (string) file_get_contents('php://input'),
            // 支付宝：异步通知为 form 参数（含 sign）；微信 Native：XML 回调在 raw_body
            'params' => Req::method() === 'POST' ? Req::body() : [],
        ];
        $hook = $gw->webhook($sid, $req);
        if ($hook === null) {
            Res::json(['ok' => false, 'error' => 'invalid signature or unsupported event'], 400);
            return;
        }
        $ref = (string) $hook['order_ref'];
        $order = Shop::orderByGatewayRef($sid, $ref);
        if ($order === null) {
            Res::json(['ok' => false, 'error' => 'order not found for ref'], 404);
            return;
        }
        if (in_array((string) $order['status'], ['paid', 'shipped', 'refunded'], true)) {
            Res::json(['ok' => true, 'skipped' => 'already settled', 'order_no' => $order['order_no']]);
            return;
        }
        $upd = Shop::setOrderStatus($sid, (string) $order['id'], 'paid', $ref);
        Res::json(['ok' => true, 'order_no' => (string) $upd['order_no'], 'status' => (string) $upd['status']]);
    }

    /** 销售报表（KPI + 趋势 + 排行 + 维度拆分） */
    public static function shopReport(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-report');
        $sid = (string) $c['site']['id'];
        $range = trim((string) (Req::query('range') ?? '30d'));
        if (!in_array($range, ['7d', '30d', '90d', 'all'], true)) {
            $range = '30d';
        }
        $groupBy = trim((string) (Req::query('groupBy') ?? 'day'));
        if (!in_array($groupBy, ['day', 'week', 'month'], true)) {
            $groupBy = 'day';
        }
        $rep = Shop::salesReport($sid, $range, $groupBy);
        Res::html(Views::admin('shop_report', [
            'site' => $c['site'],
            'report' => $rep,
            'range' => $range,
            'groupBy' => $groupBy,
            'currency' => $rep['currency'],
        ], $c, '销售报表'));
    }

    /** 销售报表 CSV 导出 */
    public static function shopReportCsv(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-report');
        $sid = (string) $c['site']['id'];
        $range = trim((string) (Req::query('range') ?? '30d'));
        if (!in_array($range, ['7d', '30d', '90d', 'all'], true)) {
            $range = '30d';
        }
        $rows = Shop::salesReportCsv($sid, $range);
        $file = 'shop-report-' . (string) $c['site']['slug'] . '-' . date('Ymd-His') . '.csv';
        Res::header('Content-Type', 'text/csv; charset=utf-8');
        Res::header('Content-Disposition', 'attachment; filename="' . rawurlencode($file) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\uFEFF");
        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    /* ---------------- 商品 / 订单 CSV 导入导出（S19） ---------------- */

    /** 商品 CSV 模板下载（仅表头，供填写导入） */
    public static function shopProductsTemplate(array $args): void
    {
        self::ctx((string) $args['site'], 'shop-products');
        Res::header('Content-Type', 'text/csv; charset=utf-8');
        Res::header('Content-Disposition', 'attachment; filename="shop-products-template.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\uFEFF");
        fputcsv($out, Shop::PRODUCT_CSV_COLUMNS, ',', '"', '\\');
        fclose($out);
        exit;
    }

    /** 商品导出 CSV */
    public static function shopProductsExportCsv(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        $rows = Shop::exportProductsCsv((string) $c['site']['id']);
        $file = 'shop-products-' . (string) $c['site']['slug'] . '-' . date('Ymd-His') . '.csv';
        Res::header('Content-Type', 'text/csv; charset=utf-8');
        Res::header('Content-Disposition', 'attachment; filename="' . rawurlencode($file) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\uFEFF");
        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    /** 订单导出 CSV */
    public static function shopOrdersExportCsv(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-orders');
        $status = trim((string) (Req::query('status') ?? ''));
        if ($status !== '' && !in_array($status, ['pending', 'paid', 'shipped', 'cancelled', 'refunded'], true)) {
            $status = '';
        }
        $rows = Shop::exportOrdersCsv((string) $c['site']['id'], $status);
        $file = 'shop-orders-' . (string) $c['site']['slug'] . '-' . date('Ymd-His') . '.csv';
        Res::header('Content-Type', 'text/csv; charset=utf-8');
        Res::header('Content-Disposition', 'attachment; filename="' . rawurlencode($file) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\uFEFF");
        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    /** 商品导入 CSV：上传解析 → 逐行创建/更新 → PRG 回列表（带统计与首条错误） */
    public static function shopProductsImport(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-products');
        Auth::assertCsrf();
        $sid = (string) $c['site']['id'];
        $file = $_FILES['csv'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            self::go((string) $c['site']['slug'], '/shop/products', '', '未收到 CSV 文件');
            return;
        }
        if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
            self::go((string) $c['site']['slug'], '/shop/products', '', 'CSV 文件不超过 5MB');
            return;
        }
        $content = (string) file_get_contents((string) $file['tmp_name']);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        $rows = [];
        foreach ($lines as $ln) {
            if (trim($ln) === '') {
                continue;
            }
            $rec = str_getcsv($ln, ',', '"', '\\');
            $rec = array_map(static fn($v) => trim((string) $v), (array) $rec);
            $rows[] = self::alignCsvRow(Shop::PRODUCT_CSV_COLUMNS, $rec);
        }
        $res = Shop::importProductsCsv($sid, $rows);
        $msg = '导入完成：新增 ' . $res['created'] . '，更新 ' . $res['updated'] . '，跳过 ' . $res['skipped'];
        if ($res['errors'] !== []) {
            $first = $res['errors'][0];
            $msg .= '；第 ' . (int) $first['row'] . ' 行：' . $first['message'];
        }
        self::go((string) $c['site']['slug'], '/shop/products', $res['skipped'] === 0 ? $msg : $msg, $res['skipped'] !== 0 ? '' : '');
    }

    /** 将一条 CSV 记录对齐到固定列（缺列补空、多余忽略）。 */
    private static function alignCsvRow(array $columns, array $rec): array
    {
        $out = [];
        foreach ($columns as $i => $col) {
            $out[$col] = (string) ($rec[$i] ?? '');
        }
        return $out;
    }

    public static function shopSettingsSave(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-settings');
        Auth::assertCsrf();
        $in = Req::body();
        $sid = (string) $c['site']['id'];
        $enabled = !empty($in['enabled']) ? '1' : '0';
        $currency = strtoupper(trim((string) ($in['currency'] ?? '')));
        $mode = (string) ($in['shipping_mode'] ?? 'flat');
        if (!in_array($mode, ['free', 'flat', 'per_item', 'weight', 'threshold_free'], true)) {
            $mode = 'flat';
        }
        $notify = !empty($in['notify_on_order']) ? '1' : '0';
        Shop::setSetting($sid, 'enabled', $enabled);
        if ($currency !== '') {
            Shop::setSetting($sid, 'currency', $currency);
        }
        Shop::setSetting($sid, 'shipping_mode', $mode);
        Shop::setSetting($sid, 'shipping_flat_cents', (string) Shop::yuanToCents((string) ($in['shipping_flat_yuan'] ?? '0')));
        Shop::setSetting($sid, 'shipping_per_item_cents', (string) Shop::yuanToCents((string) ($in['shipping_per_item_yuan'] ?? '0')));
        Shop::setSetting($sid, 'shipping_weight_per_kg_cents', (string) Shop::yuanToCents((string) ($in['shipping_weight_per_kg_yuan'] ?? '0')));
        Shop::setSetting($sid, 'free_threshold_cents', (string) Shop::yuanToCents((string) ($in['free_threshold_yuan'] ?? '0')));
        Shop::setSetting($sid, 'notify_on_order', $notify);
        Shop::setSetting($sid, 'shop_email_enabled', !empty($in['shop_email_enabled']) ? '1' : '0');
        Shop::setSetting($sid, 'abandoned_remind_enabled', !empty($in['abandoned_remind_enabled']) ? '1' : '0');
        Shop::setSetting($sid, 'wishlist_price_drop_enabled', !empty($in['wishlist_price_drop_enabled']) ? '1' : '0');
        Shop::setSetting($sid, 'tax_enabled', !empty($in['tax_enabled']) ? '1' : '0');
        $taxRate = trim((string) ($in['tax_rate'] ?? '0'));
        if (!is_numeric($taxRate) || (float) $taxRate < 0) {
            $taxRate = '0';
        }
        Shop::setSetting($sid, 'tax_rate', (string) (float) $taxRate);
        Shop::setSetting($sid, 'tax_inclusive', !empty($in['tax_inclusive']) ? '1' : '0');
        $gw = (string) ($in['payment_gateway'] ?? 'manual');
        if (!array_key_exists($gw, Shop::gateways($sid))) {
            $gw = 'manual';
        }
        Shop::setSetting($sid, 'payment_gateway', $gw);
        // 线上支付网关凭据（打码占位 '********' = 保留原值；留空 = 清除；填新值 = 更新）
        foreach (['stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_id', 'paypal_client_secret', 'alipay_app_id', 'alipay_private_key', 'alipay_public_key', 'wechat_mch_id', 'wechat_app_id', 'wechat_api_key'] as $credKey) {
            $val = trim((string) ($in[$credKey] ?? ''));
            if ($val === '********') {
                continue; // 占位符 = 保留原值，不动
            }
            Shop::setSetting($sid, $credKey, $val);
        }
        Shop::setSetting($sid, 'paypal_sandbox', !empty($in['paypal_sandbox']) ? '1' : '0');
        Shop::setSetting($sid, 'alipay_sandbox', !empty($in['alipay_sandbox']) ? '1' : '0');
        Shop::setSetting($sid, 'wechat_sandbox', !empty($in['wechat_sandbox']) ? '1' : '0');
        // 多币种/市场：市场货币 + 汇率（基础币→各币）
        $marketCurrencies = array_values(array_filter(array_map(static function ($v) {
            return strtoupper(trim((string) $v));
        }, preg_split('/[,，;]/', trim((string) ($in['market_currencies'] ?? ''))) ?: []), static fn($c) => $c !== ''));
        Shop::setSetting($sid, 'market_currencies', json_encode($marketCurrencies, JSON_UNESCAPED_UNICODE));
        $fx = [];
        foreach (array_keys($marketCurrencies) as $i) {
            $code = $marketCurrencies[$i];
            $val = trim((string) (($in['fx_' . $code] ?? '') !== '' ? $in['fx_' . $code] : ''));
            if ($val !== '' && is_numeric($val) && (float) $val > 0) {
                $fx[$code] = (float) $val;
            }
        }
        Shop::setSetting($sid, 'fx_rates', json_encode($fx, JSON_UNESCAPED_UNICODE));
        self::go((string) $c['site']['slug'], '/shop/settings', '商城设置已保存');
    }

    /* ---------------- S25 礼品卡 ---------------- */

    public static function shopGiftCards(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-gift-cards');
        $status = trim((string) (Req::query('status') ?? ''));
        Res::html(Views::admin('shop_gift_cards', [
            'site' => $c['site'],
            'cards' => Shop::giftCards((string) $c['site']['id'], $status),
            'status' => $status,
        ], $c, '礼品卡'));
    }

    public static function shopGiftCardNew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-gift-cards');
        Res::html(Views::admin('shop_gift_card_edit', ['site' => $c['site'], 'values' => []], $c, '生成礼品卡'));
    }

    public static function shopGiftCardStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-gift-cards');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            $out = Shop::createGiftCards((string) $c['site']['id'], Shop::yuanToCents((string) ($in['amount_yuan'] ?? '0')), max(1, (int) ($in['count'] ?? 1)), $in);
            self::go((string) $c['site']['slug'], '/shop/gift-cards', '已生成 ' . count($out) . ' 张礼品卡');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/gift-cards/new', '', $e->getMessage());
        }
    }

    /* ---------------- S25 数字商品 ---------------- */

    public static function shopDigital(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-digital');
        $sid = (string) $c['site']['id'];
        $products = array_values(array_filter(
            Shop::list($sid, false, false, '', ['limit' => 200]),
            static fn(array $p): bool => (int) ($p['digital'] ?? 0) === 1
        ));
        Res::html(Views::admin('shop_digital', ['site' => $c['site'], 'products' => $products], $c, '数字商品'));
    }

    /* ---------------- S25 捆绑销售 ---------------- */

    public static function shopBundles(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-bundles');
        Res::html(Views::admin('shop_bundles', [
            'site' => $c['site'],
            'bundles' => Shop::bundles((string) $c['site']['id']),
        ], $c, '捆绑销售'));
    }

    public static function shopBundleStore(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-bundles');
        Auth::assertCsrf();
        $in = Req::body();
        try {
            Shop::createBundle((string) $c['site']['id'], $in + [
                'bundle_price_cents' => Shop::yuanToCents((string) ($in['bundle_price_yuan'] ?? '0')),
                'discount_cents' => Shop::yuanToCents((string) ($in['discount_yuan'] ?? '0')),
            ]);
            self::go((string) $c['site']['slug'], '/shop/bundles', '捆绑已创建');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/bundles', '', $e->getMessage());
        }
    }

    public static function shopBundleDelete(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-bundles');
        Auth::assertCsrf();
        Shop::deleteBundle((string) $c['site']['id'], (string) $args['id']);
        self::go((string) $c['site']['slug'], '/shop/bundles', '捆绑已删除');
    }

    /* ---------------- S25 订阅 ---------------- */

    public static function shopSubscriptions(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-subscriptions');
        $status = trim((string) (Req::query('status') ?? ''));
        Res::html(Views::admin('shop_subscriptions', [
            'site' => $c['site'],
            'subs' => Shop::subscriptions((string) $c['site']['id'], $status),
            'status' => $status,
        ], $c, '订阅'));
    }

    public static function shopSubscriptionStatus(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-subscriptions');
        Auth::assertCsrf();
        $status = (string) (Req::input('status', ''));
        try {
            Shop::setSubscriptionStatus((string) $c['site']['id'], (string) $args['id'], $status);
            self::go((string) $c['site']['slug'], '/shop/subscriptions', '订阅状态已更新');
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/subscriptions', '', $e->getMessage());
        }
    }

    public static function shopSubscriptionRenew(array $args): void
    {
        $c = self::ctx((string) $args['site'], 'shop-subscriptions');
        Auth::assertCsrf();
        try {
            $order = Shop::renewSubscription((string) $c['site']['id'], (string) $args['id']);
            self::go((string) $c['site']['slug'], '/shop/subscriptions', '续费已造单：' . (string) ($order['order_no'] ?? ''));
        } catch (HttpError $e) {
            self::go((string) $c['site']['slug'], '/shop/subscriptions', '', $e->getMessage());
        }
    }
}

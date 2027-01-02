<?php
/**
 * 渔夫建站 · 单入口
 * 走 PHP-FPM / 内置服务器均可；document root 指向 public/。
 * 约束：真实后端地址、对象存储 endpoint 只出现在服务端配置里，页面不暴露。
 */
declare(strict_types=1);

// 内置服务器（php -S）以本文件为 router，静态资源命中后直接交回给服务器处理
$__uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if (PHP_SAPI === 'cli-server' && $__uri !== '/' && !str_ends_with($__uri, '.php') && is_file(__DIR__ . $__uri)) {
    return false;
}

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Auth.php';
require $root . '/app/Repo.php';
require $root . '/app/Ads.php';
require $root . '/app/AdChannels.php';
require $root . '/app/AdsMeta.php';
require $root . '/app/Consent.php';
require $root . '/app/Notifications.php';
require $root . '/app/Contact.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Variants.php';
require $root . '/app/Souls.php';
require $root . '/app/Storage.php';
require $root . '/app/Doppelganger.php';
require $root . '/app/ResponsePool.php';
require $root . '/app/Taxonomy.php';
require $root . '/app/Routes.php';
require $root . '/app/Blocks.php';
require $root . '/app/PageDesign.php';
require $root . '/app/Ai.php';
require $root . '/app/Shortcodes.php';
require $root . '/app/Shop.php';
require $root . '/app/PublicSiteShell.php';
require $root . '/app/Render.php';
require $root . '/app/Templates.php';
require_once $root . '/app/CssScope.php';
require_once $root . '/app/ElementDocument.php';
require_once $root . '/app/DesignTokens.php';
require_once $root . '/app/ElementTemplates.php';
require_once $root . '/app/ElementRenderer.php';
require_once $root . '/app/ElementPortability.php';
require_once $root . '/app/ElementPresets.php';
require_once $root . '/app/HtmlAssets.php';
require_once $root . '/app/HtmlSlots.php';
require_once $root . '/app/HtmlNodeEdit.php';
require $root . '/app/TemplateTags.php';
require $root . '/app/Views.php';
require $root . '/app/Update.php';
require $root . '/app/Migrator.php';
require $root . '/app/Access.php';
require $root . '/app/Preview.php';
require $root . '/app/Controllers/AiAdmin.php';
require $root . '/app/Controllers/Admin.php';
require $root . '/app/Controllers/Api.php';
require $root . '/app/Controllers/AuthPages.php';
require $root . '/app/Controllers/PublicSite.php';
require $root . '/app/Controllers/Landing.php';
require $root . '/app/Controllers/Mcp.php';
require $root . '/app/Plugins/Hooks.php';
require $root . '/app/Plugins/PluginManifest.php';
require $root . '/app/Plugins/PluginManager.php';

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}

Env::load($root . '/.env');
if (!Env::get('APP_SECRET')) {
    http_response_code(500);
    echo 'APP_SECRET 未配置';
    exit;
}

$dbPath = Env::dbPath();
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

// 数据表兜底迁移：仅在 .env 显式开 AUTO_MIGRATE=true 时生效（默认关，正常站点走发布链迁移）。
// 开启后每个请求最多做一次轻量签名比对（60 秒闸门 + 文件锁），发现新迁移自动应用，失败只记日志不拦请求。
Migrator::autoApply();

// 第三方扩展：只加载后台启用且版本满足的扩展（入口里用 Hooks::on 注册扩展点）
PluginManager::boot($root);

$method = Req::method();
$path = Req::path();
$startedAt = microtime(true);
register_shutdown_function(static function () use ($method, $path, $startedAt): void {
    $status = function_exists('http_response_code') ? (int) http_response_code() : 0;
    Log::access($method, $path, $status, (int) ((microtime(true) - $startedAt) * 1000));
});

set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof HttpError) {
        Res::err($e->errorCode, $e->getMessage(), $e->status);
    }
    Log::error($e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()]);
    $rid = Str::shortuuid();
    Log::warn('unhandled-500', ['request_id' => $rid, 'msg' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
    if (str_starts_with(Req::path(), '/admin/') || str_contains(Req::header('accept'), 'text/html')) {
        http_response_code(500);
        header('X-Request-Id: ' . $rid);
        echo '<!doctype html><meta charset="utf-8"><title>500</title>'
           . '<body style="font:14px/1.7 system-ui;background:#f6f7f9;color:#111;padding:24px">'
           . '<h1 style="font-size:20px">服务内部错误（500）</h1>'
           . '<p>请求 ID：<code>' . $rid . '</code></p>'
           . '<p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</p>'
           . '<p>请查看服务端日志：<code>data/logs/app-*.jsonl</code> 或 <code>data/logs/update.log</code>。</p>'
           . '<p><a href="javascript:history.back()">返回上一页</a></p></body>';
        return;
    }
    Res::err('INTERNAL', '服务内部错误，请稍后重试（request_id 可查日志）', 500);
});

/* ============ 1. 细路由（后台 / API / 认证） ============ */
$r = new Router();

// 临时探针
$r->get('/probe-zz', static function (array $a): void {
    $ref = new ReflectionProperty(Router::class, 'routes');
    $ref->setAccessible(true);
    $rows = array_map(static fn($x) => $x['method'] . ' ' . $x['pattern'], $ref->getValue(new Router()));
    Res::json(['probe' => 'ok']);
});

// 临时探针
$r->get('/admin/_routes', static function (array $a): void {
    $ref = new ReflectionProperty(Router::class, 'routes');
    $ref->setAccessible(true);
    $obj = Router::class;
    Res::json(['n' => 1]);
});

// 健康检查
$r->get('/healthz', static function (array $a): void {
    Res::json(['ok' => true, 'time' => Str::now(), 'mt' => filemtime(__FILE__), 'n' => substr_count((string) file_get_contents(__FILE__), '$r->get')]);
});

// 版本查询（公开，供外部监控/自动升级服务轮询）
$r->get('/_version', static function (array $a): void {
    $info = \Update::check(true);
    Res::json([
        'current' => \Update::current(),
        'latest' => (string) ($info['latest'] ?? ''),
        'update_available' => (bool) ($info['update_available'] ?? false),
        'error' => (string) ($info['error'] ?? ''),
    ]);
});

// HTTP 触发自动更新（供外部 cron 服务或监控系统调用，无需登录）
// 用法：POST /_update?token=<UPDATE_WEBHOOK_TOKEN>
//   mode=check  (默认) — 仅检查，返回是否有新版本
//   mode=apply           — 检查并自动安装（安全：仅安装更新版本，自动备份+回滚）
$r->post('/_update', static function (array $a): void {
    $token = trim((string) (Env::get('UPDATE_WEBHOOK_TOKEN') ?? ''));
    $reqToken = trim((string) (Req::query('token') ?? ''));
    if ($token !== '' && $reqToken !== $token) {
        Res::err('UNAUTHORIZED', '无效的更新令牌', 401);
        return;
    }
    $mode = (string) (Req::query('mode') ?? 'check');
    $info = \Update::check(true);
    if (!$info['ok']) {
        Res::json(['ok' => false, 'error' => (string) ($info['error'] ?? '检查更新失败'), 'current' => \Update::current()]);
        return;
    }
    if ($mode === 'apply') {
        if (empty($info['update_available'])) {
            Res::json(['ok' => true, 'already_latest' => true, 'current' => \Update::current(), 'latest' => (string) ($info['latest'] ?? '')]);
            return;
        }
        $result = \Update::apply($info);
        Res::json(array_merge(['ok' => (bool) ($result['ok'] ?? false), 'from' => (string) ($result['from'] ?? ''), 'to' => (string) ($result['to'] ?? '')], $result));
        return;
    }
    Res::json(['ok' => true, 'update_available' => (bool) ($info['update_available'] ?? false), 'current' => \Update::current(), 'latest' => (string) ($info['latest'] ?? '')]);
});

// 认证
$r->get('/login', static fn(array $a) => AuthPages::show('login'));
$r->post('/login', [AuthPages::class, 'login']);
$r->get('/login/magic', [AuthPages::class, 'magicLogin']);
$r->get('/register', static fn(array $a) => AuthPages::show('register'));
$r->post('/register', [AuthPages::class, 'register']);
$r->post('/logout', [AuthPages::class, 'logout']);
$r->get('/onboarding', [AuthPages::class, 'onboarding']);
$r->post('/onboarding', [AuthPages::class, 'onboarding']);

// 后台
$r->get('/admin', [Admin::class, 'index']);
// 租户管理（平台级，非站点级）
$r->get('/admin/tenants', [Admin::class, 'tenants']);
$r->get('/admin/tenants/new', [Admin::class, 'tenantNew']);
$r->post('/admin/tenants/new', [Admin::class, 'tenantStore']);
$r->get('/admin/tenants/{id}', [Admin::class, 'tenantEdit']);
$r->post('/admin/tenants/{id}', [Admin::class, 'tenantUpdate']);
$r->post('/admin/tenants/{id}/status', [Admin::class, 'tenantStatus']);
// 导航菜单管理
$r->get('/admin/s/{site}/menus', [Admin::class, 'menus']);
$r->post('/admin/s/{site}/menus', [Admin::class, 'menuCreate']);
$r->post('/admin/s/{site}/menus/{id}', [Admin::class, 'menuUpdate']);
$r->post('/admin/s/{site}/menus/{id}/delete', [Admin::class, 'menuDelete']);
$r->get('/admin/s/{site}', [Admin::class, 'dashboard']);
$r->get('/admin/s/{site}/setup', [Admin::class, 'setup']);
$r->get('/admin/s/{site}/collections', [Admin::class, 'collections']);
$r->post('/admin/s/{site}/collections', [Admin::class, 'collectionCreate']);
$r->get('/admin/s/{site}/collections/new', [Admin::class, 'collectionNew']);
$r->get('/admin/s/{site}/collections/{id}', [Admin::class, 'collectionEdit']);
$r->post('/admin/s/{site}/collections/{id}', [Admin::class, 'collectionUpdate']);
$r->post('/admin/s/{site}/home', [Admin::class, 'homeSet']);
$r->post('/admin/s/{site}/home/clear', [Admin::class, 'homeClear']);
$r->get('/admin/s/{site}/entries', [Admin::class, 'entries']);
$r->get('/admin/s/{site}/posts', static fn(array $a) => Admin::entries($a + ['collection' => 'posts']));
$r->get('/admin/s/{site}/pages', static fn(array $a) => Admin::entries($a + ['collection' => 'pages']));
$r->get('/admin/s/{site}/entries/new', [Admin::class, 'entryNew']);
$r->post('/admin/s/{site}/entries/new', [Admin::class, 'entryStore']);
// 元素化编辑（命名槽位）：须先于 /entries/{id} 动态段注册，否则被其遮蔽
$r->get('/admin/s/{site}/entries/{id}/slots', [Admin::class, 'entrySlots']);
$r->post('/admin/s/{site}/entries/{id}/slots', [Admin::class, 'entrySlotsSave']);
$r->get('/admin/s/{site}/entries/{id}', [Admin::class, 'entryEdit']);
$r->post('/admin/s/{site}/entries/bulk', [Admin::class, 'entriesBulk']);
$r->post('/admin/s/{site}/entries/publish-dirty', [Admin::class, 'entriesPublishDirty']);
$r->post('/admin/s/{site}/entries/{id}', [Admin::class, 'entryUpdate']);
$r->post('/admin/s/{site}/entries/{id}/publish', [Admin::class, 'entryPublish']);
$r->post('/admin/s/{site}/entries/{id}/unpublish', [Admin::class, 'entryUnpublish']);
$r->post('/admin/s/{site}/entries/{id}/delete', [Admin::class, 'entryDelete']);
$r->post('/admin/s/{site}/entries/{id}/restore', [Admin::class, 'entryRestore']);
$r->post('/admin/s/{site}/entries/{id}/hard-delete', [Admin::class, 'entryForceDelete']);
$r->post('/admin/s/{site}/entries/{id}/parent', [Admin::class, 'entrySetParent']);
$r->post('/admin/s/{site}/entries/{id}/move', [Admin::class, 'entryMove']);
$r->post('/admin/s/{site}/entries/{id}/reorder', [Admin::class, 'entryReorder']);
$r->get('/admin/s/{site}/entries/{id}/variants', [Admin::class, 'entryVariants']);
$r->get('/admin/s/{site}/entries/{id}/variants/new', [Admin::class, 'entryVariantNew']);
$r->post('/admin/s/{site}/entries/{id}/variants/new', [Admin::class, 'entryVariantCreate']);
$r->get('/admin/s/{site}/entries/{id}/variants/{vid}/edit', [Admin::class, 'entryVariantEdit']);
$r->post('/admin/s/{site}/entries/{id}/variants/{vid}/edit', [Admin::class, 'entryVariantEditSave']);
$r->get('/admin/s/{site}/entries/{id}/variants/{vid}/preview', [Admin::class, 'entryVariantPreview']);
$r->post('/admin/s/{site}/entries/{id}/variants/{vid}/blocks', [Admin::class, 'entryVariantBlocksSave']);
$r->get('/admin/s/{site}/entries/{id}/blocks', [Admin::class, 'entryBlocks']);
$r->post('/admin/s/{site}/entries/{id}/blocks', [Admin::class, 'entryBlocksSave']);
$r->get('/admin/s/{site}/blocks/variants/preview', [Admin::class, 'blockVarPreview']);
$r->get('/admin/s/{site}/entries/{id}/blocks/variants/{vid}/edit', [Admin::class, 'blockVariantEdit']);
$r->post('/admin/s/{site}/entries/{id}/blocks/variants/{vid}/edit', [Admin::class, 'blockVariantEditSave']);
$r->post('/admin/s/{site}/blocks/variants/save', [Admin::class, 'blockVariantSave']);
$r->post('/admin/s/{site}/blocks/variants/{id}/toggle', [Admin::class, 'blockVariantToggle']);
$r->post('/admin/s/{site}/blocks/variants/{id}/delete', [Admin::class, 'blockVariantDelete']);

// ---- 商城（商品目录；购物车/订单/优惠券后续拆分）----
$r->get('/admin/s/{site}/shop/products', [Admin::class, 'shopProducts']);
        $r->get('/admin/s/{site}/shop/products/new', [Admin::class, 'shopProductNew']);
        $r->post('/admin/s/{site}/shop/products/new', [Admin::class, 'shopProductStore']);
        $r->get('/admin/s/{site}/shop/products/export.csv', [Admin::class, 'shopProductsExportCsv']);
        $r->get('/admin/s/{site}/shop/products/template.csv', [Admin::class, 'shopProductsTemplate']);
        $r->post('/admin/s/{site}/shop/products/import', [Admin::class, 'shopProductsImport']);
        $r->get('/admin/s/{site}/shop/products/{id}', [Admin::class, 'shopProductEdit']);
$r->post('/admin/s/{site}/shop/products/{id}', [Admin::class, 'shopProductUpdate']);
$r->post('/admin/s/{site}/shop/products/{id}/toggle', [Admin::class, 'shopProductToggle']);
$r->post('/admin/s/{site}/shop/products/{id}/delete', [Admin::class, 'shopProductDelete']);
        $r->post('/admin/s/{site}/shop/products/{id}/stock', [Admin::class, 'shopProductStock']);
        $r->get('/admin/s/{site}/shop/products/export.csv', [Admin::class, 'shopProductsExportCsv']);
        $r->get('/admin/s/{site}/shop/products/template.csv', [Admin::class, 'shopProductsTemplate']);
        $r->post('/admin/s/{site}/shop/products/import', [Admin::class, 'shopProductsImport']);
        $r->get('/admin/s/{site}/shop/orders/export.csv', [Admin::class, 'shopOrdersExportCsv']);
$r->get('/admin/s/{site}/shop/categories', [Admin::class, 'shopCategories']);
$r->get('/admin/s/{site}/shop/categories/new', [Admin::class, 'shopCategoryNew']);
$r->post('/admin/s/{site}/shop/categories/new', [Admin::class, 'shopCategoryStore']);
$r->get('/admin/s/{site}/shop/categories/{id}', [Admin::class, 'shopCategoryEdit']);
$r->post('/admin/s/{site}/shop/categories/{id}', [Admin::class, 'shopCategoryUpdate']);
$r->post('/admin/s/{site}/shop/categories/{id}/toggle', [Admin::class, 'shopCategoryToggle']);
$r->post('/admin/s/{site}/shop/categories/{id}/delete', [Admin::class, 'shopCategoryDelete']);
$r->get('/admin/s/{site}/shop/shipping', [Admin::class, 'shopShippingZones']);
$r->get('/admin/s/{site}/shop/shipping/new', [Admin::class, 'shopShippingZoneNew']);
$r->post('/admin/s/{site}/shop/shipping/new', [Admin::class, 'shopShippingZoneStore']);
$r->get('/admin/s/{site}/shop/shipping/{id}', [Admin::class, 'shopShippingZoneEdit']);
$r->post('/admin/s/{site}/shop/shipping/{id}', [Admin::class, 'shopShippingZoneUpdate']);
$r->post('/admin/s/{site}/shop/shipping/{id}/toggle', [Admin::class, 'shopShippingZoneToggle']);
$r->post('/admin/s/{site}/shop/shipping/{id}/delete', [Admin::class, 'shopShippingZoneDelete']);
$r->get('/admin/s/{site}/shop/reviews', [Admin::class, 'shopReviews']);
$r->post('/admin/s/{site}/shop/reviews/{id}/approve', [Admin::class, 'shopReviewApprove']);
$r->post('/admin/s/{site}/shop/reviews/{id}/reject', [Admin::class, 'shopReviewReject']);
$r->post('/admin/s/{site}/shop/reviews/{id}/delete', [Admin::class, 'shopReviewDelete']);

// 商城：订单 / 优惠券 / 商城设置（收款走手动核销）
        $r->get('/admin/s/{site}/shop/orders', [Admin::class, 'shopOrders']);
        $r->get('/admin/s/{site}/shop/report', [Admin::class, 'shopReport']);
        $r->get('/admin/s/{site}/shop/report/export.csv', [Admin::class, 'shopReportCsv']);
$r->get('/admin/s/{site}/shop/orders/{id}/invoice', [Admin::class, 'shopOrderInvoice']);
$r->get('/admin/s/{site}/shop/orders/{id}', [Admin::class, 'shopOrderEdit']);
$r->post('/admin/s/{site}/shop/orders/{id}/status', [Admin::class, 'shopOrderStatus']);
$r->post('/admin/s/{site}/shop/orders/{id}/refund', [Admin::class, 'shopOrderRefund']);
$r->post('/admin/s/{site}/shop/orders/{id}/note', [Admin::class, 'shopOrderNote']);
$r->post('/admin/s/{site}/shop/orders/{id}/shipping', [Admin::class, 'shopOrderUpdateShipping']);
$r->get('/admin/s/{site}/shop/coupons', [Admin::class, 'shopCoupons']);
$r->post('/admin/s/{site}/shop/coupons', [Admin::class, 'shopCouponStore']);
$r->get('/admin/s/{site}/shop/coupons/new', [Admin::class, 'shopCouponNew']);
$r->get('/admin/s/{site}/shop/coupons/{id}', [Admin::class, 'shopCouponEdit']);
$r->post('/admin/s/{site}/shop/coupons/{id}', [Admin::class, 'shopCouponUpdate']);
$r->post('/admin/s/{site}/shop/coupons/{id}/toggle', [Admin::class, 'shopCouponToggle']);
$r->post('/admin/s/{site}/shop/coupons/{id}/delete', [Admin::class, 'shopCouponDelete']);
// S25 礼品卡
$r->get('/admin/s/{site}/shop/gift-cards', [Admin::class, 'shopGiftCards']);
$r->get('/admin/s/{site}/shop/gift-cards/new', [Admin::class, 'shopGiftCardNew']);
$r->post('/admin/s/{site}/shop/gift-cards', [Admin::class, 'shopGiftCardStore']);
// S25 数字商品
$r->get('/admin/s/{site}/shop/digital', [Admin::class, 'shopDigital']);
// S25 捆绑销售
$r->get('/admin/s/{site}/shop/bundles', [Admin::class, 'shopBundles']);
$r->post('/admin/s/{site}/shop/bundles', [Admin::class, 'shopBundleStore']);
$r->post('/admin/s/{site}/shop/bundles/{id}/delete', [Admin::class, 'shopBundleDelete']);
// S25 订阅
$r->get('/admin/s/{site}/shop/subscriptions', [Admin::class, 'shopSubscriptions']);
$r->post('/admin/s/{site}/shop/subscriptions/{id}/status', [Admin::class, 'shopSubscriptionStatus']);
$r->post('/admin/s/{site}/shop/subscriptions/{id}/renew', [Admin::class, 'shopSubscriptionRenew']);
$r->get('/admin/s/{site}/shop/settings', [Admin::class, 'shopSettings']);
$r->post('/admin/s/{site}/shop/settings', [Admin::class, 'shopSettingsSave']);
$r->get('/admin/s/{site}/shop/customers', [Admin::class, 'shopCustomers']);
$r->get('/admin/s/{site}/shop/customers/{id}', [Admin::class, 'shopCustomerDetail']);
$r->get('/admin/s/{site}/shop/abandoned', [Admin::class, 'shopAbandoned']);
$r->post('/admin/s/{site}/shop/abandoned/remind', [Admin::class, 'shopAbandonedRemind']);
$r->post('/admin/s/{site}/shop/abandoned/mark', [Admin::class, 'shopAbandonedMark']);
// 注：线上支付网关入站 Webhook（POST /admin/s/{site}/shop/payment/webhook）走上方 3b 段免登录拦截，
// 不在此 admin 路由注册（避免 requireUser 闸）；Admin::shopPaymentWebhook 内按 slug 解析 + 网关签名校验。

// ---- AI 助手（P0/P1/P2）----
$r->get('/admin/s/{site}/ai', [Admin::class, 'aiIndex']);
$r->post('/admin/s/{site}/ai/toggle', [Admin::class, 'aiToggle']);
$r->post('/admin/s/{site}/ai/providers/save', [Admin::class, 'aiProviderSave']);
$r->post('/admin/s/{site}/ai/providers/{id}/delete', [Admin::class, 'aiProviderDelete']);
$r->post('/admin/s/{site}/ai/agents/save', [Admin::class, 'aiAgentSave']);
$r->post('/admin/s/{site}/ai/agents/{id}/delete', [Admin::class, 'aiAgentDelete']);
$r->post('/admin/s/{site}/ai/test', [Admin::class, 'aiTest']);
$r->get('/admin/s/{site}/ai/runs', [Admin::class, 'aiRuns']);
$r->get('/admin/s/{site}/ai/export', [Admin::class, 'aiExport']);
$r->post('/admin/s/{site}/ai/runs/{id}/discard', [Admin::class, 'aiRunDiscard']);
// AI 接入到具体页面：初稿 / 单块改写 / 采纳 / 大纲 / 皮肤 / 素材解析
$r->post('/admin/s/{site}/entries/{id}/blocks/ai', [Admin::class, 'entryBlocksAi']);
$r->post('/admin/s/{site}/blocks/ai/rewrite', [Admin::class, 'blockAiRewrite']);
$r->post('/admin/s/{site}/blocks/ai/apply', [Admin::class, 'blockAiApply']);
$r->post('/admin/s/{site}/entries/{id}/blocks/ai/generate', [Admin::class, 'blockAiGenerate']);
$r->post('/admin/s/{site}/blocks/variants/ai-suggest', [Admin::class, 'blockVariantAiSuggest']);
$r->post('/admin/s/{site}/entries/{id}/outline', [Admin::class, 'entryOutline']);
$r->post('/admin/s/{site}/templates/{id}/ai/style', [Admin::class, 'templateAiStyle']);
$r->post('/admin/s/{site}/templates/{id}/ai/apply', [Admin::class, 'templateAiApply']);
$r->post('/admin/s/{site}/media/{id}/ai/parse', [Admin::class, 'mediaAiParse']);
$r->get('/admin/s/{site}/ai/topics', [Admin::class, 'topicIndex']);
$r->post('/admin/s/{site}/ai/topics/save', [Admin::class, 'topicSave']);
$r->post('/admin/s/{site}/ai/topics/{id}/delete', [Admin::class, 'topicDelete']);
$r->post('/admin/s/{site}/ai/topics/{id}/generate', [Admin::class, 'topicGenerate']);
$r->post('/admin/s/{site}/entries/{id}/full-generate', [Admin::class, 'entryFullGenerate']);
// 分身（条目级变体）+ 灵魂（可复用条件组）
$r->post('/admin/s/{site}/variants', [Admin::class, 'variantCreate']);
$r->post('/admin/s/{site}/variants/{id}/toggle', [Admin::class, 'variantToggle']);
$r->post('/admin/s/{site}/variants/{id}/delete', [Admin::class, 'variantDelete']);
$r->get('/admin/s/{site}/souls', [Admin::class, 'soulsPage']);
$r->post('/admin/s/{site}/souls', [Admin::class, 'soulCreate']);
$r->get('/admin/s/{site}/souls/{id}', [Admin::class, 'soulEdit']);
$r->post('/admin/s/{site}/souls/{id}', [Admin::class, 'soulUpdate']);
$r->post('/admin/s/{site}/souls/{id}/toggle', [Admin::class, 'soulToggle']);
$r->post('/admin/s/{site}/souls/{id}/delete', [Admin::class, 'soulDelete']);
$r->get('/admin/s/{site}/media', [Admin::class, 'media']);
$r->post('/admin/s/{site}/media', [Admin::class, 'mediaUpload']);
$r->post('/admin/s/{site}/media/{id}/trash', [Admin::class, 'mediaTrash']);
$r->get('/admin/s/{site}/analytics', [Admin::class, 'analytics']);
$r->post('/admin/s/{site}/analytics/retention', [Admin::class, 'analyticsRetention']);
$r->post('/admin/s/{site}/analytics/prune', [Admin::class, 'analyticsPrune']);
$r->get('/admin/s/{site}/plugins', [Admin::class, 'plugins']);
$r->post('/admin/s/{site}/plugins/toggle', [Admin::class, 'pluginToggle']);
$r->get('/admin/s/{site}/domains', [Admin::class, 'domains']);
$r->post('/admin/s/{site}/domains', [Admin::class, 'domainAdd']);
$r->post('/admin/s/{site}/domains/{id}/primary', [Admin::class, 'domainPrimary']);
$r->post('/admin/s/{site}/domains/{id}/verify', [Admin::class, 'domainVerify']);
$r->post('/admin/s/{site}/domains/{id}/delete', [Admin::class, 'domainDelete']);
// 多语言（languages）
$r->get('/admin/s/{site}/languages', [Admin::class, 'languages']);
$r->post('/admin/s/{site}/languages', [Admin::class, 'languageCreate']);
$r->post('/admin/s/{site}/languages/delete', [Admin::class, 'languageDelete']);
$r->post('/admin/s/{site}/languages/default', [Admin::class, 'languageDefault']);
$r->get('/admin/s/{site}/settings', [Admin::class, 'settings']);
$r->post('/admin/s/{site}/settings', [Admin::class, 'settingsSave']);
$r->post('/admin/s/{site}/settings/tokens', [Admin::class, 'tokenCreate']);
$r->post('/admin/s/{site}/settings/tokens/{id}/revoke', [Admin::class, 'tokenRevoke']);
$r->post('/admin/s/{site}/settings/update-check', [Admin::class, 'updateCheck']);
$r->post('/admin/s/{site}/settings/update-apply', [Admin::class, 'updateApply']);

// 通知中心（渠道 / 投递日志 / 联系表单留言）
$r->get('/admin/s/{site}/notifications', [Admin::class, 'notifications']);
$r->post('/admin/s/{site}/notifications/channels', [Admin::class, 'notifyChannelSave']);
$r->post('/admin/s/{site}/notifications/channels/{id}/toggle', [Admin::class, 'notifyChannelToggle']);
$r->post('/admin/s/{site}/notifications/channels/{id}/delete', [Admin::class, 'notifyChannelDelete']);
$r->post('/admin/s/{site}/notifications/channels/{id}/test', [Admin::class, 'notifyChannelTest']);
$r->post('/admin/s/{site}/notifications/deliveries/{id}/retry', [Admin::class, 'notifyDeliveryRetry']);
$r->post('/admin/s/{site}/notifications/messages/{id}/status', [Admin::class, 'contactMessageStatus']);
$r->post('/admin/s/{site}/notifications/messages/{id}/delete', [Admin::class, 'contactMessageDelete']);

// Meta（Facebook）广告一键接入（OAuth）
$r->get('/admin/s/{site}/ads/meta', [Admin::class, 'metaStatus']);
$r->get('/admin/s/{site}/ads/channels', [Admin::class, 'adChannels']);
$r->post('/admin/s/{site}/ads/channels', [Admin::class, 'adChannelCreate']);
$r->post('/admin/s/{site}/ads/channels/{id}/update', [Admin::class, 'adChannelUpdate']);
$r->post('/admin/s/{site}/ads/channels/{id}/delete', [Admin::class, 'adChannelDelete']);
$r->get('/admin/s/{site}/ads/meta/wizard', [Admin::class, 'metaWizard']);
$r->post('/admin/s/{site}/ads/meta/wizard', [Admin::class, 'metaWizardSave']);
$r->post('/admin/s/{site}/ads/meta/dismiss', [Admin::class, 'dismissMetaDash']);
$r->get('/admin/s/{site}/ads/meta/oauth/start', [Admin::class, 'metaOauthStart']);
$r->get('/admin/ads/meta/oauth/callback', [Admin::class, 'metaOauthCallback']);
$r->post('/admin/s/{site}/ads/meta/oauth/pick', [Admin::class, 'metaOauthPick']);
$r->post('/admin/s/{site}/ads/meta/oauth/disconnect', [Admin::class, 'metaOauthDisconnect']);
$r->post('/admin/s/{site}/ads/meta/accounts/{id}/toggle', [Admin::class, 'metaAccountToggle']);
$r->post('/admin/s/{site}/ads/meta/accounts/{id}/delete', [Admin::class, 'metaAccountDelete']);
$r->get('/admin/s/{site}/ads/meta/accounts/{id}/edit', [Admin::class, 'metaAccountEditForm']);
$r->post('/admin/s/{site}/ads/meta/accounts/{id}/edit', [Admin::class, 'metaAccountUpdate']);
$r->post('/admin/s/{site}/ads/meta/manual', [Admin::class, 'metaManualSave']);
$r->post('/admin/s/{site}/settings/meta/platform', [Admin::class, 'metaPlatformSettingsSave']);

// 整页设计器（含首页设计）
$r->get('/admin/s/{site}/page-designs', [Admin::class, 'pageDesigns']);
$r->post('/admin/s/{site}/page-designs', [Admin::class, 'pageDesignCreate']);
$r->get('/admin/s/{site}/page-designs/home', [Admin::class, 'pageDesignHome']);
$r->get('/admin/s/{site}/page-designs/{id}/edit', [Admin::class, 'pageDesignEdit']);
$r->post('/admin/s/{site}/page-designs/{id}', [Admin::class, 'pageDesignSave']);
$r->post('/admin/s/{site}/page-designs/{id}/status', [Admin::class, 'pageDesignStatus']);
$r->post('/admin/s/{site}/page-designs/{id}/delete', [Admin::class, 'pageDesignDelete']);

// Elementor 统一编辑器（配置/片段渲染/令牌/修订/导入导出）
$r->get('/admin/s/{site}/elementor/config', [Admin::class, 'elementorConfig']);
$r->post('/admin/s/{site}/elementor/render', [Admin::class, 'elementorRender']);
$r->post('/admin/s/{site}/elementor/html', [Admin::class, 'elementorHtml']);
$r->get('/admin/s/{site}/elementor/media', [Admin::class, 'elementorMedia']);
$r->post('/admin/s/{site}/elementor/media/upload', [Admin::class, 'elementorMediaUpload']);
$r->post('/admin/s/{site}/design/tokens', [Admin::class, 'designTokensSave']);
$r->get('/admin/s/{site}/elementor/revisions', [Admin::class, 'elementorRevisions']);
$r->post('/admin/s/{site}/elementor/revisions/{rid}/restore', [Admin::class, 'elementorRevisionRestore']);
$r->post('/admin/s/{site}/elementor/export', [Admin::class, 'elementorExport']);
$r->post('/admin/s/{site}/elementor/import', [Admin::class, 'elementorImport']);

// 后台访问控制（登录区域 / IP / 时段）
$r->get('/admin/s/{site}/access', [Admin::class, 'access']);
$r->post('/admin/s/{site}/access/mode', [Admin::class, 'accessMode']);
$r->post('/admin/s/{site}/access/rules', [Admin::class, 'accessRuleSave']);
$r->post('/admin/s/{site}/access/rules/{id}/toggle', [Admin::class, 'accessRuleToggle']);
$r->post('/admin/s/{site}/access/rules/{id}/delete', [Admin::class, 'accessRuleDelete']);
$r->post('/admin/s/{site}/access/unlock', [Admin::class, 'accessUnlock']);

// 前台可视化测试面板
$r->get('/admin/s/{site}/preview', [Admin::class, 'preview']);
$r->post('/admin/s/{site}/preview/toggle', [Admin::class, 'previewToggle']);
$r->get('/admin/s/{site}/preview/diagnose', [Admin::class, 'previewDiagnose']);
$r->get('/admin/s/{site}/docs', [Admin::class, 'docs']);

$r->get('/admin/s/{site}/responses', [Admin::class, 'responses']);
$r->get('/admin/s/{site}/responses/docs', [Admin::class, 'responsesDocs']);
$r->post('/admin/s/{site}/responses/slots', [Admin::class, 'responseSlotCreate']);
$r->post('/admin/s/{site}/responses/slots/{ref}/toggle', [Admin::class, 'responseSlotToggle']);
$r->post('/admin/s/{site}/responses/slots/{ref}/groups', [Admin::class, 'responseGroupSave']);
$r->post('/admin/s/{site}/responses/slots/{ref}/seed', [Admin::class, 'responseSlotSeed']);
$r->post('/admin/s/{site}/responses/slots/{ref}/groups/{key}/toggle', [Admin::class, 'responseGroupToggle']);
$r->post('/admin/s/{site}/responses/slots/{ref}/groups/{key}/delete', [Admin::class, 'responseGroupDelete']);
$r->post('/admin/s/{site}/responses', [Admin::class, 'responseCreate']);
$r->get('/admin/s/{site}/responses/{id}/edit', [Admin::class, 'responseEdit']);
$r->post('/admin/s/{site}/responses/{id}', [Admin::class, 'responseUpdate']);
$r->post('/admin/s/{site}/responses/{id}/toggle', [Admin::class, 'responseToggle']);
$r->post('/admin/s/{site}/responses/{id}/delete', [Admin::class, 'responseDelete']);

$r->get('/admin/s/{site}/taxonomy', [Admin::class, 'taxonomy']);
$r->post('/admin/s/{site}/taxonomy', [Admin::class, 'termCreate']);
$r->post('/admin/s/{site}/taxonomy/{id}/delete', [Admin::class, 'termDelete']);

$r->get('/admin/s/{site}/routes', [Admin::class, 'routes']);
$r->post('/admin/s/{site}/routes', [Admin::class, 'routeCreate']);
$r->post('/admin/s/{site}/routes/{id}/toggle', [Admin::class, 'routeToggle']);
$r->post('/admin/s/{site}/routes/{id}/delete', [Admin::class, 'routeDelete']);

// Elementor 模板库 / 主题模板 / 导入导出（须先于 /templates/{id} 动态段注册）
$r->get('/admin/s/{site}/templates/library', [Admin::class, 'templateLibrary']);
$r->get('/admin/s/{site}/templates/library/new', [Admin::class, 'templateLibraryNew']);
$r->post('/admin/s/{site}/templates/library/save', [Admin::class, 'templateLibrarySave']);
$r->get('/admin/s/{site}/templates/library/{id}/edit', [Admin::class, 'templateLibraryEdit']);
$r->post('/admin/s/{site}/templates/library/{id}/save', [Admin::class, 'templateLibrarySave']);
$r->get('/admin/s/{site}/templates/library/{id}/preview', [Admin::class, 'templateLibraryPreview']);
$r->post('/admin/s/{site}/templates/library/{id}/duplicate', [Admin::class, 'templateLibraryDuplicate']);
$r->post('/admin/s/{site}/templates/library/{id}/delete', [Admin::class, 'templateLibraryDelete']);
$r->get('/admin/s/{site}/templates/theme', [Admin::class, 'themeTemplates']);
$r->get('/admin/s/{site}/templates/theme/new', [Admin::class, 'themeTemplateNew']);
$r->post('/admin/s/{site}/templates/theme/save', [Admin::class, 'themeTemplateSave']);
$r->get('/admin/s/{site}/templates/theme/{id}/edit', [Admin::class, 'themeTemplateEdit']);
$r->post('/admin/s/{site}/templates/theme/{id}/save', [Admin::class, 'themeTemplateSave']);
$r->get('/admin/s/{site}/templates/theme/{id}/preview', [Admin::class, 'themeTemplatePreview']);
$r->post('/admin/s/{site}/templates/theme/{id}/duplicate', [Admin::class, 'themeTemplateDuplicate']);
$r->post('/admin/s/{site}/templates/theme/{id}/delete', [Admin::class, 'themeTemplateDelete']);
$r->get('/admin/s/{site}/templates/transfer', [Admin::class, 'templateTransfer']);

// 模板外观（可视化编辑器）
$r->get('/admin/s/{site}/templates', [Admin::class, 'templates']);
$r->get('/admin/s/{site}/templates/new', [Admin::class, 'templateNew']);
$r->get('/admin/s/{site}/templates/preview', [Admin::class, 'templatePreview']);
$r->get('/admin/s/{site}/templates/tags', [Admin::class, 'templateTags']);
$r->post('/admin/s/{site}/templates/tags/save', [Admin::class, 'templateTagSave']);
$r->post('/admin/s/{site}/templates/tags/{id}/toggle', [Admin::class, 'templateTagToggle']);
$r->post('/admin/s/{site}/templates/tags/{id}/delete', [Admin::class, 'templateTagDelete']);
$r->get('/admin/s/{site}/templates/{id}', [Admin::class, 'templateEdit']);
$r->post('/admin/s/{site}/templates/save', [Admin::class, 'templateSave']);
$r->post('/admin/s/{site}/templates/apply', [Admin::class, 'templateApply']);
$r->post('/admin/s/{site}/templates/delete', [Admin::class, 'templateDelete']);

// MCP（智能体工具调用）与对外文档
$r->get('/mcp', [Mcp::class, 'handle']);
$r->post('/mcp', [Mcp::class, 'handle']);
$r->get('/skills.md', [SkillDoc::class, 'raw']);
$r->get('/docs', [SkillDoc::class, 'page']);

// REST v1
$r->get('/api/v1/whoami', [Api::class, 'whoami']);
$r->get('/api/v1/system/info', [Api::class, 'systemInfo']);
$r->get('/api/v1/site', [Api::class, 'siteDescribe']);
$r->get('/api/v1/collections', [Api::class, 'collections']);
$r->get('/api/v1/collections/{slug}', [Api::class, 'collectionGet']);
$r->get('/api/v1/entries', [Api::class, 'entries']);
$r->post('/api/v1/entries', [Api::class, 'entryCreate']);
$r->get('/api/v1/entries/{id}', [Api::class, 'entryGet']);
$r->patch('/api/v1/entries/{id}', [Api::class, 'entryUpdate']);
$r->post('/api/v1/entries/{id}/publish', [Api::class, 'entryPublish']);
$r->delete('/api/v1/entries/{id}', [Api::class, 'entryDelete']);
$r->get('/api/v1/media', [Api::class, 'mediaList']);
$r->post('/api/v1/media/begin', [Api::class, 'mediaBegin']);
$r->post('/api/v1/media/{id}/complete', [Api::class, 'mediaComplete']);
$r->delete('/api/v1/media/{id}', [Api::class, 'mediaTrash']);
$r->post('/api/media/{id}/chunk', [Api::class, 'mediaChunk']);
$r->get('/api/v1/domains', [Api::class, 'domains']);
$r->post('/api/v1/domains', [Api::class, 'domainAdd']);
$r->post('/api/v1/domains/{id}/verify', [Api::class, 'domainVerify']);
$r->get('/api/v1/analytics/summary', [Api::class, 'analyticsSummary']);
$r->get('/api/v1/logs/audit', [Api::class, 'auditLogs']);
$r->post('/api/v1/reports', [Api::class, 'reportCreate']);
        $r->get('/api/v1/reports', [Api::class, 'reportsList']);
        $r->get('/api/v1/reports/{slug}', [Api::class, 'reportGet']);
        $r->get('/api/v1/shop/products', [Api::class, 'shopProducts']);
        $r->get('/api/v1/shop/products/{id}', [Api::class, 'shopProduct']);
        $r->get('/api/v1/shop/orders', [Api::class, 'shopOrders']);
        $r->get('/api/v1/shop/orders/lookup', [Api::class, 'shopOrderLookup']);
        $r->get('/api/v1/shop/orders/{id}', [Api::class, 'shopOrder']);
        $r->post('/api/v1/shop/cart', [Api::class, 'shopCartAdd']);
        $r->post('/api/v1/shop/checkout', [Api::class, 'shopCheckout']);

/* ============ 2. 媒体读取（proxy 模式：/media/{id}） ============ */
if (preg_match('#^/media/([A-Za-z0-9]+)(?:/([^/]+))?$#', $path, $m)) {
    $mediaId = $m[1];
    $suffix = (string) ($m[2] ?? '');
    $row = Db::one("SELECT * FROM media WHERE id = ? AND status = 'ready'", [$mediaId]);
    if (!$row) {
        Res::err('MEDIA_NOT_FOUND', '文件不存在', 404);
    }
    $key = (string) $row['key'];
    $mime = (string) $row['mime'];
    $size = (int) $row['size'];
    $etag = '"' . substr(hash('sha256', $key), 0, 16) . '"';

    Res::header('Content-Type', $mime);
    Res::header('Accept-Ranges', 'bytes');
    Res::header('ETag', $etag);
    Res::header('Cache-Control', 'public, max-age=31536000, immutable');
    // /media/{id}/file 当附件下发（APK 装包必须带 Content-Disposition，否则安卓浏览器会当页面打开）
    if ($suffix === 'file' || (string) (Req::query('dl') ?? '') === '1') {
        $filename = preg_replace('#[\r\n"\\\\]#', '', (string) ($row['filename'] ?? '')) ?: ($mediaId . '.bin');
        Res::header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /* 内容加密媒体：enc_key 非空 → 解密临时明文流出（主密钥解 per-file 密钥 → AES-CBC 解密）
     * CBC 支持 Range（按块解密）；CDN 可缓存解密结果（CDN 不持主密钥） */
    $encKey = (string) ($row['enc_key'] ?? '');
    if ($encKey !== '' && Media::encryptionEnabled()) {
        $pfKey = Media::decryptPfKey($encKey);
        $blob = Media::driver()->readStream($key);
        $blobData = is_resource($blob) ? stream_get_contents($blob) : (string) $blob;
        if (is_resource($blob)) {
            fclose($blob);
        }
        $plain = Media::decryptBlob((string) $blobData, $pfKey);
        Res::header('Content-Length', (string) strlen($plain));
        echo $plain;
        exit;
    }

    $inm = trim((string) (Req::header('if-none-match') ?? ''));
    if ($inm !== '' && $inm === $etag) {
        http_response_code(304);
        exit;
    }

    // 视频 / 大文件必须支持 Range：否则 iOS Safari 不出进度条，也拉不动进度
    $range = trim((string) (Req::header('range') ?? ''));
    if ($range !== '' && preg_match('#^bytes=(\d*)-(\d*)$#', $range, $rm)) {
        $start = $rm[1] === '' ? null : (int) $rm[1];
        $end = $rm[2] === '' ? null : (int) $rm[2];
        if ($start === null && $end !== null) {
            $start = max(0, $size - $end);
            $end = $size - 1;
        } elseif ($start !== null && $end === null) {
            $end = $size - 1;
        }
        if ($start === null || $end === null || $start > $end || $start >= $size) {
            Res::header('Content-Range', 'bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $end = min($end, $size - 1);
        $len = $end - $start + 1;
        http_response_code(206);
        Res::header('Content-Range', 'bytes ' . $start . '-' . $end . '/' . $size);
        Res::header('Content-Length', (string) $len);
        $fh = Media::driver()->readStream($key);
        if ($start > 0 && is_resource($fh) && @fseek($fh, $start) !== 0) {
            // 流不可随机访问（对象存储）时退化成全量，宁可慢也别给残缺数据
            $fh = Media::driver()->readStream($key);
            $len = $size;
        }
        $left = $len;
        while ($left > 0 && is_resource($fh) && !feof($fh)) {
            $buf = fread($fh, min(8192, $left));
            if ($buf === false || $buf === '') {
                break;
            }
            echo $buf;
            $left -= strlen($buf);
        }
        if (is_resource($fh)) {
            fclose($fh);
        }
        exit;
    }

    Res::header('Content-Length', (string) $size);
    $fh = Media::driver()->readStream($key);
    fpassthru($fh);
    if (is_resource($fh)) {
        fclose($fh);
    }
    exit;
}

/* ============ 3. 后台预览（不走域名，登录后可看自己站点） ============ */
if (str_starts_with($path, '/preview/')) {
    $user = Auth::requireUser();
    $rest = substr($path, strlen('/preview/'));
    $parts = explode('/', $rest, 2);
    $slug = rawurldecode($parts[0]);
    $sub = isset($parts[1]) ? '/' . $parts[1] : '/';
    $site = SiteContext::resolve($slug, (string) $user['id']);
    PublicSite::render($site, $sub, true);
}

/* ============ 3b. 线上支付网关入站 Webhook（免登录，按网关签名校验） ============ */
if (Req::method() === 'POST' && preg_match('#^/admin/s/([a-z0-9-]+)/shop/payment/webhook$#', $path, $wm)) {
    Admin::shopPaymentWebhook(['site' => rawurldecode($wm[1])]);
    exit;
}

/* ============ 4. 前台站点（按 Host 定位；/tenant/ 前缀按租户定位） ============ */
$reserved = ['/admin', '/api', '/login', '/register', '/logout', '/onboarding', '/assets', '/healthz', '/mcp', '/docs', '/skills.md', '/tenant', '/_version', '/_update', '/design'];
$isReserved = false;
foreach ($reserved as $prefix) {
    if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
        $isReserved = true;
        break;
    }
}

// 租户路径前缀：/tenant/{slug}/** 按租户定位（sites.tenant_id 过滤）
if (preg_match('#^/tenant/([a-z0-9-]+)(/.*)?$#', $path, $tm)) {
    $tenant = Tenants::bySlug($tm[1]);
    if (!$tenant || $tenant['status'] !== 'active') {
        Res::securityHeaders();
        Res::html('租户不存在或已停用', 404);
        exit;
    }
    $tRest = $tm[2] ?? '/';
    if (str_starts_with($tRest, '/admin')) {
        Admin::tenantDispatch($tenant, $tRest);
        exit;
    }
    PublicSite::renderInTenant($tenant, $tRest);
    exit;
}

if (!$isReserved) {
    $host = (string) (Req::header('host') ?? '');
    $site = SiteContext::byHost($host);
    if ($site) {
        // 联系表单提交（页面里 [[contact:form]] 的 POST）：落库留言并触发通知事件
        if (Req::method() === 'POST' && array_key_exists('contact_form', Req::body())) {
            Contact::handle($site, $path);
        }
        // 前台埋点
        if ($path === '/_e') {
            PublicSite::collect($site);
        }
        // 交互信标（点击/滚动/停留）：写 interaction_events + page_heat 聚合，无 PII，30 天保留
        if ($path === '/_c' && Req::method() === 'POST') {
            PublicSite::collectInteraction($site);
        }
        // 广告转化第一方收集：/ads/collect（门控：站点 ads_tracking_enabled 开启才收）
        if ($path === '/ads/collect' && Req::method() === 'POST') {
            Ads::collect($site);
        }
        // 动态暗响应：/r/{槽} 按上下文出内容；/dl/{资产} 走签名跳转，真实地址不落在页面里
        if (preg_match('#^/r/([A-Za-z0-9._-]{1,64})/?$#', $path, $m)) {
            ResponsePool::dispatch($site, $m[1]);
        }
        if (preg_match('#^/dl/([A-Za-z0-9._-]{1,64})/?$#', $path, $m)) {
            ResponsePool::download($site, $m[1]);
        }
        // 内部预览：/rp/{槽}?e=&s=[&rid=]，强制 noindex，不计命中
        if (preg_match('#^/rp/([A-Za-z0-9._-]{1,64})/?$#', $path, $m)) {
            ResponsePool::preview($site, $m[1]);
        }
        // 站内搜索：/search?q=keyword（按 Host 定位站点后搜 FTS5 / 降级 LIKE）
        if ($path === '/search') {
            PublicSite::render($site, $path);
        }
        // 商城前台：商品列表 / 详情 / 购物车 / 结算（POST 拦截 + GET 路由）
        if (Req::method() === 'POST' && array_key_exists('shop_cart_add', Req::body())) {
            $opts = Req::input('option', []);
            Shop::cartAdd($site, (string) Req::input('slug', ''), (int) Req::input('qty', 1), is_array($opts) ? $opts : []);
        }
        if (Req::method() === 'POST' && array_key_exists('shop_cart_qty', Req::body())) {
            Shop::cartSetQty($site, (string) Req::input('slug', ''), (int) Req::input('qty', 0), (string) Req::input('variant_id', ''));
        }
        if (Req::method() === 'POST' && array_key_exists('shop_cart_clear', Req::body())) {
            Shop::cartClear($site);
        }
        if (Req::method() === 'POST' && array_key_exists('shop_checkout', Req::body())) {
            Shop::checkoutForm($site, Req::body());
        }
        if (Req::method() === 'POST' && array_key_exists('shop_review', Req::body())) {
            Shop::submitReview($site, (string) Req::input('slug', ''), (string) Req::input('name', ''), (int) Req::input('rating', 5), (string) Req::input('content', ''));
        }
        // 客户账户：登录/注册/登出/地址（POST 拦截）
        if (Req::method() === 'POST' && array_key_exists('shop_customer_login', Req::body())) {
            $siteId = (string) $site['id'];
            try {
                Shop::loginCustomer($siteId, (string) Req::input('email', ''), (string) Req::input('password', ''));
                Res::redirect('/account');
            } catch (HttpError $e) {
                Res::redirect('/account/login?err=' . rawurlencode($e->getMessage()));
            }
        }
        if (Req::method() === 'POST' && array_key_exists('shop_customer_register', Req::body())) {
            $siteId = (string) $site['id'];
            $b = Req::body();
            try {
                Shop::registerCustomer($siteId, $b);
                Shop::loginCustomer($siteId, (string) $b['email'], (string) $b['password']);
                Res::redirect('/account');
            } catch (HttpError $e) {
                Res::redirect('/account/register?err=' . rawurlencode($e->getMessage()));
            }
        }
        if (Req::method() === 'POST' && array_key_exists('shop_customer_logout', Req::body())) {
            Shop::logoutCustomer((string) $site['id']);
            Res::redirect('/account');
        }
        if (Req::method() === 'POST' && array_key_exists('shop_address_save', Req::body())) {
            $siteId = (string) $site['id'];
            $cust = Shop::currentCustomer($siteId);
            if ($cust === null) {
                Res::redirect('/account/login');
            }
            $in = Req::body();
            try {
                Shop::saveAddress($siteId, (string) $cust['id'], $in, trim((string) ($in['id'] ?? '')));
                Res::redirect('/account/addresses');
            } catch (HttpError $e) {
                Res::redirect('/account/addresses?err=' . rawurlencode($e->getMessage()));
            }
        }
        if (Req::method() === 'POST' && array_key_exists('shop_address_delete', Req::body())) {
            $siteId = (string) $site['id'];
            $cust = Shop::currentCustomer($siteId);
            if ($cust === null) {
                Res::redirect('/account/login');
            }
            try {
                Shop::deleteAddress($siteId, (string) $cust['id'], trim((string) Req::input('id', '')));
                Res::redirect('/account/addresses');
            } catch (HttpError $e) {
                Res::redirect('/account/addresses?err=' . rawurlencode($e->getMessage()));
            }
        }
        if (Req::method() === 'POST' && array_key_exists('shop_wishlist_add', Req::body())) {
            $siteId = (string) $site['id'];
            $cust = Shop::currentCustomer($siteId);
            $slug = trim((string) Req::input('slug', ''));
            $email = strtolower(trim((string) Req::input('email', '')));
            $p = $slug !== '' ? Shop::bySlug($siteId, $slug, false) : null;
            if ($p !== null) {
                try {
                    Shop::wishlistAdd($siteId, (string) $p['id'], $cust !== null ? (string) $cust['id'] : '', $cust !== null ? (string) $cust['email'] : $email);
                    Res::redirect('/wishlist');
                } catch (HttpError $e) {
                    Res::redirect('/wishlist?err=' . rawurlencode($e->getMessage()));
                }
            }
            Res::redirect('/wishlist');
        }
        if (Req::method() === 'POST' && array_key_exists('shop_wishlist_remove', Req::body())) {
            $siteId = (string) $site['id'];
            $cust = Shop::currentCustomer($siteId);
            $email = strtolower(trim((string) Req::input('email', '')));
            $ownerCid = $cust !== null ? (string) $cust['id'] : '';
            $ownerEmail = $cust !== null ? (string) $cust['email'] : $email;
            $wId = trim((string) Req::input('wishlist_id', ''));
            if ($wId !== '') {
                try {
                    Shop::wishlistRemove($siteId, $wId);
                } catch (HttpError) {
                }
            }
            Res::redirect('/wishlist');
        }
        if (preg_match('#^/shop/?$#', $path)) {
            $shopLocale = Shop::visitorLocale((string) $site['id'], $site);
            $catArg = trim((string) (Req::query('category') ?? ''));
            $args = ['list' => 24, 'locale' => $shopLocale];
            $title = '全部商品';
            foreach (['tag' => '标签', 'vendor' => '品牌', 'type' => '类型'] as $qk => $qlabel) {
                $qv = trim((string) (Req::query($qk) ?? ''));
                if ($qv !== '') {
                    $args[$qk] = $qv;
                    $title = $qlabel . '：' . $qv;
                }
            }
            $qArg = trim((string) (Req::query('q') ?? ''));
            if ($qArg !== '') {
                $args['q'] = $qArg;
                $title = '搜索：' . $qArg;
            }
            $minArg = trim((string) (Req::query('min') ?? ''));
            $maxArg = trim((string) (Req::query('max') ?? ''));
            $sortArg = trim((string) (Req::query('sort') ?? ''));
            if ($minArg !== '' && is_numeric($minArg)) {
                $args['min'] = $minArg;
            }
            if ($maxArg !== '' && is_numeric($maxArg)) {
                $args['max'] = $maxArg;
            }
            if ($sortArg !== '') {
                $args['sort'] = $sortArg;
            }
            $args['controls'] = 1;
            if ($catArg !== '') {
                $args['category'] = $catArg;
                $cat = Shop::category((string) $site['id'], $catArg);
                if ($cat !== null) {
                    $title = (string) $cat['name'];
                }
            }
            Res::securityHeaders();
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $head = Shop::metaHeadHtml([
                'description' => '全部商品列表',
                'canonical' => $host !== '' ? '//' . $host . '/shop' : '/shop',
            ]);
            Res::html(PublicSiteShell::page($site, $title, Shop::productsListHtml($site, $args), '/shop', $head));
        }
        if (preg_match('#^/shop/dl/([^/]+)/([^/]+)/?$#i', $path, $dlm)) {
            Shop::digitalDownloadRoute($site, (string) $dlm[1], (string) $dlm[2]);
        }
        if (preg_match('#^/shop/category/([a-z0-9-]+)/?$#i', $path, $pm)) {
            Res::securityHeaders();
            $cat = Shop::categoryBySlug((string) $site['id'], $pm[1], true);
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $head = $cat !== null ? Shop::metaHeadHtml([
                'description' => (string) ($cat['description'] ?? '') !== '' ? (string) $cat['description'] : (string) $cat['name'],
                'canonical' => $host !== '' ? '//' . $host . '/shop/category/' . rawurlencode((string) $cat['slug']) : '/shop/category/' . rawurlencode((string) $cat['slug']),
            ]) : '';
            Res::html(PublicSiteShell::page($site, '商品分类', Shop::categoryPageHtml($site, $pm[1], ['locale' => Shop::visitorLocale((string) $site['id'], $site)]), '/shop/category/' . rawurlencode($pm[1]), $head));
        }
        if (preg_match('#^/shop/([a-z0-9-]+)/?$#i', $path, $pm)) {
            $shopLocale = (string) (Req::query('lang') ?? '') !== '' ? I18n::normalizeTag((string) Req::query('lang')) : Shop::visitorLocale((string) $site['id'], $site);
            $p = Shop::bySlug((string) $site['id'], $pm[1], true);
            $pDisp = $p !== null ? Shop::localizedProduct((string) $site['id'], $p, $shopLocale) : null;
            $head = $pDisp !== null ? Shop::metaHeadHtml(Shop::productMeta($pDisp)) : '';
            $detail = Shop::productDetailHtml($site, $pm[1], ['locale' => $shopLocale]);
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, $pDisp !== null ? Shop::productMeta($pDisp)['title'] : '商品', $detail, '/shop/' . rawurlencode($pm[1]), $head));
        }
        if ($path === '/cart') {
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '购物车', (string) Shop::cartHtml($site), '/cart'));
        }
        if ($path === '/checkout') {
            $err = trim((string) (Req::query('err') ?? ''));
            $errHtml = $err !== '' ? '<p style="color:#dc2626;font-size:14px;margin:0 0 12px">' . Str::h($err) . '</p>' : '';
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '结算', $errHtml . (string) Shop::checkoutHtml($site), '/checkout'));
        }
        if ($path === '/order-placed') {
            $ref = (string) (Req::query('order') ?? '');
            $o = $ref !== '' ? Shop::order((string) $site['id'], $ref) : null;
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '订单已提交', $o ? Shop::orderPlacedHtml($site, $o) : '<p>未找到订单。</p>', '/order-placed'));
        }
        if (preg_match('#^/order-lookup/?$#', $path)) {
            $siteId = (string) $site['id'];
            if (Req::method() === 'POST') {
                $o = Shop::orderLookup($siteId, (string) Req::input('order_no', ''), (string) Req::input('email', ''));
                if ($o !== null) {
                    Res::securityHeaders();
                    Res::html(PublicSiteShell::page($site, '订单详情', Shop::orderLookupHtml($site, $o), '/order-lookup'));
                }
                Res::securityHeaders();
                Res::html(PublicSiteShell::page($site, '订单查询', Shop::orderLookupFormHtml($site, '订单号或邮箱不匹配'), '/order-lookup'));
            }
            $no = trim((string) (Req::query('order') ?? ''));
            $em = trim((string) (Req::query('email') ?? ''));
            if ($no !== '' && $em !== '') {
                $o = Shop::orderLookup($siteId, $no, $em);
                if ($o !== null) {
                    Res::securityHeaders();
                    Res::html(PublicSiteShell::page($site, '订单详情', Shop::orderLookupHtml($site, $o), '/order-lookup'));
                }
                Res::securityHeaders();
                Res::html(PublicSiteShell::page($site, '订单查询', Shop::orderLookupFormHtml($site, '订单号或邮箱不匹配'), '/order-lookup'));
            }
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '订单查询', Shop::orderLookupFormHtml($site), '/order-lookup'));
        }
        // slug 路由显式入口：/go/{slug}
        if (preg_match('#^/go/([A-Za-z0-9._-]{1,64})/?$#', $path, $m)) {
            Routes::dispatch($site, $m[1]);
        }
        // 客户账户：/account /account/login /account/register /account/orders /account/addresses
        $siteIdA = (string) $site['id'];
        $custA = Shop::currentCustomer($siteIdA);
        if ($path === '/account' || $path === '/account/') {
            Res::securityHeaders();
            if ($custA === null) {
                Res::html(PublicSiteShell::page($site, '客户登录', Shop::accountLoginHtml($site), '/account/login'));
            }
            Res::html(PublicSiteShell::page($site, '我的账户', Shop::accountPageHtml($site, $custA), '/account'));
        }
        if ($path === '/account/login') {
            $err = trim((string) (Req::query('err') ?? ''));
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '客户登录', Shop::accountLoginHtml($site, $err !== '' ? $err : null), '/account/login'));
        }
        if ($path === '/account/register') {
            $err = trim((string) (Req::query('err') ?? ''));
            Res::securityHeaders();
            Res::html(PublicSiteShell::page($site, '注册账户', Shop::accountRegisterHtml($site, $err !== '' ? $err : null), '/account/register'));
        }
        if ($path === '/account/orders' || $path === '/account/orders/') {
            Res::securityHeaders();
            if ($custA === null) {
                Res::html(PublicSiteShell::page($site, '客户登录', Shop::accountLoginHtml($site, '请先登录'), '/account/login'));
            }
            Res::html(PublicSiteShell::page($site, '我的订单', Shop::accountOrdersHtml($site, $custA), '/account/orders'));
        }
        if ($path === '/account/addresses' || $path === '/account/addresses/') {
            Res::securityHeaders();
            if ($custA === null) {
                Res::html(PublicSiteShell::page($site, '客户登录', Shop::accountLoginHtml($site, '请先登录'), '/account/login'));
            }
            $err = trim((string) (Req::query('err') ?? ''));
            Res::html(PublicSiteShell::page($site, '地址簿', Shop::accountAddressesHtml($site, $custA, $err !== '' ? $err : null), '/account/addresses'));
        }
        if ($path === '/wishlist' || $path === '/wishlist/') {
            Res::securityHeaders();
            $err = trim((string) (Req::query('err') ?? ''));
            $email = $custA !== null ? (string) $custA['email'] : (string) Req::cookie('ac_shop_wl_email');
            Res::html(PublicSiteShell::page($site, '我的心愿单', Shop::wishlistHtml($site, $custA, $email, $err !== '' ? $err : null), '/wishlist'));
        }
        // 多语言：消费 /{lang}/ 前缀 + ?lang，解析访客语言（cookie → Accept-Language → 站点默认）。
        // 零变化门禁：仅当「站点注册了语言」或「本次显式带了 ?lang / 语言前缀」时才走 i18n，否则按原路径原样渲染。
        $siteId = (string) $site['id'];
        $registered = array_map(static fn(array $r): string => (string) $r['tag'], Sites::languages($siteId));
        $queryLang = isset($_GET['lang']) ? (string) $_GET['lang'] : '';
        $prefix = I18n::routeLang($registered, $path);
        $engage = ($registered !== []) || ($queryLang !== '') || ($prefix !== null);
        if (!$engage) {
            PublicSite::render($site, $path);
        } else {
            $rest = $path;
            if ($prefix !== null) {
                $rest = '/' . ltrim(substr($path, strlen($prefix) + 1), '/');
            }
            [$lang, $writePref] = I18n::resolveLang(
                $site,
                (string) (Req::cookie('lang_pref') ?? ''),
                (string) (Req::header('accept-language') ?? ''),
                $queryLang !== '' ? $queryLang : ($prefix ?? null),
                Sites::defaultTag($siteId)
            );
            if ($writePref) {
                I18n::writePrefCookie($lang);
            }
            if ($queryLang !== '') {
                // 显式 ?lang：写 cookie 后 303 回不带 lang 的同页（记住选择）
                http_response_code(303);
                Res::securityHeaders();
                Res::header('Cache-Control', 'no-store');
                Res::header('Location', $rest);
                exit;
            }
            PublicSite::render($site, $rest, false, $lang);
        }
    }
    if ($path === '/') {
        // 主域名根路径：已登录直接进控制台（保持老习惯）；其余访客看产品落地页。
        // 未绑定本站的域名一律给落地页 —— 访客带着别处的登录 cookie 也不该被弹到 /admin。
        if (SiteContext::isSystemHost($host) && Auth::user()) {
            http_response_code(302);
            Res::securityHeaders();
            Res::header('Cache-Control', 'no-store');
            Res::header('Location', '/admin');
            exit;
        }
        Landing::show();
    }
}

/* ============ 5. 其余交给 Router ============ */
if ($isReserved) {
    $r->dispatch($method, $path);
}

Res::html('<h1>404</h1><p>页面不存在。</p><p><a href="/">回首页</a></p>', 404);

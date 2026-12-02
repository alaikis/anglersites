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
require $root . '/app/Storage.php';
require $root . '/app/Render.php';
require $root . '/app/Templates.php';
require $root . '/app/Views.php';
require $root . '/app/Update.php';
require $root . '/app/Controllers/Admin.php';
require $root . '/app/Controllers/Api.php';
require $root . '/app/Controllers/AuthPages.php';
require $root . '/app/Controllers/PublicSite.php';
require $root . '/app/Controllers/Landing.php';
require $root . '/app/Controllers/Mcp.php';

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}

Env::load($root . '/.env');
if (!Env::get('APP_SECRET')) {
    http_response_code(500);
    echo 'APP_SECRET 未配置';
    exit;
}

$dbPath = Env::get('DB_PATH') ?: 'data/app.sqlite';
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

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
    Res::err('INTERNAL', '服务内部错误，请稍后重试（request_id 可查日志）', 500);
});

/* ============ 1. 细路由（后台 / API / 认证） ============ */
$r = new Router();

// 健康检查
$r->get('/healthz', static function (array $a): void {
    Res::json(['ok' => true, 'time' => Str::now()]);
});

// 认证
$r->get('/login', static fn(array $a) => AuthPages::show('login'));
$r->post('/login', [AuthPages::class, 'login']);
$r->get('/register', static fn(array $a) => AuthPages::show('register'));
$r->post('/register', [AuthPages::class, 'register']);
$r->post('/logout', [AuthPages::class, 'logout']);
$r->get('/onboarding', [AuthPages::class, 'onboarding']);
$r->post('/onboarding', [AuthPages::class, 'onboarding']);

// 后台
$r->get('/admin', [Admin::class, 'index']);
$r->get('/admin/s/{site}', [Admin::class, 'dashboard']);
$r->get('/admin/s/{site}/collections', [Admin::class, 'collections']);
$r->post('/admin/s/{site}/collections', [Admin::class, 'collectionCreate']);
$r->get('/admin/s/{site}/collections/{id}', [Admin::class, 'collectionEdit']);
$r->post('/admin/s/{site}/collections/{id}', [Admin::class, 'collectionUpdate']);
$r->post('/admin/s/{site}/home', [Admin::class, 'homeSet']);
$r->post('/admin/s/{site}/home/clear', [Admin::class, 'homeClear']);
$r->get('/admin/s/{site}/entries', [Admin::class, 'entries']);
$r->get('/admin/s/{site}/entries/new', [Admin::class, 'entryNew']);
$r->post('/admin/s/{site}/entries/new', [Admin::class, 'entryStore']);
$r->get('/admin/s/{site}/entries/{id}', [Admin::class, 'entryEdit']);
$r->post('/admin/s/{site}/entries/{id}', [Admin::class, 'entryUpdate']);
$r->post('/admin/s/{site}/entries/{id}/publish', [Admin::class, 'entryPublish']);
$r->post('/admin/s/{site}/entries/{id}/unpublish', [Admin::class, 'entryUnpublish']);
$r->post('/admin/s/{site}/entries/{id}/delete', [Admin::class, 'entryDelete']);
$r->get('/admin/s/{site}/media', [Admin::class, 'media']);
$r->post('/admin/s/{site}/media', [Admin::class, 'mediaUpload']);
$r->post('/admin/s/{site}/media/{id}/trash', [Admin::class, 'mediaTrash']);
$r->get('/admin/s/{site}/analytics', [Admin::class, 'analytics']);
$r->get('/admin/s/{site}/domains', [Admin::class, 'domains']);
$r->post('/admin/s/{site}/domains', [Admin::class, 'domainAdd']);
$r->post('/admin/s/{site}/domains/{id}/primary', [Admin::class, 'domainPrimary']);
$r->post('/admin/s/{site}/domains/{id}/verify', [Admin::class, 'domainVerify']);
$r->post('/admin/s/{site}/domains/{id}/delete', [Admin::class, 'domainDelete']);
$r->get('/admin/s/{site}/settings', [Admin::class, 'settings']);
$r->post('/admin/s/{site}/settings', [Admin::class, 'settingsSave']);
$r->post('/admin/s/{site}/settings/tokens', [Admin::class, 'tokenCreate']);
$r->post('/admin/s/{site}/settings/tokens/{id}/revoke', [Admin::class, 'tokenRevoke']);
$r->post('/admin/s/{site}/settings/update-check', [Admin::class, 'updateCheck']);
$r->post('/admin/s/{site}/settings/update-apply', [Admin::class, 'updateApply']);
$r->get('/admin/s/{site}/docs', [Admin::class, 'docs']);

// 模板外观（可视化编辑器）
$r->get('/admin/s/{site}/templates', [Admin::class, 'templates']);
$r->get('/admin/s/{site}/templates/new', [Admin::class, 'templateNew']);
$r->get('/admin/s/{site}/templates/preview', [Admin::class, 'templatePreview']);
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

/* ============ 2. 媒体读取（proxy 模式：/media/{id}） ============ */
if (preg_match('#^/media/([A-Za-z0-9]+)(?:/[^/]+)?$#', $path, $m)) {
    $mediaId = $m[1];
    $cached = null;
    $html = (string) (Req::query('v') ?? '');
    $row = Db::one("SELECT * FROM media WHERE id = ? AND status = 'ready'", [$mediaId]);
    if (!$row) {
        Res::err('MEDIA_NOT_FOUND', '文件不存在', 404);
    }
    $fh = Media::driver()->readStream((string) $row['key']);
    Res::header('Content-Type', (string) $row['mime']);
    Res::header('Content-Length', (string) $row['size']);
    Res::header('Cache-Control', 'public, max-age=31536000, immutable');
    Res::header('ETag', '"' . substr(hash('sha256', (string) $row['key']), 0, 16) . '"');
    fpassthru($fh);
    fclose($fh);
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
    PublicSite::render($site, $sub);
}

/* ============ 4. 前台站点（按 Host 定位） ============ */
$reserved = ['/admin', '/api', '/login', '/register', '/logout', '/onboarding', '/assets', '/healthz', '/mcp', '/docs', '/skills.md'];
$isReserved = false;
foreach ($reserved as $prefix) {
    if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
        $isReserved = true;
        break;
    }
}

if (!$isReserved) {
    $host = (string) (Req::header('host') ?? '');
    $site = SiteContext::byHost($host);
    if ($site) {
        // 前台埋点
        if ($path === '/_e') {
            PublicSite::collect($site);
        }
        PublicSite::render($site, $path);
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

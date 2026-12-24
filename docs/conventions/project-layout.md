# 工程目录与扩展约定（大型项目口径）

目标：单体不拆进程，但目录、依赖方向和扩展边界按大型项目的规矩来；**旧路径保持兼容**，新代码按本文放。

## 目标结构

```
public/            唯一入口（index.php）+ 静态资源；不做业务
app/
  Controllers/     路由落点（Admin/Api/Mcp/PublicSite/AuthPages…），只做入参校验 + 调服务
  Plugins/         扩展运行时（Hooks / PluginManifest / PluginManager）
  <领域>.php       领域服务（Entries/Ads/Analytics/…），无 HTTP 细节
  Support.php      基础设施（Env/Db/Str/Req/Res/Log），保持薄
views/
  pages/           后台页面模板
  partial/         片段
migrations/        只增不改；文件名 NN_xxx.sql
extensions/        第三方扩展（vendor/name/plugin.json + plugin.php）
docs/              设计、约定、交接（docs/conventions/*）
tests/             纯 PHP 断言脚本，零框架
scripts/           verify.sh 等运维脚本
bin/               CLI（migrate / update / plugin / response / variant / compliance）
```

## 硬规则

1. **依赖方向**：`public → Controllers → 领域服务 → Support`；反向不允许。领域服务不得引用视图或控制器。
2. **入口只有 `public/index.php`**：新路由统一注册在这里，URL 形态 `/admin/s/{site}/...`、`/api/v1/...`、`/mcp` 不改。
3. **迁移只增不改**：新表/列用新文件；回填逻辑写进迁移或一次性脚本，不写进请求路径。
4. **不破坏发布链**：整包 zip 覆盖 + `VERSION` 递增（第三位），不引入运行时 composer 依赖。
5. **新代码分层**：新领域服务放 `app/<领域>.php`（全局类，保持现有风格）；只有扩展运行时允许放 `app/Plugins/`。
6. **旧代码渐进迁移**：移动文件时保留旧路径 require 兼容一版，再在下一版删除；不在同一版里同时改行为与路径。

## 扩展（插件）体系

扩展是**受信任的 PHP 代码**（没有沙箱），只装能审阅的扩展。

### 目录与清单

```
extensions/<vendor>/<name>/
  plugin.json     清单（必需）
  plugin.php      入口（清单里的 main）
  ...             扩展自带资源
```

```json
{
  "vendor": "example",
  "name": "hello",
  "version": "1.0.0",
  "title": "示例扩展",
  "description": "一句话说明",
  "author": "Fisher",
  "requires": ">=1.3.0",
  "main": "plugin.php",
  "hooks": ["page.html", "mcp.tools"]
}
```

- `id = vendor/name`，两段都只允许小写字母、数字与 `. _ -`。
- `main` 必须在扩展目录内；`requires` 目前只支持 `>=x.y.z`。
- 清单坏掉或版本不满足时，后台「系统 → 扩展」会标红，扩展不会加载。

### 生命周期

- 启用状态存 `plugins` 表（迁移 39）；**默认停用**。
- 每次请求启动时 `PluginManager::boot()` 只 `require` 已启用且版本满足的入口文件。
- 停用只停止加载，不删代码；卸载 = 删除目录 + 清 `plugins` 行（命令行 `disable` 后手动删）。

### 扩展点（Hooks）

| 事件 | 类型 | 载荷 | 说明 |
| --- | --- | --- | --- |
| `page.html` | filter | `site/entry/path` | 前台整页 HTML（最后一个改动点） |
| `admin.nav.items` | filter | `site` | 后台侧边栏分组，可追加菜单项 |
| `admin.nav.top` | filter | `site` | 后台顶部导航 |
| `analytics.event` | filter | `site_id` | 访问日志行（只能改 `analytics_events` 已有列） |
| `mcp.tools` | filter | — | MCP 工具定义列表 |
| `mcp.call` | filter | `name/args/site_id/site` | 接管自己声明的 MCP 工具，返回 `null` 表示不处理 |
| `plugins.booted` | emit | `ids` | 扩展加载完成 |

```php
Hooks::on('page.html', static function (string $html, array $p): string {
    return str_replace('</body>', '<div data-plugin="me/x"></div></body>', $html);
}, 20);
```

回调异常会被捕获并写日志（`plugin_hook_failed`），不会中断请求。

### 命令

```bash
php bin/plugin.php list
php bin/plugin.php scan
php bin/plugin.php install --from=/path/to/plugin-dir
php bin/plugin.php enable example/hello
php bin/plugin.php disable example/hello
```

后台：系统 → 扩展（列出/启用/停用/看清单错误）。MCP 与 REST 不提供启停接口，避免远程提权。

### 边界

- 扩展不能改核心表结构；需要新表就自带迁移并在 `plugins.booted` 里自行 `CREATE TABLE IF NOT EXISTS`（或提交到核心迁移）。
- 扩展只通过 `Hooks` 与核心交互，不直接改核心文件；核心也不 import 具体扩展。
- 单站点差异用站点设置/内容表达，不要把某站品牌写进扩展。

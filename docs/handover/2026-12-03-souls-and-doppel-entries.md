# 2026-12-03 分身 / 灵魂条件组入口与 /mcp 顶层路径修复

## 背景
用户报障两条：
1. `/skills.md`、`/mcp` 线上 404。
2. `/admin/s/{site}/entries` 页没有“创建分身”，也没有“创建分身条件组（灵魂）”入口。

## 一、404 定位与修复
- 本地 `public/index.php` 已注册 `GET/POST /mcp`、`GET /skills.md`、`GET /docs`，本地访问 200。
- 线上返回源站/Apache 风格 404，说明请求未进入 PHP 前端控制器，属 nginx 顶层路径未转发。
- 新增 `deploy/nginx-paths.conf`：`/mcp`、`/skills.md`、`/docs`、`/sitemap.xml` 显式 `location`，`try_files $uri /index.php?$query_string;`。
- `deploy/remote-post-deploy.sh`：
  - 幂等把上述片段插入 `/www/server/panel/vhost/nginx/${DOMAIN}.conf`，以 `GENERATED-BY-ANGLERSITES` 标记防重复；
  - 改前备份 vhost，`nginx -t` 失败自动回滚，成功后 reload；
  - 探活清单把 `/mcp`、`/skills.md`、`/docs` 提升为“必须 200”。

## 二、灵魂条件组（可复用条件）
- 迁移 `migrations/010_variant_souls.sql`：新建 `variant_souls(id, site_id, name, conditions_json, note, status, created_at, updated_at, deleted_at)` + 索引，`variants` 增 `soul_id`。
- `app/Souls.php`：`listOf / keyed / get / create / update / toggle / remove / conditionsOf / status / summary / json`。
  - 条件统一走 `Conditions::assert()`，机器判定字段（`is_bot`、`risk_score`、`is_reviewer` 等）依旧硬拒绝。
  - 删除为软删（`deleted_at` + `status=paused`），并刷新变体解析缓存。
- `app/Variants.php`：新增 `effectiveConditions()` —— 变体绑定灵魂且灵魂 active 时用灵魂条件，否则回落变体自身 `conditions_json`；灵魂暂停/删除不会静默放宽为全员命中。`create/update` 校验灵魂归属当前站点。

## 三、entries 页新增入口
- 视图 `views/pages/entries.php` 新增两块：
  - “灵魂 · 分身条件组”：创建、启停、删除、条件摘要、被引用数。
  - “分身 · 条目级变体”：按条目创建、绑定灵魂、priority/status/is_fallback/conditions_json/payload_json、有效条件与命中数、启停删除。
  - 列表操作列增“分身(n)”按钮，支持 `?entry=...#variants` 预选。
- 第三块只读摘要：“影分身池 · 跨条目粘性分身”，列出响应槽、池名、挑法（`weighted/failover/least_fail/random`）、分身躯、状态，跳转 `/responses?slot=...#pool-<key>` 管理。
- 控制器 `app/Controllers/Admin.php` 新增 `entryTitles()`、`doppelPools()` 与 `variantCreate / variantToggle / variantDelete / soulCreate / soulToggle / soulDelete / goEntries`。

## 四、路由
```
POST /admin/s/{site}/variants
POST /admin/s/{site}/variants/{id}/toggle
POST /admin/s/{site}/variants/{id}/delete
POST /admin/s/{site}/souls
POST /admin/s/{site}/souls/{id}/toggle
POST /admin/s/{site}/souls/{id}/delete
```

## 五、验证
- `tests/soul_test.php` 新增并接入 `scripts/verify.sh`：33 项全通过（含 entries 页三块区块、灵魂暂停回落、影分身池列表）。
- 全量：PHP lint 72/0；compliance 40、variant 68、entry_page 49、response 87、doppel 71、bot 48、risk 61、soul 33、admin 34、e2e 156，全部 0 失败。

## 六、发布注意
- 线上生效依赖 Jenkins job `sites_elstella_net` 触发；提交 `bf2d80f` 已推送 `origin/main`。
- 首次发布后需确认：`/mcp`、`/skills.md`、`/docs` 回 200；`/admin/s/{site}/entries` 出现灵魂/分身/影分身池三块；`/assets/app.css` 长度变化（侧边栏折叠样式）。
- 若 nginx 补丁未生效，检查 vhost 是否被宝塔面板重写覆盖，重新跑一次发布即可（脚本幂等）。

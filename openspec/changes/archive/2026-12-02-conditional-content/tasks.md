# Tasks — conditional-content

## 1. P0 合规底座

- [x] 1.1 `migrations/003_compliance.sql`：`sites.rating` / `deployment_mode` / `geo_mode`、`entries.rating`、`geo_rules`、`compliance_log` 及索引
- [x] 1.2 `app/Compliance.php`：`Rating` / `Deployment` / `GeoPolicy` / `ComplianceException` / `Geo` / `GeoRules` / `Gate` / `ComplianceLog`
- [x] 1.3 `Rating::assert()` 硬校验：非 general 分级不允许落 saas_shared
- [x] 1.4 `Repo`：`Sites::create()` 写默认合规字段、`Sites::updateCompliance()`、`Entries::setRating()`
- [x] 1.5 `PublicSite::render()` 站点级门禁 + `build()` 条目级门禁，后台预览绕过
- [x] 1.6 后台设置页新增「内容分级与合规」区块，保存失败回显错误
- [x] 1.7 `bin/compliance.php`：site:set / rule:add / log / check 等 11 个动作
- [x] 1.8 `tests/compliance_test.php`：40 条断言（schema、校验、规则、门页、审计、HTTP）

## 2. P1 条件引擎内核

- [x] 2.1 `migrations/004_variants.sql`：`variants` 表与 3 个索引
- [x] 2.2 `app/Context.php`：白名单字段采集、单请求缓存、bucket cookie、`preset()` 供测试注入
- [x] 2.3 `app/Conditions.php`：13 种操作符、字段白名单、`all` 单层语义、`explain()`
- [x] 2.4 `app/Variants.php`：`forEntry` / `forBlock` / `resolve` / `apply` / `bump` / `create` / `update` / `remove`，写入后自动 `flush()` 解析缓存
- [x] 2.5 `app/Render.php`：`Render::entryBody()`，支持 `variant-slot` 块占位
- [x] 2.6 `views/site.php`：详情正文改走 `Render::entryBody($entry)`
- [x] 2.7 `PublicSite::build()`：合规门禁后应用条目变体，输出 `X-Variant` / `X-Variant-Source`
- [x] 2.8 `PublicSite::context()`：支持后台模板预览 `__ctx` 注入
- [x] 2.9 `bin/variant.php`：add / list / on / off / rm / test / check
- [x] 2.10 `tests/variant_test.php`：68 条断言（DSL、解析、兜底、渲染、HTTP）

## 3. 验证

- [x] 3.1 `scripts/verify.sh` 纳入 `compliance_test.php` 与 `variant_test.php`
- [x] 3.2 全量 `bash scripts/verify.sh 8100` → VERIFY PASSED
- [x] 3.3 基线不回退：`entry_page_test` 49/0，`e2e` 156/0

## 4. 遗留（下一阶段）

- [ ] 4.1 后台变体管理页（列表 / 新建 / 条件体检 / 上下文预览），当前靠 `bin/variant.php`
- [ ] 4.2 P1.5 年龄门：`AgeVerifier` 接口 + L1 声明式校验 + 签名 cookie
- [ ] 4.3 变体命中报表与 `hit_count` 日聚合视图

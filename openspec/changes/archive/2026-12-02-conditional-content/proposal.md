# Proposal — conditional-content

## Why

站点只有「一份内容」，无法按访问者的设备、语言、地理细分或来源参数给出不同展示。三件真实需求撞在一起：

1. **合规定向**：限制性内容（如美国某些州的大麻信息、荷兰的成人内容）需要在允许的地区才展示，在禁止的地区明确拒绝，而不是一律上线或一律下线。
2. **SEO 与防护分流**：同一 URL 对搜索引擎爬虫、普通访客、可疑流量给不同响应，减少被恶意抓取与镜像的概率。
3. **投放差异化**：不同渠道（utm / referrer）落地同一篇内容时，标题、按钮文案、附件下载链接需要按来源切换。

前两项是合规与基础设施，第三项是投放效率。三者共用一套「请求上下文 + 条件命中 + 内容变体」机制，因此合并为一个能力来做。

## What Changes

**A. P0 合规底座（先做，独立可交付）**

- 站点级 `sites.rating`（general / sensitive / restricted）、`sites.deployment_mode`（saas_shared / tenant_domain / self_hosted）、`sites.geo_mode`（off / whitelist / strict）。
- 条目级 `entries.rating`：为空表示继承站点。
- 硬校验：`rating !== general` 且 `deployment_mode === saas_shared` 时拒绝保存，抛 `ComplianceException`，不允许通过任何入口绕过。
- `geo_rules` 表：按 country / region / city 配置 allow / block / age_gate / notice，条目级规则优先于站点级。
- `Geo` 本地库查询（GeoLite2 City），位置未知按最严格处理，不调用外部 Geo API。
- 门禁页：451（block）、年龄门（age_gate）、告知页（notice），页面不含任何真实正文，带 noindex，不引用站点模板资源。
- `compliance_log` 审计：只记录非 allow 决策，IP 存 HMAC 摘要并带月份分区字段。

**B. P1 条件引擎内核**

- `variants` 表：entry / block / field 三种 target，priority 排序，is_fallback 兜底。
- `Context::collect()`：设备、系统、浏览器、语言、国家/地区/城市、referrer_host、utm、时间、星期、bucket、is_new_visitor、entry_tag、is_bot、query.*，一次请求只算一次。
- `Conditions`：单层 `all`（AND）+ 值数组（OR），操作符 13 种，字段白名单，不做正则，不提供 UA 原文与审核员字段。
- `Variants::resolve()`：active 变体按 priority DESC、created_at ASC 命中；无命中走 fallback；再无则原内容。
- 渲染接入：`Render::entryBody()` + `variant-slot` 块占位；`PublicSite::build()` 在合规门禁之后应用条目变体，输出 `X-Variant` 调试头。
- 后台模板预览支持 `__ctx` 注入上下文模拟。

## Capabilities

### New

- `content.compliance-gate`：分级 + 部署模式 + 地理规则组成的门禁，限制性内容在共享 SaaS 层无法上线。
- `content.conditional-variants`：按请求上下文切换内容展示，无变体时 100% 回退原内容。

### Modified

- `admin.site-settings`：设置页新增「内容分级与合规」区块。
- `public.site-render`：前台渲染链路增加门禁与变体解析。

## Non-goals

- 不做整页 Streaming SSR（已在设计文档中论证暂不必要）。
- 不提供 UA 原文、审核员识别、审核规避类字段与模板。
- 不做变体的可视化条件编辑器（本轮用 CLI + 后续后台页）。
- 不改 API `/api/v1/entries` 行为。

## Impact

- 新增 2 个迁移：`003_compliance.sql`、`004_variants.sql`。
- 新增 4 个类：`Compliance`、`Context`、`Conditions`、`Variants`；2 个 CLI。
- 修改 `PublicSite`、`Admin`、`Repo`、`Render`、`views/site.php`、`views/pages/settings.php`、`public/index.php`、`scripts/verify.sh`。
- 兼容性：无变体、`geo_mode=off`、`rating=general` 的站点行为与改动前完全一致。

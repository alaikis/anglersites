---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_12c2318aee8111f1961f525400f8a581
    ReservedCode1: R/xqD1T5nKRxKtmk4z93gcxwcEo+6gBtCFAIh7osob+pbb0vB6BGOWqteJgdgTaeijnk8YQjf157GWwDYWswPu2vmcv/z8AQVb0y8Pi6xqOhARgyaeu9+4HszlndVmZKHSlskcNd8fKc7wK+F03un2WSuM2y/mPwQLO8tkJyurEVi/4ObluP9O3nn2A=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_12c2318aee8111f1961f525400f8a581
    ReservedCode2: R/xqD1T5nKRxKtmk4z93gcxwcEo+6gBtCFAIh7osob+pbb0vB6BGOWqteJgdgTaeijnk8YQjf157GWwDYWswPu2vmcv/z8AQVb0y8Pi6xqOhARgyaeu9+4HszlndVmZKHSlskcNd8fKc7wK+F03un2WSuM2y/mPwQLO8tkJyurEVi/4ObluP9O3nn2A=
---

# 设计：动态响应内容池工具箱

## 一、总体分层

```
请求 → 站点门禁（Compliance::Gate，rating/deployment/geo）
     → 条目门禁（entries.rating）
     → 响应解析（ResponsePool::resolve）
            ├─ 条件池（按 group_key 分组，组内 OR、组间竞争）
            └─ 兜底池（is_fallback=1，权重 + bucket 稳定轮换）
     → 输出（download / html / image / video / redirect）
     → 流水（response_events）
```

合规判定恒先于响应解析，任何一层拒绝都不会进入内容选择，避免「合规未过却已选好内容」的越权路径。

## 二、能力 A：默认兜底池 + 多组条件过滤池

数据模型：

- `response_slots`：响应槽，站点内以 `ref` 唯一（`[A-Za-z0-9._-]{1,64}`）。
- `responses`：响应条目。`slot_id` + `group_key` + `type` + `priority` + `weight` + `is_fallback` + `conditions_json` + `payload_json`。
- `response_groups`：组级元信息。`group_key` 唯一（软删范围内），带 `priority`、组级 `conditions_json`、`status(active/paused)`。

解析算法（`ResponsePool::resolve`）：

1. 取该槽全部 `status='active'` 条目，按 `priority DESC, created_at ASC`。
2. `is_fallback=1` 的条目进兜底池，其余按 `group_key` 归组。
3. 组级门禁：组未登记视为默认组；组 `status != active` 或组级条件不满足时，整组跳过。
4. 组内条目用 `Conditions::matches()` 过滤，命中者进该组候选池。
5. 组间排序：组优先级优先，同优先级按 `group_key` 字典序，保证结果稳定可复现。
6. 组内选择：`pickWeighted()` 用 `ctx.bucket` 做稳定分流，同一访客在同一组内始终看到同一条。
7. 全部条件组落空后，回落到兜底池做权重轮换；兜底池也空则返回 `none`。

输出头：条件命中返回 `X-Response-Source: conditional`，兜底返回 `fallback`；两者都带 `Cache-Control: private, no-store` 与 `X-Robots-Tag: noindex,nofollow,noarchive`，避免被中间缓存或搜索引擎固化。

## 三、能力 B：广告/审查场景的合规技术支持

定位：提供工具与证据链，不提供伪装。

| 能力 | 实现 |
| --- | --- |
| 审核友好预览 | `ResponsePool::previewUrl(slot, respId, ttl=1800)` 生成 `/rp/{ref}?e=&s=[&rid=]` 短签链接，审阅者可见、无需登录态，签名过期自动失效 |
| 一致性自查 | `ResponsePool::audit(siteId, slotId)` 输出条目/分组清单与告警（缺兜底、组无候选、类型与载荷不匹配等） |
| 审计流水 | `response_events` 记录决策结果、来源、状态、设备、地区、IP 的 HMAC 摘要（不落明文 IP） |
| 可配置开关 | 槽、条目、分组三级 `status`（active/paused/draft），支持按场景即时收口 |
| 地域/分级本地化 | 复用 `geo_rules` 与 `rating`，对多地区投放做合规区隔而非差异化欺骗 |

明确不做：识别审核员/爬虫后切换另一套内容（cloaking）、伪造下载来源、绕过平台审核。文档与后台字段说明页均按此口径撰写。

## 四、能力 C：模板标签调用体系

不新增模板语法，走既有 `Shortcodes::render()` 管线，标签清单：

| 标签 | 作用 |
| --- | --- |
| `[[slot:槽ref]]` | 在页面内嵌入响应槽，按当前上下文实时解析 |
| `[[asset:资产ref]]` | 输出资产直链（带 HMAC 签名与过期） |
| `[[asset:资产ref img]]` | 输出 `<img>` 标签 |
| `[[route:slug]]` | 输出 slug 路由的最终地址 |
| `[[term:category/分类slug]]` | 输出分类归档链接 |
| `[[term:category/分类slug list=5]]` | 输出该分类下最多 5 条条目列表 |
| `[[terms:category]]` / `[[terms:tag]]` | 输出分类树 / 标签云 |

后台 `views/pages/response_docs.php` 提供标签、载荷 JSON、条件操作符与门禁说明的在线速查页（`/admin/s/{site}/responses/docs`）。

## 五、能力 D：分类法（类 WordPress）

- `terms`：`taxonomy` 区分 `category`（树状，靠 `parent_id`）与 `tag`（扁平）。`slug` 在 `(site_id, taxonomy)` 内唯一（软删范围内）。
- `entry_terms`：条目与词条多对多，`PRIMARY KEY (entry_id, term_id)` 天然幂等。
- `terms.entry_count` 由归档渲染时维护，避免每次列表页聚合计数。
- 前台归档：`PublicSite::render()` 内部分发 `/t/{taxonomy}/{slug}`，无需在 `public/index.php` 重复注册。
- 后台：`/admin/s/{site}/taxonomy` 支持建分类/标签、删除、跳转归档页。

## 六、能力 E：slug 体系与路由匹配

`routes` 表字段：`site_id, slug, target_type, target_ref, status, priority, conditions_json, hit_count, note`。

- `target_type` ∈ `slot | asset | entry | redirect | html`；`assertTarget()` 在写入时校验目标真实存在（slot/asset 查表，entry 查条目，redirect 要求 http(s) URL，html 限长）。
- 解析：`Routes::dispatch()` 先 `bySlug()`（仅 active），再 `Context::collect()` + `matched()` 判定路由级条件，命中后按类型分发；`slot` 直接转 `ResponsePool::dispatch()`，`asset` 转签名下载，`redirect` 302，`html` 直出。
- 保留字：`go, r, dl, rp, media, admin, api, mcp, healthz, assets, _e, c, tag, post, p, upload, uploads, login, logout, sitemap, robots.txt` 等不可用于 slug，避免与既有路由冲突。
- 冲突检测：`assertFree()` 同时检查 `routes` 内重复、保留字、以及与 `entries`、`collections` slug 的碰撞。
- 计数：命中即 `hit_count + 1`，便于投放后回收效果。

## 七、后台控制面

| 页面 | 路径 | 能力 |
| --- | --- | --- |
| 动态响应 | `/admin/s/{site}/responses` | 槽增改启停、条目增改启停删、分组增改启停删、一致性自查、最近流水、预览链接 |
| 字段说明 | `/admin/s/{site}/responses/docs` | 标签、载荷、条件、门禁速查 |
| 分类标签 | `/admin/s/{site}/taxonomy` | 分类树、标签列表、新建、删除、归档页跳转 |
| 短链路由 | `/admin/s/{site}/routes` | 路由列表、新建、启停、删除、打开目标 |

所有写操作沿用项目既有模式：`self::ctx()` → `Auth::assertCsrf()` → `Req::body()` → `try/catch HttpError` → PRG 跳转（`ok=` / `err=`）。

## 八、测试与验证

- `tests/response_test.php`：表与索引结构、资产与镜像（剔池/恢复）、签名地址篡改与过期、分组解析、权重轮换、草稿不参与、暂停兜底不出现、`/r` `/dl` 行为、流水与 IP 摘要、`/media` Range 与附件头。87 断言。
- `tests/admin_test.php`：未登录跳转、CSRF 令牌下发与校验、槽/条目/分组写操作与非法输入拦截、分类标签与归档页、短链路由冲突与启停、字段说明页内容。32 断言。
- 二者已并入 `scripts/verify.sh`，与 compliance(40) / variant(68) / entry_page(49) / e2e(156) 一起跑全量。
*（内容由AI生成，仅供参考）*

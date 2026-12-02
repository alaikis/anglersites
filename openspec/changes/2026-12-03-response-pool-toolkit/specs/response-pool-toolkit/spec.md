---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_14659568ee8111f1a20652540072b1e8
    ReservedCode1: 6KC74a5EK9TohK3/XGrK9s0rb/cCypD1roiwDJTEa59EY+TGsLtt7C/zM+Mwwp1M3ggOMmbyS4s6VxJ8hFLs80eZMqguV7wUx/Sd/43AsoO2yAMvGb8rvu/auWAAqQzrm/XJqHbUafKhD2ifNcCXLZjgp2zbWMsuAH+0GM/UzVZy8bNmMMQNTmtRdf8=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_14659568ee8111f1a20652540072b1e8
    ReservedCode2: 6KC74a5EK9TohK3/XGrK9s0rb/cCypD1roiwDJTEa59EY+TGsLtt7C/zM+Mwwp1M3ggOMmbyS4s6VxJ8hFLs80eZMqguV7wUx/Sd/43AsoO2yAMvGb8rvu/auWAAqQzrm/XJqHbUafKhD2ifNcCXLZjgp2zbWMsuAH+0GM/UzVZy8bNmMMQNTmtRdf8=
---

# 规格：response-pool-toolkit

## REQ-1 响应槽与条目

- 站点内响应槽以 `ref` 唯一，允许字符 `[A-Za-z0-9._-]{1,64}`；重复创建返回 409。
- 响应条目必须归属已存在的槽，必须有 `name`，`type` 必须是 `download/html/image/video/redirect` 之一。
- 条目 `conditions_json` 与 `payload_json` 在写入时校验：条件不符合 DSL 白名单直接拒绝；载荷与类型不匹配直接拒绝。
- `is_fallback=1` 的条目条件被强制清空为 `{"all":[]}`。

## REQ-2 分组解析优先级

- 条件组之间按 `response_groups.priority` 降序竞争；同优先级按 `group_key` 字典序，结果必须可复现。
- 组内候选按 `weight` 与 `ctx.bucket` 稳定分流，同一访客在同一组内结果稳定。
- 组级 `status != active` 或组级条件不满足时整组跳过，组内条目不得单独出面。
- 所有条件组无命中时回落兜底池；兜底池为空时返回 `none`，不得输出空白页伪造成功。
- 条件命中响应头 `X-Response-Source: conditional`，兜底为 `fallback`；两者不得被公开缓存。

## REQ-3 合规先于内容

- 任何响应解析前必须先过站点门禁与条目门禁；门禁拒绝时不得读取或选择内容。
- 响应不提供识别审查方并投喂不同内容的路径；相关能力仅限预览、自查、审计、开关与本地化。
- 预览链接必须带 HMAC 短签与过期时间，篡改或过期返回 403。

## REQ-4 模板标签

- 模板中可用 `[[slot:ref]]`、`[[asset:ref]]`、`[[asset:ref img]]`、`[[route:slug]]`、`[[term:taxonomy/slug]]`、`[[term:taxonomy/slug list=N]]`、`[[terms:taxonomy]]`。
- 未知标签、未知 ref 不得中断页面渲染，按空输出处理并保持页面可用。

## REQ-5 分类法

- `category` 支持父子层级，`tag` 为扁平；`slug` 在 `(site_id, taxonomy)` 内唯一。
- 条目与词条多对多为幂等关系，重复归类不产生重复行。
- 前台 `/t/{taxonomy}/{slug}` 返回归档页；不存在的分类返回 404。

## REQ-6 slug 路由

- slug 只允许 `[A-Za-z0-9._-]`，且不得命中保留字（`go/r/dl/rp/media/admin/api/mcp/healthz/assets/_e/c/tag/post/p/upload/uploads/login/logout/sitemap/sitemap.xml/robots.txt/create`）。
- slug 不得与同站点 `entries`、`collections` 的 slug 冲突。
- `target_type=slot|asset` 时目标必须存在；`redirect` 必须是 http(s) URL；`html` 载荷限长。
- 仅 `status=active` 的路由参与匹配，路由级条件不满足时不命中；命中后 `hit_count` 累加。
*（内容由AI生成，仅供参考）*

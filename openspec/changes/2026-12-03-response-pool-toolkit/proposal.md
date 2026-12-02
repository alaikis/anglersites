---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_11dd6fceee8111f1961f525400f8a581
    ReservedCode1: O8EvbA58TPm7eTopWtc4CwS1hAk4no245lhHEu5nef8Uz5r52cTKK8hju28iS4cBrcyAe5qhnkNeHMf+LCvHenyLvXf4aP0/LPiRoHH8TGWxMi328ETCZXl4M+CpUa+KXRpzfiSQa4DUPNH+mS8rbVYecA7yiag2Ol53l9le+nUAYaNB6DxpFO8HEHw=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_11dd6fceee8111f1961f525400f8a581
    ReservedCode2: O8EvbA58TPm7eTopWtc4CwS1hAk4no245lhHEu5nef8Uz5r52cTKK8hju28iS4cBrcyAe5qhnkNeHMf+LCvHenyLvXf4aP0/LPiRoHH8TGWxMi328ETCZXl4M+CpUa+KXRpzfiSQa4DUPNH+mS8rbVYecA7yiag2Ol53l9le+nUAYaNB6DxpFO8HEHw=
---

# 提案：动态响应内容池工具箱（response-pool-toolkit）

- 变更编号：`response-pool-toolkit`
- 日期：2026-12-03
- 状态：已实现并通过全量回归
- 关联：`conditional-content`（P0 合规底座 / P1 条件变体）、`entry-edit-page`

## 一、背景

前序变更已落地条件变体与合规门禁（`app/Compliance.php`、`app/Conditions.php`、`app/Context.php`、`app/Variants.php`），但响应侧只有「单条件池 + 兜底池」这一层能力，缺少分组竞争、模板调用体系、分类法与 slug 路由，无法支撑多场景投放与站点级运营。

用户决策：五项能力全部提供，不做功能取舍——「要怎么使用是用户的事，我们只是提供最大化的技术支持」。

## 二、目标

| 编号 | 能力 | 目标 |
| --- | --- | --- |
| A | 响应池默认规则 + 多组条件过滤池 | 一个响应槽内支持多个条件过滤池（组），组间按优先级竞争、组内按权重稳定轮换；全部落空回落到兜底池 |
| B | 广告/审查场景的合规技术支持 | 提供审核友好预览、内容一致性自查、审计流水、开关与限速等工具能力，不内建任何「识别审查方并投喂另一套内容」的伪装逻辑 |
| C | 模板标签调用体系 | 在现有模板中通过 `[[slot:...]]`、`[[asset:...]]`、`[[route:...]]`、`[[term:...]]` 等标签直接调用响应资源，不另造模板语法 |
| D | 类 WordPress 分类功能 | `category` 走树状层级（支持父子），`tag` 走扁平标签，前台按分类/标签归档渲染 |
| E | slug 体系与路由匹配 | `routes` 表把 slug 绑定到 `slot / asset / entry / redirect / html`，命中后按目标类型动态渲染，带保留字与冲突检测 |

## 三、非目标

- 不做 UA/审核员识别的伪装（cloaking），不提供绕过广告平台审核的能力。
- 不改动既有条件 DSL 的字段白名单（仍拒绝 UA 原文、审核员字段、正则）。
- 不引入新的模板引擎；标签在既有 `Shortcodes::render()` 管线内解析。

## 四、影响面

- 迁移：`005_response_pool.sql`（媒体资产 / 镜像 / 响应槽 / 响应 / 流水）、`006_groups_taxonomy_routes.sql`（分组 / 分类法 / slug 路由），均为追加式，不改动历史表结构。
- 应用层：新增 `app/ResponsePool.php`、`app/Taxonomy.php`、`app/Routes.php`，扩展 `app/Shortcodes.php`。
- 控制面：`app/Controllers/Admin.php` 新增动态响应 / 分类标签 / 短链路由三组后台页面与写操作；新增四个视图。
- 入口：`public/index.php` 新增 `/r/{ref}`、`/dl/{ref}`、`/rp/{ref}`（预览）、`/go/{slug}` 及后台路由。
- 回归：`tests/response_test.php`（87 断言）、`tests/admin_test.php`（32 断言）纳入 `scripts/verify.sh`。
*（内容由AI生成，仅供参考）*

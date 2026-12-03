---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_4fe0a61eeefd11f1a20652540072b1e8
    ReservedCode1: Rvh+jkYNVOH4OB1l51j40njxi+CfTawE24uiDspBgmuVk8e8ctIVh3EFMfy2gpFksOW/BWOzU2ynof/aG9UymzzEAcWEtwCoV4soPnI7ISdvAcO0XpfCHRMQgmD5m9yHK6hhWF1SaiTjSMTAQLaw51PvW9rg0KOwFbUYzPLzMai/vUKt/u1R+y6ZLXo=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_4fe0a61eeefd11f1a20652540072b1e8
    ReservedCode2: Rvh+jkYNVOH4OB1l51j40njxi+CfTawE24uiDspBgmuVk8e8ctIVh3EFMfy2gpFksOW/BWOzU2ynof/aG9UymzzEAcWEtwCoV4soPnI7ISdvAcO0XpfCHRMQgmD5m9yHK6hhWF1SaiTjSMTAQLaw51PvW9rg0KOwFbUYzPLzMai/vUKt/u1R+y6ZLXo=
---

# 设计：分身作用域扩展

## 1. 对象模型
`variants` 表已有 `target` 与 `target_ref`，本轮直接启用，不新增表：

| target | target_ref | 对应对象 | 可分字段 |
| --- | --- | --- | --- |
| `entry` | 兼用 `entry_id` | 内容条目 | 集合 `fields` 声明的全部字段 |
| `media` | media_assets.id | 媒体文件 | `alt`、`title`、`filename` |
| `term` | terms.id | 分类 / 标签 | `name`、`slug`、`description`、`seo_title`、`seo_description` |
| `template` | templates.id | 模板 | `tokens`（按 token 名逐个替换） |

`target` 白名单收敛为上述四值，`block` / `field` 保留读兼容、不再新建。

## 2. 解析层
```
Variants::forTarget(siteId, target, targetRef, collectionId=null): array
  -> 取 target 匹配且 deleted_at 为空的变体（entry 走 entry_id）
  -> resolve()：active → priority DESC / created_at ASC → 首个条件命中 → is_fallback → none
  -> 返回 [payload, debugTag]
```
`resolve()` 现有优先级、灵魂条件接管（`effectiveConditions`）、`hit_count` 累加全部复用，不复制逻辑。

## 3. 合并顺序
单次请求内若 enum 多处生效，固定顺序：`entry` → `media` → `term` → `template`，后一级只覆盖自己白名单内的键，不整包替换，避免 entry 分身把 media alt 冲掉。

## 4. 接入点
- `PublicSite::build()`：条目渲染后遍历该条目的 media 字段，逐个 `forTarget('media', assetId)` 后替换 alt / title / filename。
- `/t/{tax}/{slug}` 归档页：渲染前 `forTarget('term', termId)`，覆盖标题、slug 展示与 SEO meta。
- 模板渲染：`tokens` 展开前 `forTarget('template', templateId)`，按 token 名覆盖。
- 三处都受 `GATE` 之后的同一条件上下文控制，机器字段仍被 `Conditions` 拒绝。

## 5. 后台交互
- `views/pages/entry_variants.php` 泛化为 `variants.php`，接受 `target` / `ref` / `title` / `fieldWhitelist`。
- 路由：`GET /admin/s/{site}/entries/{id}/variants` 保持；新增 `GET /admin/s/{site}/variants/{target}/{ref}`。
- 用表单：条件行（字段 / 操作符 / 值）+ 内容行（按白名单生成控件），高级 JSON 折叠保留。
- 媒体库、分类页、模板页每行加「分身 N」按钮，跳对应该对象的独立分身页。

## 6. 校验
- `Variants::create` 增加 target 与 target_ref 归属校验：目标必须属于当前站点，否则 404。
- 字段白名单外的 payload 键直接丢弃并记 `invalid_payload_key` 日志，不抛 500。
- 空 payload 允许（只做条件分组占位），但在后台显示为「不改内容」。
*（内容由AI生成，仅供参考）*

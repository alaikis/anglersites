---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_4eb526c5eefd11f1a20652540072b1e8
    ReservedCode1: 3zcuDCIGYxtIIjMFbVpcNvNIG27R5p8ghIYGQClJQyQcXpbltqj2zMSum8FIul2h+ftYMOVLJpBy/MsyhefkLK7aAz+XCMY9w7KPcXMyq8xU4LwUxSCo/c0CUcMlFlhcmehKVRe3v3MyC7jAypMw/kW8buDemmP22pvtyIj3GAZjP5YROA2K5Jfy9Uk=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_4eb526c5eefd11f1a20652540072b1e8
    ReservedCode2: 3zcuDCIGYxtIIjMFbVpcNvNIG27R5p8ghIYGQClJQyQcXpbltqj2zMSum8FIul2h+ftYMOVLJpBy/MsyhefkLK7aAz+XCMY9w7KPcXMyq8xU4LwUxSCo/c0CUcMlFlhcmehKVRe3v3MyC7jAypMw/kW8buDemmP22pvtyIj3GAZjP5YROA2K5Jfy9Uk=
---

# 提案：分身作用域扩展 —— 表现内容全线可分（media / term / template）

## 背景
条目级分身已经能按条件替换内容字段，控制台也拆出了独立分身页。但用户实测后提出两个硬问题：

1. **只有内容条目能分身**。媒体库的 alt / 标题 / 文件名、分类与标签页的名称 / slug / 描述、模板的文案 token 都属于「用户能看到的表现内容」，却一个都不能分身。
2. **配置入口要求手写 JSON**。虽然条件已改成行式表单，但 payload 与条件的高级入口仍是 `conditions_json` / `payload_json` 文本框，非技术用户填不了。

## 目标
- `variants.target` 从 `entry` 扩到 `entry | media | term | template`（保留既有 `block | field` 兼容），`target_ref` 正式启用为对象 id。
- 三类新对象各有自己的「可分字段白名单」，后台按白名单动态生成表单控件，不需要写 JSON。
- 每个对象详情页给一个「分身 N」按钮，进入该对象的独立分身页，交互与条目分身页一致。
- 解析沿用现有优先级 / 兜底 / 灵魂引用 / 命中计数语义，不新造第二套引擎。

## 非目标
- 不改机器判定、风险分、指纹的合规边界：分身条件仍只能用 `Context::FIELDS` 白名单字段。
- 不做跨站点分身复制。
- 不把动态响应池（responses）合并进 variants，两套体系继续各管一段。

## 影响面
- 迁移：`migrations/012_variant_scope_index.sql`（`(site_id, target, target_ref)` 索引，不改表结构）
- 代码：`app/Variants.php`（forTarget / applyTo / 字段白名单）、`app/Controllers/PublicSite.php`、`app/Controllers/Admin.php`、`public/index.php`
- 视图：`views/pages/entry_variants.php` 泛化为 `views/pages/variants.php`；`views/pages/media.php`、`views/pages/taxonomy.php`、`views/pages/templates.php` 加分身入口
- 测试：新增 `tests/variant_scope_test.php`，纳入 `scripts/verify.sh`

## 风险
- 中等。变体解析被前台三处渲染共用，一处判断错会连带影响条目页；必须先用 `variant_test.php` 全量基线锁住既有 entry 行为。
- 顺序风险：同一请求里 entry 与 media 分身都可能生效，需要固定「先 entry、后 media/term/template」的合并顺序，避免 payload 互相覆盖。
*（内容由AI生成，仅供参考）*

---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_b9076bddef5d11f1961f525400f8a581
    ReservedCode1: umgQCmmurvmiMZYz8iisctitEM6fc5rFJXYpxxxCbizuyr+gIeJLy27SxcJu5/QhQyIpW/OfFvILymsx8CoodZ0rE2VQEkKLtbo3BG60bv+7syAydn8S5U3DsOBGkGDCMp3a2uIdOf0ai6exGNTBfDOTjii8H8bxGqtdDK5RjiXy2OQWglkzzbwJSKs=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_b9076bddef5d11f1961f525400f8a581
    ReservedCode2: umgQCmmurvmiMZYz8iisctitEM6fc5rFJXYpxxxCbizuyr+gIeJLy27SxcJu5/QhQyIpW/OfFvILymsx8CoodZ0rE2VQEkKLtbo3BG60bv+7syAydn8S5U3DsOBGkGDCMp3a2uIdOf0ai6exGNTBfDOTjii8H8bxGqtdDK5RjiXy2OQWglkzzbwJSKs=
---

# 提案：古登堡式块编辑器 + 块级分身

## 背景

上一轮（`2026-12-03-template-tags`）把「模板层」打通了：模板可以有页面骨架，骨架里用 `[[tag:ref]]` 取数，标签可以挂分身。但**内容层**还是老样子——条目正文是 `portableText` 字段里的一段 JSON，后台让用户直接编辑 JSON，普通人根本下不去手；同时正文里只有 `variant-slot` 一种块能挂分身，覆盖面太窄。

用户明确要求：要一个类似 WordPress 古登堡的内容编辑器 + 模板器，封装常用组件，而且**所有组件都要支持分身**。

## 目标

1. 内容用「搭积木」的方式写：左栏选组件、中栏填内容、顺序即页面顺序，不碰 JSON。
2. 每个块有稳定钥匙 `blk_*`，可以作为分身挂载点。
3. 块分身支持两种覆盖：字段级覆盖（改标题/换图）、组件级替换（`type` 换掉整个组件）。
4. 模板器沿用上一轮成果（模板骨架 + 标签器），本次不重复造。
5. 老内容零迁移：没有 `_blocks` 的条目继续走原正文渲染。

## 非目标

- 不做拖拽排序（下一版）、不做复用块（`Reusable Block`）、不做块级模板文件。
- 不做块级独立权限、不做协作编辑。
- 不引入前端框架：仍然是原生 JS，页面由服务端渲染。

## 方案要点

- 新增 `app/Blocks.php`：16 个白名单组件（`hero/heading/paragraph/richtext/image/gallery/video/quote/list/table/cards/cta/faq/notice/divider/html`），负责定义、规范化、存取、渲染、分身应用。
- 存储：`entries.data_json._blocks`、`_blocks_rev`；保存走 `rev` CAS，避免互相覆盖。
- 分身：复用 `Variants::forBlock()`（`target='block'`，`target_ref` = 块 id），payload 用 `Blocks::cleanPayload()` 按目标组件字段白名单清洗，越界键丢弃。
- 前台：`Render::entryBody()` 开头尝试块渲染，成功即返回，失败或为空回落原逻辑。
- 安全：文本 `strip_tags`；富文本 / 自定义 HTML 走 `Render::sanitizeHtml()`；图片只认 `/media/{id}` 与 https。
- 合规：块分身条件沿用 `Conditions`，`MACHINE_FIELDS` 一律拒绝。

## 影响

- 数据库：**无需新表**，复用 `entries.data_json` 与 `variants`。
- 路由：新增 5 条后台路由（块编辑页、保存、分身新建、分身启停、分身删除）。
- 后台：条目编辑页加「页面编辑（块）」入口；文档页加第 11 节。
- 兼容：老内容不受影响；`portableText` 字段保留，作为「结构化正文」的旧通道。

## 验收

- `tests/blocks_test.php` 22 项通过（组件定义、规范化、渲染、payload 清洗）。
- `tests/blocks_render_test.php` 13 项通过（后台页面渲染、组件库、分身列表、CSRF、脚本引用）。
- 前台：有条目块时输出 `blk-doc` 结构并带 `data-blk`；块分身命中后内容被覆盖；暂停后回到原块。
*（内容由AI生成，仅供参考）*

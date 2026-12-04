---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_ba2e33a5ef5d11f1a20652540072b1e8
    ReservedCode1: e2B1pYwACvPZTBx240omed7RDIGGem4aQWdMixDNh5H4hhQ4mSCp+1JJnc8w1kXhpiGYSJQe6XyOgZxWkrLPkrFSzxrVxP4mbL08fiSqGl55+qviEaZudIcC71mbWuIK1jhIUAmovhDrb4u6l4sLqzml1ovEOVou7eCbwhK+koOG20v7+JbJIGLN/mw=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_ba2e33a5ef5d11f1a20652540072b1e8
    ReservedCode2: e2B1pYwACvPZTBx240omed7RDIGGem4aQWdMixDNh5H4hhQ4mSCp+1JJnc8w1kXhpiGYSJQe6XyOgZxWkrLPkrFSzxrVxP4mbL08fiSqGl55+qviEaZudIcC71mbWuIK1jhIUAmovhDrb4u6l4sLqzml1ovEOVou7eCbwhK+koOG20v7+JbJIGLN/mw=
---

# 任务：古登堡式块编辑器 + 块级分身

## 阶段 1：组件库与数据层

- [x] 1.1 新增 `app/Blocks.php`：`VERSION=1`、`MAX_BLOCKS=300`、`MAX_BYTES=240000`
- [x] 1.2 `defs()` 定义 16 个白名单组件（hero/heading/paragraph/richtext/image/gallery/video/quote/list/table/cards/cta/faq/notice/divider/html），每个带 label/group/icon/desc/fields
- [x] 1.3 `catalog()` / `def()` / `grouped()` 供后台组件选择器使用
- [x] 1.4 `newId()` 生成 `blk_xxxxxxxxxxxx` 作为分身钥匙
- [x] 1.5 `normalize()` / `normalizeDocument()`：类型白名单、块数/体积上限、字段按定义清洗、自动补 id、非法块跳过
- [x] 1.6 `cleanFields()`：文本 `strip_tags` + 截断，富文本/HTML 走 `Render::sanitizeHtml()`，URL 走 `safeUrl`，list 支持数组与「一行一条、字段用 | 分隔」
- [x] 1.7 `documentOf()` / `saveDocument()`：读写 `entries.data_json._blocks`，保存用 `rev` CAS
  - 注：存储落在 `data_json` 里，**不新增表**，因此没有新的迁移文件

## 阶段 2：渲染与块分身

- [x] 2.1 `renderDocument()` 遍历块 → `applyVariant()` → `renderBlock()`，输出统一 `blk blk-*` 且带 `data-blk=<id>`
- [x] 2.2 `renderBlock()` 覆盖全部 16 个组件的 HTML 输出，复用 `Str::h` / `Render::inline` / `Render::sanitizeHtml`
- [x] 2.3 `applyVariant()` 复用 `Variants::forBlock()`，命中后把 payload 合并进块 data，支持 `type` 换组件，失败安全回落原块
- [x] 2.4 `Blocks::cleanPayload()`：按目标组件字段白名单清洗 payload，越界键丢弃，空 `type` 不写入
- [x] 2.5 `Render::entryBody()` 优先块渲染，空则回落原正文逻辑
- [x] 2.6 修 `Render::sanitizeHtml()` 闭包缺 `use ($loose)` 导致的 `Undefined variable $loose` 警告

## 阶段 3：后台页面与交互

- [x] 3.1 `views/pages/entry_blocks.php`：组件选择器 + 画布 + 块卡片（上移/下移/折叠/复制/删除）+ 组件分身区
- [x] 3.2 `views/partial/block_field.php`：text/textarea/richtext/html/image/url/number/select/boolean/list 控件
- [x] 3.3 `public/assets/blocks.js`：加块、`<template>` 克隆、`__UID__`/`__REF__` 替换、排序与删除
- [x] 3.4 `public/assets/app.css` 追加块编辑器与前台块样式（含移动端）
- [x] 3.5 条目编辑页加「页面编辑（块）」入口按钮
- [x] 3.6 组件分身表单 action 与路由对齐为 `/blocks/variants/save`

## 阶段 4：控制器与路由

- [x] 4.1 `Admin::entryBlocks()` / `entryBlocksSave()`
- [x] 4.2 `Admin::blockVariantSave()` / `blockVariantToggle()` / `blockVariantDelete()`
- [x] 4.3 `Admin::opLabels()`（条件操作符中文标签）
- [x] 4.4 `public/index.php` 注册 5 条路由并 `require app/Blocks.php`

## 阶段 5：文档与自检

- [x] 5.1 `views/pages/docs.php` 新增「11. 页面编辑（块）」并加入章节导航
- [x] 5.2 `tests/blocks_test.php`：22 项逻辑自检全通过
- [x] 5.3 `tests/blocks_render_test.php`：13 项页面渲染自检全通过
- [ ] 5.4 线上发布后人工确认：块编辑页骨架样式、块分身命中、暂停回原块

## 未纳入本变更（下一版）

- 拖拽排序、复用块（Reusable Block）、组件模板文件化、块级 SEO 字段、旧正文一键转块
*（内容由AI生成，仅供参考）*

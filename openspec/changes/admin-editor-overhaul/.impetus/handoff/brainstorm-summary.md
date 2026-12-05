# Brainstorm Summary：admin-editor-overhaul

> 检查点。change: `admin-editor-overhaul`。阶段：design。

## 已确认决策（均 A）

1. **右栏属性**：块卡保留隐藏输入 + 右栏 JS 双向同步（提交完整、Elementor 式点选编辑）。
2. **画布内分身**：右栏内联配置（增/启停/删，复用现有 variants 端点）+ 命中状态（只读诊断端点），不做真渲染预览。
3. **E 主题**：去写死审计 + 统一 `Templates::active()` 默认回退 + 后台只读"外观/主题"入口；不做多主题管理。

## 方案要点

- A：三栏布局；原生 HTML5 DnD 重排（DOM 顺序=提交顺序，保留 ↑/↓ 兜底）；选中块→右栏同步其字段（写入块卡隐藏输入）；右栏"分身"区复用 `POST /blocks/variants/*` + 只读 `GET /blocks/variants/preview?ref=`。
- B：`GET /collections/new` + `collection_new.php`；列表"新建"跳转；POST 后跳详情。
- D：`partial/empty` 空态、flash 反馈、危险确认统一；响应式/可读性。
- E：审计前台去写死；后台"外观/主题"只读入口。

## 测试

- `blocks_editor_test`（顺序/右栏字段命名/端点复用/预览只读）
- `collections_flow_test`（GET new / 创建后详情 / 列表默认）
- `theme_default_test`（active() 未配置返回 builtin）
- 回归现有。

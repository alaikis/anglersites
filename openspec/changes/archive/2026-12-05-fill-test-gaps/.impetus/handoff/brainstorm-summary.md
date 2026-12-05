# Brainstorm Summary：分身分层体系条件测试面板（前台内嵌）

> 恢复检查点。变更：`fill-test-gaps`（已转向：由"自动化测试基建"重写为本面板）。阶段：design。

## 已确认方向

- **测试含义**：面向用户的可视化条件测试面板——模拟不同条件，预览/诊断"分身分层体系"（整个链路 `Gate → Souls → entry/block/tag/field 变体`）的命中与呈现。非自动化测试基建。
- **变更走向**：把 `fill-test-gaps` 重写为本面板（proposal/design/tasks 已重写），原自动化测试基建不在本变更做。

## 已确认的技术决策

| 决策点 | 选择 |
|---|---|
| 诊断入口 | **前台内嵌诊断面板**（非跳后台） |
| 编辑链接范围 | **仅 post 详情页**能定位条目时给"编辑此条目" |
| 诊断抽屉默认态 | **默认收起**（顶部仅工具条 + 摘要） |
| 底部 banner | **保留**底部"不写入统计"合规提示条，与顶部面板职责不重叠 |

（早期错范围产生的"覆盖率静态清单"决策已作废——自动化测试基建不在本变更。）

## 技术方案要点

- 数据层：扩展 `Preview::diagnose()` 覆盖 `Gate` + `Souls` + `entry/block/tag/field`，每项 `conditional/matched/effective/status` + 逐条件 explain；`ctx` 排除 `is_bot` 等机器判定字段。
- 渲染：新增 `Preview::adminbar()`——顶部固定工具条 + 可展开诊断抽屉；`PublicSite::render()` 在 `Preview::isActive()` 时注入 adminbar（顶）+ banner（底）。
- 条件切换：复用 `presets()`/`urlFor()`，无状态 GET，零新增写端点。
- 安全：仅 owner/admin + 有效 HMAC 签名；无机器判定字段/审核规避入口；全量 `Str::h()` 转义。

## Spec Patch（已回写）

- 新建 capability `soul-test-panel` 的 delta spec：`openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md`（ADDED Requirements：激活边界、注入位置与形态、完整链路诊断、无状态条件切换、post 编辑直达、安全红线）。

## 测试策略

- 新增 `tests/preview_adminbar_test.php`：激活条件、注入位置、摘要转义、预设 URL、分层字段、编辑链接（命中/未命中）、敏感字段不出现；回归后台 preview 面板与 banner。

## 权衡

- 无状态 GET 优先（零写端点/零 CSRF 写面），代价是不做"记住上次条件"。
- 前台渲染时现算 `diagnose()`（只读复算），保证与页面上下文一致。
- 不重写后台 `preview.php`，作为后台入口保留。

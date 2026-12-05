# Impetus Design Handoff

- Change: variant-snapshot-model
- Phase: design
- Mode: compact
- Context hash: 244850e2b8ef6bedeb19af1a3c3dba56e8d198aa6fce3ad22ba8bd2e48b85559

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/variant-snapshot-model/proposal.md

- Source: openspec/changes/variant-snapshot-model/proposal.md
- Lines: 1-36
- SHA256: 20da19f4527578784d9cfcfa8a81ce42c2e2c25010c75716d0a50abf8c880812

```md
# 提案：分身改为「快照式」（受众版本）+ 字段继承 + 内嵌预览

## 背景

现分身是「稀疏差异覆盖」：`payload_json` 只存改动字段，渲染时 `Variants::apply` 合并覆盖（未改字段跟随原文）。对运营者不直观（看不到合成结果、只能填字段）。采用推荐：**快照为主 + 字段继承可选**——用同一套字段组件编辑一份完整副本，保存整份快照，命中时整份复写；个别字段可勾「继承原文」。

## 目标

1. **快照存储（向后兼容）**：`payload_json` 支持 `{"__mode":"snapshot","data":{全字段},"inherit":[字段...]}`；旧格式（纯 `{field:val}`）继续按差异覆盖解释。
2. **入口级快照编辑**：条目变体编辑复用集合字段组件，预填**完整内容**（可基于原文/已有快照），逐字段可勾「继承原文」；保存快照。
3. **渲染复写**：`Variants::apply` 快照→整份替换 `data`（inherit 字段取原文）；`Blocks::applyVariant` 支持块快照（`{"__mode":"snapshot","block":{type,data,style},"inherit":[...]}`）。
4. **内嵌预览**：变体列表/编辑处提供"真实前台预览"入口（iframe `/preview/...`）。

## 非目标

- 不重写整个版本 UI 术语体系（P4 仅做关键文案/标题收敛，完整术语整编后续）。
- 不做块级"用块编辑器整体编辑快照"的完整 UI（本次块快照在渲染/存储层支持，前端编辑沿用现有字段表单）。

## 方案要点

- `payload_json` 快照格式 + `__mode` 判别；旧数据零迁移（apply 兼容）。
- 入口变体创建表单：字段预填原文（或已有快照），提交存完整快照 + inherit。
- apply：snapshot 整份替换；legacy 合并。
- 安全：存前经集合字段校验；体积上限沿用。

## 影响

- `Variants::apply`、`Blocks::applyVariant`、`entry_variants.php`（快照表单 + 预览 + 编辑）、`Admin` 变体保存/更新。
- 无 DB schema 变更（复用 payload_json）。

## 验收

- 新建入口快照变体（预填完整内容、勾继承），命中时整份复写、继承字段取原文。
- 旧差异变体行为不变。
- 块快照变体渲染整块替换。
- 全量测试通过。
```

## openspec/changes/variant-snapshot-model/design.md

- Source: openspec/changes/variant-snapshot-model/design.md
- Lines: 1-41
- SHA256: 47380f90663c0403ca92c117749ffc50cc66578a832a9fac5de129a01317fb49

```md
# 设计：快照式分身（受众版本）

## 总体

`payload_json` 增加快照模式，渲染层按模式复写；入口变体编辑复用集合字段组件做"完整副本 + 字段继承"；块级支持快照渲染。向后兼容旧差异 payload。

## 数据格式（payload_json）

- 旧/差异：`{"title":"...","body":"..."}`（仅改动字段）。
- 快照（entry）：`{"__mode":"snapshot","data":{全字段},"inherit":["field1",...]}`。
- 快照（block）：`{"__mode":"snapshot","block":{"type":..,"data":{..},"style":{..}},"inherit":["field1",...]}`。

## 渲染

- `Variants::apply($entry,$variant)`：
  - `payload['__mode']==='snapshot'`：`$new = payload['data']`；对 `inherit` 中字段 `$new[f]=original[f]`；`entry['data']=$new`。
  - 否则旧逻辑：payload 逐字段覆盖。
- `Blocks::applyVariant($block,...)`：payload `__mode snapshot` 且有 `block`：用 `block` 替换（inherit 字段取原块 data）；否则旧逻辑（字段覆盖 + 可选 type 变更）。

## 入口变体表单（entry_variants.php + Admin 保存）

- 创建/编辑表单：按集合字段渲染控件，`value` 预填"已有快照或原文"；每字段一个 `inherit[<slug>]` 复选框（=用原文）。
- 保存：`data` = 提交字段（完整）；`inherit` = 勾选字段；存 `{"__mode":"snapshot","data":...,"inherit":...}`。挂 `conditions/priority/status/name` 不变。
- 编辑已有变体：若为快照→预填快照；若为旧差异→预填原文+该差异，保存转为快照。
- 预览：列表/编辑处提供 iframe `/preview/{slug}/{entryPath}`（真实前台）。

## 兼容

- 新快照变体 `__mode=snapshot`；旧变体无 `__mode` 按差异合并。回滚安全（读时判别）。

## 测试

- `tests/variant_snapshot_test.php`：
  - snapshot apply：整份替换 + inherit 字段取原文；legacy 差异仍合并。
  - block snapshot apply：整块替换。
  - entry 变体保存：构造快照 payload 结构正确（helper 级）。

## 权衡

- 复用 payload_json（无迁移）；`__mode` 判别兼容旧数据。
- 入口表单"预填完整 + 继承勾选"= 所见即所得的快照编辑，无需新建独立编辑器。
```

## openspec/changes/variant-snapshot-model/tasks.md

- Source: openspec/changes/variant-snapshot-model/tasks.md
- Lines: 1-18
- SHA256: 17086f288faf0363b990d99237ec9f23e5d14eae8c1d4d45808c85ddfc944e72

```md
# 任务：快照式分身

- [ ] **S1 渲染层快照 + 继承**
  - `Variants::apply`：snapshot 整份替换 + inherit 取原文；legacy 合并不变。
  - `Blocks::applyVariant`：block 快照整块替换 + inherit。
  - 验收：`variant_snapshot_test` 断言 snapshot/legacy/block。

- [ ] **S2 入口变体快照表单**
  - `entry_variants.php` 创建表单：字段预填（已有快照或原文）+ 每字段 `inherit[]` 勾选；保存成快照 payload。
  - `Admin` 变体保存改为构造 `{__mode:snapshot,data,inherit}`；新增编辑入口（预填快照）。
  - 验收：新建快照变体 → 命中整份复写；继承字段跟随原文。

- [ ] **S3 预览 + 文案**
  - 变体列表/编辑处提供 iframe `/preview` 预览；关键标题"分身"→"受众版本（分身）"收敛。
  - 验收：预览可打开真实前台。

- [ ] **T 测试与回归**
  - `tests/variant_snapshot_test.php`；回归 variant/entry/preview/blocks 全绿；`php -l`。
```

## openspec/changes/variant-snapshot-model/specs/variant-snapshot/spec.md

- Source: openspec/changes/variant-snapshot-model/specs/variant-snapshot/spec.md
- Lines: 1-37
- SHA256: 4c0484937c843208eae37348e5fe154b2b4c0a40075f5072a423b45b7769ed6a

```md
# variant-snapshot delta spec

## ADDED Requirements

### Requirement: 分身支持快照式内容
系统 SHALL 支持入口分身以「完整内容快照」存储（`payload_json` 快照模式），并可对个别字段标记「继承原文」。旧「差异覆盖」分身 MUST 继续可用（向后兼容）。

#### Scenario: 快照命中整份复写
- **WHEN** 访客命中一个快照式入口分身
- **THEN** 该内容以快照的完整字段呈现
- **AND** 标记继承的字段取主内容原文

#### Scenario: 旧差异分身兼容
- **WHEN** 已有（差异式）分身命中
- **THEN** 仍按「仅覆盖改动字段」生效

### Requirement: 快照编辑复用内容字段
入口分身的创建/编辑 SHALL 复用集合字段组件，预填完整内容（原文或已有快照），并提供逐字段「继承原文」开关。

#### Scenario: 基于原文创建快照
- **WHEN** 基于某内容新建分身并编辑字段
- **THEN** 保存为该内容的完整快照版本
- **AND** 未取消继承的字段仍可跟随原文

### Requirement: 块级快照
块分身 SHALL 支持整块快照替换（块类型+字段+样式），命中时整块以快照呈现。

#### Scenario: 块快照替换
- **WHEN** 块分身以快照模式命中
- **THEN** 该块整块被快照版本替换

### Requirement: 分身预览
分身列表/编辑 SHALL 提供真实前台预览入口。

#### Scenario: 打开预览
- **WHEN** 点击分身预览
- **THEN** 打开该内容的真实前台（预览 iframe）
```


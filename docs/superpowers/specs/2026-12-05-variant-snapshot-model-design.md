---
impetus_change: variant-snapshot-model
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-06-variant-snapshot-model
status: final
---

# 技术设计：快照式分身（受众版本）

> canonical spec = `openspec/changes/variant-snapshot-model/specs/variant-snapshot/spec.md`。

## 意图

把分身从"稀疏差异覆盖"升级为"快照为主 + 字段继承可选"：入口变体以完整内容副本编辑保存，命中整份复写；旧差异变体保持兼容；块级支持快照替换。

## 数据格式（payload_json，复用无迁移）

- 差异（旧）：`{"title":"...","body":"..."}`。
- 快照（entry）：`{"__mode":"snapshot","data":{...},"inherit":[...]}`。
- 快照（block）：`{"__mode":"snapshot","block":{"type":..,"data":{..},"style":..},"inherit":[...]}`。

## 渲染

- `Variants::apply`：`__mode==='snapshot'` → `data = payload.data`，`inherit` 字段取原 entry.data；否则旧合并。
- `Blocks::applyVariant`：payload `__mode snapshot` 含 `block` → 以 block 替换（inherit 字段取原块 data）；否则旧逻辑。

## 入口变体表单（entry_variants.php + Admin）

- 字段控件预填"已有快照或原文"；`inherit[<slug>]` 勾选。
- 保存构造 `{__mode:snapshot,data,inherit}`。
- 新增编辑路由（预填快照/差异）。
- 预览 iframe `/preview/{site}/{entryPath}`。

## 安全/兼容

- 字段经集合校验；payload 体积上限沿用；旧数据零迁移（读时判别）。

## 测试

`tests/variant_snapshot_test.php`：snapshot apply 替换+inherit、legacy 合并、block 替换；回归。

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

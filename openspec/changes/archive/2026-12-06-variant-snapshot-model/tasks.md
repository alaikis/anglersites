# 任务：快照式分身

- [x] **S1 渲染层快照 + 继承**
  - `Variants::apply`：snapshot 整份替换 + inherit 取原文；legacy 合并不变。
  - `Blocks::applyVariant`：block 快照整块替换 + inherit。
  - 验收：`variant_snapshot_test` 断言 snapshot/legacy/block。

- [x] **S2 入口变体快照表单**
  - `entry_variants.php` 创建表单：字段预填（已有快照或原文）+ 每字段 `inherit[]` 勾选；保存成快照 payload。
  - `Admin` 变体保存改为构造 `{__mode:snapshot,data,inherit}`；新增编辑入口（预填快照）。
  - 验收：新建快照变体 → 命中整份复写；继承字段跟随原文。

- [x] **S3 预览 + 文案**
  - 变体列表/编辑处提供 iframe `/preview` 预览；关键标题"分身"→"受众版本（分身）"收敛。
  - 验收：预览可打开真实前台。

- [x] **T 测试与回归**
  - `tests/variant_snapshot_test.php`；回归 variant/entry/preview/blocks 全绿；`php -l`。


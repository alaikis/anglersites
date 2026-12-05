# Brainstorm Summary：shortuuid 主键改造

> 恢复检查点。change: `shortuuid-primary-keys`。阶段：design。

## 已确认

- **存量数据：全量迁移**（脚本把现有 ULID 主键 + 全部外键重映射为 shortuuid）。
- base57（去 `0OIl`）编码 16 字节随机 → ~22 字符；`Str::ulid()` 作兼容别名。
- 生成点 15 文件 38 处切 shortuuid；主键冲突一次重试。
- 迁移用独立 `bin/remap-ids.php`（备份→解析 schema 外键图→`foreign_keys=OFF` 单事务重映射 13 表 PK+FK→`foreign_key_check`→幂等标记），不集成 Migrator（其仅 SQL）。

## 权衡

- 全量迁移最高风险：事务包裹 + `foreign_key_check` + 前置备份 + 可回滚（备份替换）。可重入靠标记文件。
- 对外 id 变短，确认调用方不依赖 ULID 长度。

## 测试

- 生成器单测；迁移演练（临时库副本、行数一致、无悬空 FK、二次执行无变化）；全量回归。

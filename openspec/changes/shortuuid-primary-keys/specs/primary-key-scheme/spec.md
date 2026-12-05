# primary-key-scheme delta spec

## ADDED Requirements

### Requirement: 新实体的主键使用 shortuuid
系统 SHALL 用 shortuuid（base57，去掉易混字符，约 21–23 字符、URL 安全）作为所有实体的主键；`Str::ulid()` MUST 作为兼容别名返回与 shortuuid 相同格式的值。主键列类型 MUST 保持 `TEXT`。

#### Scenario: 创建实体生成 shortuuid 主键
- **WHEN** 新建站点、集合、条目、分身、变体、媒体等任一实体
- **THEN** 其 `id` 为 base57 字符集、长度 21–23、URL 安全
- **AND** 不包含 `0`、`O`、`I`、`l` 等易混字符

#### Scenario: 主键唯一性由约束保证
- **WHEN** 生成主键并写入实体
- **THEN** 主键唯一性由数据库 `TEXT PRIMARY KEY` 约束保证
- **AND** 生成空间约 128-bit，冲突概率可忽略，无需应用层重试

### Requirement: 存量数据全量迁移为 shortuuid
系统 SHALL 提供一次性迁移，把现有全部实体主键从 ULID 重映射为 shortuuid，并同步更新所有引用这些主键的外键列。迁移 MUST 保持各表行数不变，且迁移后 `PRAGMA foreign_key_check` MUST 为空（无悬空外键、无重复主键）。

#### Scenario: 迁移后引用链完整
- **WHEN** 在含存量数据的库上执行迁移
- **THEN** 所有表行数不变
- **AND** 站点→集合→条目→修订/变体、用户→站点等引用关系仍完整
- **AND** `foreign_key_check` 返回空

#### Scenario: 迁移失败回滚
- **WHEN** 迁移过程中任一步失败
- **THEN** 事务回滚，库保持迁移前状态
- **AND** 可用前置备份恢复

### Requirement: 迁移幂等与可重入
迁移 MUST 幂等：已成功迁移的库再次执行时不做任何变更。迁移成功后 MUST 留下标记，进程可据此跳过。

#### Scenario: 重复执行迁移
- **WHEN** 对已迁移完成的库再次运行迁移
- **THEN** 不产生任何数据变化
- **AND** 退出成功并提示已迁移

### Requirement: 迁移过程可备份可回滚
迁移 MUST 在执行前备份数据库；备份 MUST 足以恢复到迁移前状态。

#### Scenario: 迁移前备份存在
- **WHEN** 启动迁移
- **THEN** 先在备份目录生成迁移前数据库副本
- **AND** 迁移失败时可据此恢复

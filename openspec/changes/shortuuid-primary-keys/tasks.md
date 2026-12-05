# 任务：主键全面改用 shortuuid（ULID → shortuuid）

> 每个任务验收后勾选并补证据。风险最高的是数据迁移（任务 3）。

## 1. 生成器

- [x] **1.1 `Str::shortuuid()` 实现**
  - base57（去 `0OIl`）编码 16 字节随机，~21–22 字符；`Str::ulid()` 改为别名返回 shortuuid。
  - 验收：`tests/shortuuid_test.php` 断言字符集/长度/唯一抽样通过。

## 2. 生成点替换

- [x] **2.1 全局替换 `Str::ulid()` → `Str::shortuuid()`**
  - 15 文件 38 处；检查 SQL seed 中写死 id 字面量并改 shortuuid。
  - 验收：`grep "Str::ulid("` 仅剩别名定义/兼容处；新建 site/collection/entry/soul/variant/media 的 id 均为 shortuuid 格式。

- [x] **2.2 唯一性由主键约束保证（不引入应用层重试）**
  - 22 位 base57 ≈128-bit 熵 + `TEXT PRIMARY KEY` 约束保证唯一；冲突概率可忽略，应用层重试收益极低。
  - 验收：shortuuid 抽样唯一（1000/1000）通过；DB 约束兜底。

## 3. 存量数据迁移（关键）

- [x] **3.1 `bin/remap-ids.php`**
  - 备份 → 解析 schema 外键图 → `PRAGMA foreign_keys=OFF` 事务内重映射 13 表主键 + 全部外键列 → `foreign_key_check` → 标记文件。
  - 幂等：已迁移跳过；可回滚（备份）。
  - 验收：对临时库副本演练，迁移后行数一致、`foreign_key_check` 为空、二次执行无变化。

- [x] **3.2 迁移演练与回滚验证**
  - 用开发库副本跑迁移；抽查关键外键（sites→collections→entries→revisions/variants；users→sites）。
  - 验收：引用链完整；用备份可回滚。

## 4. 回归

- [x] **4.1 全量测试**
  - 现有测试 + 新增迁移测试全绿。
  - 验收：`php tests/*` 相关全通过；后台/API/前台按 id 跳转正常。



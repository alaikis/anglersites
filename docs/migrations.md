---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_ffa81a5aef8411f1a20652540072b1e8
    ReservedCode1: PI7w2Wym2iMwTiVUUAZK6FRcg8RPjdmrzZPH6Ap2Ba9sVz79cfH5ubdw9rSNy1s02a5gs6Hz5EzX/qqMxsd1udHFPyFNP9eRVKocV4pIWqRYx+01dskIuoD/plYv6ZaFq55de9E3XrRu3u0MYbFb0qodvPtwqr3vdvODU9zbVGT4CD5kH9YJek8g7YA=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_ffa81a5aef8411f1a20652540072b1e8
    ReservedCode2: PI7w2Wym2iMwTiVUUAZK6FRcg8RPjdmrzZPH6Ap2Ba9sVz79cfH5ubdw9rSNy1s02a5gs6Hz5EzX/qqMxsd1udHFPyFNP9eRVKocV4pIWqRYx+01dskIuoD/plYv6ZaFq55de9E3XrRu3u0MYbFb0qodvPtwqr3vdvODU9zbVGT4CD5kH9YJek8g7YA=
---

# 数据表迁移

库里所有表结构变更都走 `migrations/*.sql`，由 `bin/migrate.php` 按文件名顺序应用，靠 `schema_migrations(version, applied_at)` 记录进度。同一份文件重复跑不会重复执行（幂等）。

## 1. 三个入口，同一套逻辑

| 入口 | 谁触发 | 行为 |
| --- | --- | --- |
| `deploy/remote-post-deploy.sh` | Jenkins 发布（`sites_elstella_net`） | `php bin/migrate.php --if-pending --verify`，**失败即中止发布**（`exit 4`） |
| `app/Update.php` | 后台一键更新安装包 | 覆盖代码后调 `bin/migrate.php`，失败回滚代码备份 |
| `Migrator::autoApply()` | `.env` 里 `AUTO_MIGRATE=true` 时的请求期兜底 | 检测到新迁移自动应用，失败只记日志 |

三处最终都落到 `app/Migrator.php`，不再各写一套。

## 2. 命令行

```bash
php bin/migrate.php                 # 应用全部待应用迁移
php bin/migrate.php --if-pending    # 已是最新就秒退 0（发布脚本用这个）
php bin/migrate.php --status        # 只读状态：已应用 / 待应用 / 缺哪些关键表
php bin/migrate.php --verify        # 迁移后自检 AI 内核 5 张表真实存在
php bin/migrate.php --verify=a,b    # 自定要校验的表
php bin/migrate.php --fresh         # 删库重建（需输入 yes，开发期用）
php bin/migrate.php --quiet         # 只输出错误
```

退出码：

| 码 | 含义 |
| --- | --- |
| 0 | 成功 / 无待应用 |
| 1 | 参数错误或 `--fresh` 取消 |
| 3 | 迁移执行失败 |
| 4 | 迁移后自检缺表 |

## 3. 失败怎么表现

- 单个 SQL 文件包在**一个事务**里执行，出错整份回滚 —— 不会留下"表建了一半"的状态，也不写版本记录；
- 遇到第一个失败**立即停止**，不再继续后面文件；
- 发布链拿到非 0 退出码直接 `exit 4`，Jenkins 构建标红，线上保持"代码已同步、库未升级"的旧状态，等你修好重跑；
- 含 `PRAGMA` / `VACUUM` / `ATTACH` 的文件无法包事务，脚本会打印提示后按顺序直写，写这类文件要自己确认幂等。

`--verify` 会反查 `sqlite_master`，能抓出"迁移报成功但表没建"的假成功（例如文件被 `IF NOT EXISTS` 静默跳过、或误改了表名）。

## 4. 发布链的保障

`deploy/jenkins-deploy.sh` 先整目录备份到 `/www/backup`，再 rsync 同步（排除 `.env` / `data/` / `backups/` / `tests/`）；`deploy/remote-post-deploy.sh` 依次做：迁移 → 权限修正 → PHP 语法检查 → nginx 片段校验 → 本地探活。迁移不过就不往下走。

> 旧写法 `php bin/migrate.php 2>&1 | tail -20` 的坑：管道退出码取的是 `tail` 的，迁移失败会被吞掉、发布照常完成。现在改成先落日志再 `tail`，`rc` 直接取 php 的。

## 5. 加一条迁移

1. 在 `migrations/` 建 `015_xxx.sql`，编号递增、名字写清用途；
2. 语句尽量写 `CREATE TABLE IF NOT EXISTS` / `CREATE INDEX IF NOT EXISTS`，让文件重复执行也安全；
3. 本地 `php bin/migrate.php --verify` 跑一遍；
4. `php tests/migrate_test.php` 过一遍迁移器专项测试；
5. 提交推送，Jenkins 发布时会自动应用。

## 6. 线上查状态

```bash
ansible consumer -m shell -a "cd /www/wwwroot/sites.elstella.net/app && php bin/migrate.php --status"
```

看 `待应用` 是否为空、`缺关键表` 是否有输出。缺表说明线上库结构落后于代码，需要补跑迁移。
*（内容由AI生成，仅供参考）*

---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_228e90f0ee4411f1a20652540072b1e8
    ReservedCode1: MwGWu21RAUD8/BtPJm9KW+WEt0v1n7ZkpVApIVDA1c8rEO/7qTHpBGOBd4AluiD/pBfnz3Vbi2epqp39VZkRbp7pkl1NW3GmsJ+Uv1X03k1tlZdN/b9YivXwtTo7EXr/zyEPCscWCovbSKVIS/U49eJ229t/qIYxvscUmiouoQ/CIUawgyfQBu43hBg=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_228e90f0ee4411f1a20652540072b1e8
    ReservedCode2: MwGWu21RAUD8/BtPJm9KW+WEt0v1n7ZkpVApIVDA1c8rEO/7qTHpBGOBd4AluiD/pBfnz3Vbi2epqp39VZkRbp7pkl1NW3GmsJ+Uv1X03k1tlZdN/b9YivXwtTo7EXr/zyEPCscWCovbSKVIS/U49eJ229t/qIYxvscUmiouoQ/CIUawgyfQBu43hBg=
---

# 交付说明：内容条目独立编辑页（entry-edit-page）

- 变更编号：`entry-edit-page`
- 变更类型：story
- 分支：`main`（开发分支 `ai/alex/entry-edit-page` 已合并回 main）
- 阶段状态：Impetus full 流程已全部完成（open → design → build → verify → archive）
- 归档位置：`openspec/changes/archive/2026-12-02-entry-edit-page/`
- 主 spec：`openspec/specs/entry-edit-page/spec.md`
- 交付日期：2026-12-02

## 一、需求来源

原先条目新建/编辑只有抽屉（drawer）模式，Controller 四个入口全部 `partial => true`，直接访问地址只会返回裸 HTML 片段，缺少稳定的整页编辑形态。

本次改造目标：**独立整页为主，片段请求为降级**。

## 二、实现内容

### 1. 新增独立编辑页

`views/pages/entry_edit.php`

- 页面头：返回列表、标题、所属集合说明
- 左栏 `.edit-main`：渲染 `partial/entry_form`
- 右栏 `.edit-side`：状态、首页标记、条目 ID、修订号、创建/更新时间、字段结构编辑

### 2. 表单片段双形态复用

`views/partial/entry_form.php`

- `$form_id`：整页为 `entry-form`，抽屉为 `drawer-form`
- `$inline_meta`：整页不重复内联元信息卡片，抽屉保留
- 片段保存栏新增「打开完整编辑页」入口

### 3. 请求分流

`app/Controllers/Admin.php`

- `wantsPartial()`：识别 `X-Partial: 1`、`?partial=1`、`_partial`
- `entryFormData()` / `renderEntryEdit()`：统一取数并决定渲染整页或片段
- `entryNew` / `entryEdit`：默认整页
- `entryStore` / `entryUpdate`：保存成功 303 跳转 `/admin/s/{site}/entries/{id}`；修订冲突 409 按渲染模式回显
- `ctx()` 注入 `flash`，读取 `ok` / `err` query，修复保存后提示条缺失（同时修正 `domainAdd()` 异常分支的 flash 结构）

### 4. 列表页入口调整

`views/pages/entries.php`

- 主按钮「新建内容」→ 整页
- 保留「快速新建」抽屉入口（`&partial=1`）
- 列表标题链接 → 整页编辑地址
- 操作列新增「预览」按钮（抽屉 + `?partial=1`）

### 5. 样式

`public/assets/app.css`

- `.entry-edit` 两栏布局、右栏 sticky、保存栏增强
- 1100px 以下回退单栏

## 三、测试证据

| 用例集 | 结果 |
| --- | --- |
| 专项 `tests/entry_page_test.php` | PASS 49 / FAIL 0 |
| 基线 `tests/e2e.php` | PASS 156 / FAIL 0 |
| P1 | PASS 50 / FAIL 0 |
| P2 | PASS 41 / FAIL 0 |
| P3 | PASS 39 / FAIL 0 |
| P4 | PASS 121 / FAIL 0 |
| `scripts/verify.sh` 全量 | VERIFY PASSED |

专项覆盖：列表入口形态、新建默认整页、`X-Partial: 1` 与 `?partial=1` 片段、保存后 303、编辑页整页/片段、更新回显、409 冲突、匿名访问拦截。

## 四、验证阶段发现并修复的问题

### 1. CDN 长缓存导致发版不生效

`/assets/app.css` 公网命中 Cloudflare 旧缓存（9819 字节、不含 `.entry-edit`），远端文件为 20225 字节。

修复：新增 `Str::asset()`，以 `filemtime` 追加 `?v=` 版本号，模板与控制器统一改用；提交 `8acce1b`。修复后公网 CSS 返回 20225 字节、含 9 处 `entry-edit`、`cf-cache-status: MISS`。

### 2. 远端 lint 误报与公网探活恒为 000

- 远端 `php -l` 在 xdebug/opcache 下 rc=139 假失败 → 改为 `php -d opcache.enable_cli=0 -d xdebug.mode=off -l`
- Jenkins 主机到公网 443 出站被阻断 → 公网探活改在目标机执行

提交 `f78734f`。

### 3. Windows 下备份快照为空导致 verify 阻塞

`bin/backup.php` 用 `VACUUM INTO` 生成临时快照后，Windows 下残留热日志（512 字节、hot journal），再次打开时回滚成 0 表，校验报 `quick_check=ok，table=0`。

修复：快照策略改为「VACUUM INTO ×2 + 失败后 `wal_checkpoint(TRUNCATE)` + 物理复制兜底」，每轮校验 `quick_check` 与表数量，清理 `.sqlite` / `-journal` / `-wal` / `-shm` 残留。提交 `a6240c2`。

修复后 `scripts/verify.sh` 连续两次 `VERIFY PASSED`，`backups` 目录无 `.snapshot-*` 残留。

## 五、发布与线上验证

- Jenkins Job：`sites_elstella_net`（部署主机 `deploy.laker.dev`）
- 发布脚本：`deploy/jenkins-deploy.sh`、`deploy/remote-post-deploy.sh`
- 线上目录：`/www/wwwroot/sites.elstella.net/app`，线上库 `app/data/app.sqlite`
- 保护策略：不覆盖线上 `.env`、`data/`、`backups/`；发布后执行迁移、权限修正、语法检查、`nginx -t`、探活

构建 #4（最新 main）结果：SUCCESS

```
[remote] 语法错误数=0
nginx: configuration file ... test is successful
本地探活: / 200, /login 200, /register 200, /healthz 200, /assets/app.css 200
公网探活: 以上五项全部 200
```

线上一致性核对：

- `bin/backup.php` 线上 md5 `4b0a40e08bd492eb10f81049a644c7f9`，与本地一致
- 线上备份冒烟：`{"ok":true,"bytes":253952,"duration_ms":10}`，快照大小正常

## 六、提交记录

| 提交 | 说明 |
| --- | --- |
| `61b97c3` | 上一轮内容编辑器升级（块编辑/模板管理/MCP），本次改造基座 |
| `8acce1b` | 静态资源 URL 带文件版本号，绕过 CDN 长缓存 |
| `f78734f` | 远端 lint 关闭 xdebug/opcache，公网探活改在目标机执行 |
| `a6240c2` | 备份快照失败时回退 checkpoint + 物理复制 |
| `ad3ad68` | 归档 entry-edit-page 并同步主 spec |

## 七、遗留建议

1. `bin/backup.php` 的 Windows 快照策略属平台兜底，Linux 生产环境仍走 `VACUUM INTO` 一次成功路径，无额外开销。
2. 抽屉模式保留为快速预览与快速新建，若后续发现表单字段继续膨胀，建议直接下线抽屉入口，统一整页。
3. 演示站发布依赖 Jenkins 出站代理完成公网探活，Jenkins 主机 443 出站策略如需放开，可简化探活逻辑。
*（内容由AI生成，仅供参考）*

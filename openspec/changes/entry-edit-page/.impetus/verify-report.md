# 验证报告 · entry-edit-page

- change：`entry-edit-page`
- 分支/提交：`main` @ `a05a0db`（功能提交 `01da9c0`，基线 `61b97c3`）
- base_ref：`dac45e47fb3934be90cda16c9c5ea1f95e3ffe3a`
- 验证时间：2026-12-02
- 验证强度：`full`

## 一、变更范围

| 类型 | 文件 | 说明 |
| --- | --- | --- |
| 新增 | `views/pages/entry_edit.php` | 独立编辑页整页骨架（左表单 / 右侧元信息栏） |
| 修改 | `views/partial/entry_form.php` | 表单支持整页/片段双模式，片段模式提供「打开完整编辑页」入口 |
| 修改 | `views/pages/entries.php` | 主入口走整页，抽屉降级为「快速新建 / 预览」 |
| 修改 | `app/Controllers/Admin.php` | 新增 `wantsPartial()`、`entryFormData()`、`renderEntryEdit()`；保存后 303 回编辑页；冲突 409 分流；`ctx()` 注入 flash |
| 修改 | `public/assets/app.css` | `.entry-edit` 两栏布局、右侧 sticky、1100px 单栏回退 |
| 新增 | `tests/entry_page_test.php` | 专项测试 49 项 |
| 新增 | `scripts/verify.sh`、`.impetus.yaml`（项目级） | 可执行的 build/verify 命令 |
| 文档 | plan / design doc / openspec artifacts | 规格、设计与计划 |

代码量：19 files changed, 1240 insertions(+), 45 deletions(-)（相对 `61b97c3`）。

## 二、需求覆盖

| Requirement | Scenario | 覆盖测试 | 结果 |
| --- | --- | --- | --- |
| 条目整页编辑 | 访问 `/entries/new` 返回完整整页 | 新建默认整页 200、带后台外壳、表单 id=`entry-form` | PASS |
| 条目整页编辑 | 访问 `/entries/{id}` 返回完整整页 | 编辑页 200、带外壳、右侧元信息 | PASS |
| 片段降级 | `X-Partial: 1` 返回片段 | 片段 200、不带外壳、表单 id=`drawer-form` | PASS |
| 片段降级 | `?partial=1` 返回片段 | `?partial=1` 也返回片段 | PASS |
| 保存流转 | 保存成功 303 到编辑页 | 新建 POST 303、跳转为编辑页、取到条目 ID | PASS |
| 冲突处理 | 409 冲突按渲染模式回显 | 整页 409 整页错误、片段 409 片段错误 | PASS |
| 访问控制 | 匿名访问整页与片段被拦 | 匿名访问片段被拦、不泄露表单 | PASS |

## 三、测试证据

| 套件 | 内容 | 结果 |
| --- | --- | --- |
| `tests/entry_page_test.php` | 独立编辑页专项（9 组） | PASS: 49 FAIL: 0 |
| `tests/e2e.php` | 基线端到端（14 组，含 API/媒体/域名/前台/埋点/审计/scope/会话/SaaS 探测/备份） | PASS: 156 FAIL: 0 |
| P1 专项 | 组织与权限 | PASS: 50 FAIL: 0 |
| P2 专项 | 条目与发布 | PASS: 41 FAIL: 0 |
| P3 专项 | 媒体与存储 | PASS: 39 FAIL: 0 |
| P4 专项 | 模板与字段结构 | PASS: 121 FAIL: 0 |
| PHP 语法检查 | `app/ views/ public/ bin/ tests/` 全量 `php -l` | 无 parse error |
| `scripts/verify.sh` | 一键复跑（lint + migrate + 专项 + e2e） | `VERIFY PASSED`（rc=0） |

复跑命令：`bash scripts/verify.sh 8100`

## 四、验证中发现并修复的问题

1. 保存后无成功提示条：`Admin::go()` 用 query 传 `ok`，但 `Admin::ctx()` 未注入 flash。已在 `ctx()` 读取 `ok`/`err` 并注入 `$c['flash']`。
2. 测试脚本取条目 ID 正则过窄，把大写 ID 截断为数字。已改为 `#/admin/s/[^/]+/entries/([A-Za-z0-9]{6,})#`。
3. P2/P3/P4 专项脚本默认库路径为 `temp/e2e/data/app.sqlite`，与实际运行库不一致；已统一为 `data/app.sqlite` 并执行 `php bin/migrate.php` 补 `templates` 表。
4. `scripts/verify.sh` 初版把 PHP startup 扩展警告误判为语法错误；已改为只匹配 `parse error|errors parsing`。

## 五、风险与遗留

| 项 | 说明 | 处置 |
| --- | --- | --- |
| 抽屉入口仍保留 | 列表页保留「快速新建 / 预览」抽屉，行为为片段模式 | 设计内保留，主路径已切换整页 |
| 外部样式兼容 | 两栏布局在 <1100px 回退单栏 | 已在 CSS 处理，未做多浏览器矩阵测试 |
| 演示站发布 | `sites.elstella.net` 尚未发布本次变更 | 待分支处理后走 Jenkins 发布并探活 |

## 六、结论

功能实现与规格一致，专项与基线测试全绿，无阻塞缺陷。**建议 verify_result = pass**，进入分支处理与归档。

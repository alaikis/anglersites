---
impetus_change: entry-edit-page
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-02-entry-edit-page
status: final
---

# 内容编辑独立页 Design Doc

日期：2026-12-02
Change：`entry-edit-page`（full workflow）
需求权威来源：`openspec/changes/entry-edit-page/`

## 1. 背景与问题

后台内容新建/编辑只有抽屉一种形态。`views/pages/entries.php` 的「新建内容」与条目标题都带 `data-drawer`，`public/assets/admin.js` 拦截后 fetch 片段填入 `#drawer`。

三个实际后果：

1. 抽屉内要同时容纳区块编辑器、富文本、字段结构编辑器、版本信息，小屏滚动区互相干扰，保存栏容易错位。
2. 保存后统一回列表，编辑者要再点一次才能继续改。
3. 编辑地址只有片段，刷新即散架，无法分享。

## 2. 目标

- 新建/编辑默认走独立整页，URL 可直达、可刷新、可分享。
- 抽屉降级为快速预览，保留但不承担重活。
- 保存后回到编辑页。

非目标见 proposal.md。

## 3. 架构方案

### 3.1 渲染分流（控制器内，不加路由）

```php
$partial = Req::header('X-Partial') === '1' || Req::query('partial') === '1';
```

`entryNew` / `entryEdit` 共用一段数据准备工作，然后：

- `$partial === true` → `Views::render('partial/entry_form', $data + ['partial' => true, 'form_id' => 'drawer-form'])`
- 否则 → `Views::admin('entry_edit', $data + ['partial' => false, 'form_id' => 'entry-form'], $c, $title)`

路由表不动（`public/index.php` 已有 GET/POST 两对路由），避免双地址。

### 3.2 视图分层

```
views/pages/entry_edit.php      ← 新增，页面级：page-head / 错误块 / .entry-edit-grid
  ├─ partial/entry_form.php     ← 表单主体（共用）
  └─ 右栏
     ├─ partial/field_editor.php ← 字段结构（整页模式专用位置）
     └─ 版本信息卡片            ← 条目 ID / 创建 / 更新 / rev
views/partial/entry_form.php    ← 片段模式：内联字段结构 + 版本信息 + .save-bar
```

`entry_form.php` 新增入参 `$form_id`（默认 `entry-form`）与既有 `$partial`：

- `$partial` 真：底部 `.save-bar`，附「打开完整编辑页」链接，内联字段结构/版本信息。
- `$partial` 假：底部操作行（保存草稿 / 保存并发布 / 返回列表），字段结构与版本信息交给右栏。

### 3.3 数据流

创建：

```
GET  /entries/new?collection=x  → entryNew  → 空 values + form_id=entry-form
POST /entries/new?collection=x  → entryStore
    ├─ 成功 → 303 /entries/{newId}?ok=...
    └─ 失败 → 409（整页或片段，按 X-Partial）
```

更新：

```
GET  /entries/{id}              → entryEdit → values + rev + is_home + types
POST /entries/{id}              → entryUpdate
    ├─ 成功 → 303 /entries/{id}?ok=...
    └─ 失败 → 409 同上
```

发布/下线/设首页维持 POST → 303 → 列表（轻操作回列表更合理）。

### 3.4 列表页

- 「新建内容」：`href` 保持，去掉 `data-drawer` / `data-title`。
- 条目标题：保持 `href`，去掉 `data-drawer`。
- 新增「预览」按钮：`href` 同条目地址 + `data-drawer` + `data-title`，抽屉内是带 `.save-bar` 的片段形态（可直接小改），并提供跳整页链接。

## 4. 风险与缓解

| 风险 | 缓解 |
|---|---|
| `admin_shell` 的保存按钮写死 `form="drawer-form"` | 片段模式 `$form_id` 固定为 `drawer-form`；整页模式不显示抽屉保存栏 |
| 整页漏传 `types` 导致字段结构空 | 两个入口统一传 `$data['types'] = Collections::FIELD_TYPES` |
| 旧书签/内部链接以为返回片段 | 只有抽屉 fetch 会带 `X-Partial: 1`，其余全部整页；行为更稳 |
| CSS 缺失导致右栏塌陷 | `.entry-edit-grid` 用 `grid-template-columns: minmax(0,1fr) 320px`，窄屏媒体查询降为单列 |

## 5. 测试策略

- `tests/entry_page_test.php`（新增，PHP 原生，起 `php -S 127.0.0.1:8099 -t public public/index.php`，用 `stream_context` 发请求）：
  1. 整页 GET 条目：含 `DOCTYPE` + `id="entry-form"`，不含 `id="drawer-form"`。
  2. 片段 GET 条目（`X-Partial: 1`）：含 `id="drawer-form"`，不含 `DOCTYPE`。
  3. 新建页整页 / 片段两条。
  4. 匿名 GET 条目：302/303 到登录页。
  5. 列表页：主链接无 `data-drawer`，存在预览入口。
  6. 提交缺必填字段：409 且整页。
- 回归：`php tests/e2e.php` 全量通过（此前 156 断言）。

## 6. 上线与回滚

- Jenkins job `sites_elstella_net` 从 `main` 拉取，同步到 `/www/wwwroot/sites.elstella.net/app/`，排除 `.env` / `data/` / `backups/`。
- 构建前整目录备份 `tgz`；构建后 `php bin/migrate.php`、权限修正、`php -l` 全量、`nginx -t`、HTTP 探活。
- 回滚：还原最近备份目录内容 + 保留线上 `data/`。

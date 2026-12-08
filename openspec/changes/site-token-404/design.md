# Design: site-token-404

## 现状

| 层 | 位置 | 行为 |
|---|---|---|
| 路由 | `public/index.php:195-196` | `POST /admin/s/{site}/settings/tokens` → `Admin::tokenCreate`；`POST /admin/s/{site}/settings/tokens/{id}/revoke` → `Admin::tokenRevoke` |
| 控制器 | `app/Controllers/Admin.php:1279-1302` | `tokenCreate` 调 `Auth::createPat` 后 302 到 `/admin/s/{slug}/settings?token=...`；`tokenRevoke` 删 `api_tokens` 行后 302 到 `/admin/s/{slug}/settings` |
| 视图 | `views/pages/settings.php:320,332` | 吊销表单 `action="<?= $base ?>/tokens/{id}/revoke"`；创建表单 `action="<?= $base ?>/tokens"`（**缺 `settings` 段**） |

`$base = '/admin/s/' . $site['slug']`（`settings.php:4`）。

## 根因

视图层两处 action 字符串漏写 `settings` 段，POST 落到未注册的 `/admin/s/{slug}/tokens` 与 `/admin/s/{slug}/tokens/{id}/revoke`，Router 兜底 404。

## 方案

最小修复：仅改 `views/pages/settings.php` 两处 action：

```php
// :320（吊销）
action="<?= Str::h($base) ?>/tokens/<?= Str::h((string) $t['id']) ?>/revoke"
// 改为
action="<?= Str::h($base) ?>/settings/tokens/<?= Str::h((string) $t['id']) ?>/revoke"

// :332（创建）
action="<?= Str::h($base) ?>/tokens"
// 改为
action="<?= Str::h($base) ?>/settings/tokens"
```

不动路由、控制器、权限模型。PRG 流保持：表单 POST → 控制器写库 + `self::go(...)` 302 → 用户刷新不重复提交。

## 数据流

```
用户点击「创建令牌」
  → POST /admin/s/{slug}/settings/tokens（含 name, scopes[], _csrf）
  → Admin::tokenCreate
      → Auth::assertCsrf
      → ctx() 解析站点 + 访问控制
      → Auth::createPat(user_id, site_id, name, scopes) → 生成 ac_pat_xxx，哈希入库
      → 302 /admin/s/{slug}/settings?token=ac_pat_xxx
  → settings.php 渲染：新令牌明文卡片（仅一次）+ 列表（前缀 + scopes + 最近使用）
```

吊销流程同构，删 `api_tokens` 行后 302 回 settings，提示「令牌已吊销」。

## 验证

- 手工：设置页创建 → 看到新令牌卡片；吊销 → 列表移除
- 回归：`php -l views/pages/settings.php`；`scripts/verify.sh` 跑全站后台冒烟
- 断言：`/admin/s/{slug}/tokens` 仍 404（未注册路径），`/admin/s/{slug}/settings/tokens` POST 200/302

## 风险

- 低。改动仅两行字符串，无数据迁移，无 API 变更
- `Admin::tokenRevoke` 走 `ctx()` 访问控制闸（`guardAccess`），与现有后台一致；403 拒绝时渲染「访问受限」页，行为不变

---
impetus_change: site-token-404
role: technical-design
canonical_spec: openspec
---

# 设计文档：site-token-404

## 背景

渔夫建站（angaler-sites）后台「设置 → API 令牌」页的「创建令牌」与「吊销令牌」表单提交后报 404。

## 根因

视图层 `views/pages/settings.php` 两处表单 action 字符串漏写 `settings` 段：

| 表单 | 现状 action | 路由注册 | 实际落点 |
|---|---|---|---|
| 创建令牌（:332） | `POST $base}/tokens` | `POST /admin/s/{site}/settings/tokens` | 404（未注册路径） |
| 吊销令牌（:320） | `POST $base}/tokens/{id}/revoke` | `POST /admin/s/{site}/settings/tokens/{id}/revoke` | 404（未注册路径） |

`$base = '/admin/s/' . $site['slug']`（`settings.php:4`）。POST 落到 Router 兜底，渲染 404 页面。

## 方案

最小修复：仅改 `views/pages/settings.php` 两处 action，补 `settings` 段：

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

**不动**：
- 路由（`public/index.php:195-196` 已是正确路径）
- 控制器（`Admin::tokenCreate` / `Admin::tokenRevoke` 行为正确）
- 权限模型（`Scope::ALL` 已含 `site:write`；模板修改本就可用）
- MCP 鉴权（PAT Bearer + HTTP Basic 现状保留）
- 数据迁移（无 API 变更、无 schema 变更）

## 数据流

```
创建令牌：
  用户点击「创建令牌」
  → POST /admin/s/{slug}/settings/tokens（name, scopes[], _csrf）
  → Admin::tokenCreate
      → Auth::assertCsrf
      → ctx() 解析站点 + Access::guardSite（访问控制闸）
      → Auth::createPat(user_id, site_id, name, scopes)
          → 生成 ac_pat_xxx，sha256 哈希入 api_tokens
      → self::go(slug, '/settings', '') → 302 /admin/s/{slug}/settings?token=ac_pat_xxx
  → settings.php 渲染：新令牌明文卡片（仅一次，:297-303）+ 列表

吊销令牌：
  用户点击「吊销」
  → POST /admin/s/{slug}/settings/tokens/{id}/revoke（_csrf）
  → Admin::tokenRevoke
      → Auth::assertCsrf
      → ctx()
      → DELETE FROM api_tokens WHERE id=? AND site_id=?
      → Audit::log('token.revoke', ...)
      → self::go(slug, '/settings', '令牌已吊销') → 302
  → settings.php 渲染：列表移除该令牌 + 提示
```

## 边界条件

- `Access::guardSite` 拒绝（登录区域/IP/时段不匹配）：渲染「访问受限」403 页，与全站后台一致
- `Auth::createPat` 站点成员校验（`Membership::assert`）失败：抛 403
- 新令牌明文只在 `?token=` 302 跳转后第一次渲染；刷新 settings 不再显示（`newToken` 取自 query，:1091）

## 测试策略

| 层 | 动作 | 预期 |
|---|---|---|
| 静态 | `php -l views/pages/settings.php` | 通过 |
| 手工 | 设置页 → API 令牌 tab → 创建令牌 | 302 回 settings，新令牌卡片可见 |
| 手工 | 设置页 → API 令牌 tab → 吊销某令牌 | 302 回 settings，列表移除，提示「令牌已吊销」 |
| 路由 | 直接 POST `/admin/s/{slug}/tokens` | 仍 404（未注册路径，无回退） |
| 回归 | 全站其它后台表单（entries/media/templates 等） | 不受影响（改动仅 settings.php 两处字符串） |

## 风险

低。改动两行字符串，无数据迁移，无 API 变更。`Admin::tokenRevoke` 与 `Admin::tokenCreate` 均走 `ctx()` 访问控制闸，403 拒绝行为不变。

## 非目标

- 不调整 PAT scope 模型
- 不扩展 MCP 鉴权（如需增强另开变更）
- 不做前端 JS 化（保留 PRG 表单流）

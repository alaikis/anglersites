# Tasks: site-token-404

- [x] 修正 `views/pages/settings.php:332` 创建令牌表单 action：`$base}/tokens` → `$base}/settings/tokens`
- [x] 修正 `views/pages/settings.php:320` 吊销令牌表单 action：`$base}/tokens/{id}/revoke` → `$base}/settings/tokens/{id}/revoke`
- [x] `php -l views/pages/settings.php` 通过
- [ ] 手工回归：设置页 → API 令牌 tab → 创建令牌 302 回 settings + 新令牌卡片可见；吊销 302 回 settings + 列表移除
- [ ] 确认 `/admin/s/{slug}/tokens` 未注册路径仍 404（无路由回退）
- [ ] 提交（branch `ai/<user>/site-token-404`，commit `fix(settings): 修正 API 令牌表单 action 路径，修复创建/吊销 404`）

# Brainstorm Summary — i18n-multilingual（恢复检查点）

已确认方案（用户 4 项 Open Questions 全取推荐项）：
- 路由：**前缀 + query 双支持**（前缀对外 SEO，query 切换/回退）
- 默认语言：`languages.is_default` 覆盖 `sites.locale`
- 条目唯一性：`(site,collection,slug,locale)` 唯一 + 建版自动去重
- 面板入口：侧边栏「系统」组加「多语言」一项

技术路径：复用 `entries.locale`（001_init.sql:102）；新 `018_languages.sql`；`Context::language()` 加 cookie 优先（仿 `bucket()`）+ 首访/`?lang` 写 cookie；新 `app/I18n.php`（解析/取版本/前缀/hreflang）；`index.php` 前台分支消费前缀/`?lang`；`Render::seo` 出 hreflang；`Admin`/`views` 语言管理。零变化回归门禁：所有新分支以「已注册多语言或条目有 locale 版本」为开关。

合规：机器判定字段不参与语言分流；无 cookie 且无 Accept-Language 的爬虫与真实用户同默认内容（非 cloaking）。

测试：tests/i18n_test.php（解析优先级/记住选择/自动默认/非cloaking/前缀路由/hreflang/旧站点零变化）+ `php -l` + `scripts/verify.sh 8100`。

Spec Patches：delta spec 已补齐 6 条需求场景（cookie 记住、内容取版本、前缀路由、hreflang、反 cloaking、面板权限）。

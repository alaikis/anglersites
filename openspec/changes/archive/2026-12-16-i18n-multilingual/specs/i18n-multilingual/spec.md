## ADDED Requirements

### Requirement: Visitor Language Preference (Cookie)

站点 SHALL 支持访客语言偏好：以 cookie `lang_pref`（白名单 `^[a-z]{2,3}(-[a-z]{2,8})?$`）为最高优先级，其次 `Accept-Language` 首选语言标签，最后站点默认语言（`languages.is_default` 覆盖 `sites.locale`）。首次无选择时写入 cookie（`SameSite=Lax`、`httponly`、`secure` 跟随 `APP_URL`、一年）。手动切换 SHALL 通过服务端 `?lang=<tag>` 写 cookie 后 303 回原页，不依赖前端 JS。

#### Scenario: 记住手动选择
- **WHEN** 访客访问 `?lang=ja`
- **THEN** 服务端写入 `lang_pref=ja` cookie 并 303 回当前页；此后携带该 cookie 的请求渲染日文

#### Scenario: 无 cookie 时按浏览器语言默认
- **WHEN** 新访客无 `lang_pref` cookie，`Accept-Language: ja-JP`
- **THEN** 渲染日文版本，且首访写入 `lang_pref=ja`

#### Scenario: 非法语言回落
- **WHEN** cookie 或 `?lang` 值不在白名单
- **THEN** 忽略该值，按 `Accept-Language` / 站点默认回落，不写 cookie

### Requirement: Per-Language Content Resolution

站点 SHALL 支持条目按语言多版本：同一 `(site_id, collection_id, slug)` 下可存在不同 `locale` 的条目版本（唯一性约束，含 `locale=NULL` 的默认版）。渲染时 SHALL 按解析语言取对应版本；该语言无版本时回落站点默认版本；再无版本时回落该 slug 唯一版本。未启用多语言的站点 SHALL 行为完全不变。

#### Scenario: 命中语言版本
- **WHEN** 解析语言为 `ja`，存在 `locale='ja'` 的条目版本
- **THEN** 渲染该日文版

#### Scenario: 缺失回落默认
- **WHEN** 解析语言为 `ru`，无 `locale='ru'` 版本，但有默认版（`locale IS NULL`）
- **THEN** 渲染默认版

### Requirement: Language Route Prefix

前台 SHALL 支持 `/{lang}/…` 语言前缀路由与 `?lang=<tag>` 双形态。前缀仅在「该 tag 属于该站点已注册语言 且 剩余路径可解析」时消费，否则回退既有路由；保留路径（`/r/`、`/go/`、`/preview/`、`/_e` 等）优先不消费。

#### Scenario: 语言前缀命中
- **WHEN** 站点注册 `ja`，访问 `/ja/p/about`
- **THEN** 以 `ja` 渲染 `about` 页面（剩余路径 `/p/about`）

#### Scenario: 未知前缀回退
- **WHEN** 访问 `/xx/p/about`，`xx` 非该站点注册语言
- **THEN** 按原路由处理（`xx` 不当语言前缀）

### Requirement: Hreflang SEO

页面在存在 ≥2 个语言版本时 SHALL 输出 `rel=alternate` `hreflang` 链接（各语言版本 + `x-default`）；仅 1 个语言版本时 SHALL NOT 输出。

#### Scenario: 多语言输出 hreflang
- **WHEN** 该 slug 有 `ja` 与 `en` 两版
- **THEN** `<head>` 输出两条 `rel=alternate`（`hreflang=ja`、`hreflang=en`）及 `x-default`

#### Scenario: 单语言不输出
- **WHEN** 该 slug 仅有 1 个语言版本
- **THEN** 不输出 `hreflang`

### Requirement: Anti-Cloaking Consistency

语言分流 SHALL NOT 使用机器判定字段（`is_bot`/`risk_score` 等）。爬虫与真实用户访问同一 URL、且都无 `lang_pref` cookie 时 SHALL 得到相同的「默认语言」内容；差异仅来自 `Accept-Language` 与 cookie，且爬虫场景下不写 cookie 亦不影响其所得内容。

#### Scenario: 爬虫与用户一致
- **WHEN** 爬虫（无 cookie、无 `Accept-Language`）与真实用户（无 cookie、无 `Accept-Language`）访问同一 URL
- **THEN** 二者均渲染站点默认语言内容，且互不影响

### Requirement: Language Management Panel

后台「系统」组 SHALL 提供「多语言」入口：增删站点语言（`languages` 表）、设默认语言、按语言编辑条目版本。操作 SHALL 受 CSRF 与 owner/admin 权限约束，并写审计日志。

#### Scenario: 增删语言
- **WHEN** owner 在「多语言」页新增 `ja`
- **THEN** `languages` 表插入 `(site_id, 'ja')` 行，站点前台即可出现 `/ja/` 语言路由

#### Scenario: 权限约束
- **WHEN** 非 owner/admin 成员访问语言管理
- **THEN** 拒绝（403），不执行增删

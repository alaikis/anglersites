# 后台访问控制 + 前台分身可视化测试面板（交付说明）

- 日期：2026-12-05
- 提交：`efb6ba5 feat(access): 后台访问控制与前台分身可视化测试面板`
- 演示站：https://sites.elstella.net（Jenkins job `sites_elstella_net` 自动发布）

## 一、交付范围

| 模块 | 入口 | 默认状态 |
| --- | --- | --- |
| 前台分身可视化测试面板 | 后台 `/admin/s/{site}/preview` | 关闭（`preview.enabled=0`） |
| 后台访问控制（登录地区/IP/条件限制） | 后台 `/admin/s/{site}/access` | 关闭（`access.mode=off`） |

两者均只对站点 owner / admin 可见，平级管理员无法越权查看他人站点。

## 二、前台可视化测试面板

### 1. 怎么开

1. 进站点后台 → 「测试面板」；
2. 打开开关 → 页面出现带签名的预览地址；
3. 点「打开预览页」，前台会插入一条底部提示条，标明当前是模拟访客视角。

### 2. 能模拟什么

- 地区：国家 / 省州 / 城市（依赖站点已配的 GeoLite2 City mmdb）
- 设备：device / os / browser / 语言
- 来源：referrer host、UTM source / medium / campaign
- 访客属性：新访客 / 老访客、A/B bucket、entry_tag
- 快捷预设：桌面、iPhone、北京、纽约、英文、Google 来源、UTM 广告等

### 3. 面板诊断什么

分层展示命中结果与未命中原因：

- `Gate` 合规门禁
- `Souls` 灵魂命中
- `Entry` 分身变体
- `Block` 块级分身
- `Tag` 模板标签分身
- `Field` 字段解释（`Conditions::explain()` 逐条 hit/miss）

### 4. 安全与隔离约束

- 预览请求带 `__pv` + `__sig`，HMAC 签名，有效期 1800 秒，篡改即失效并静默回落真实访问；
- 预览**不写** `analytics_events` / 会话统计，不消耗真实 `ab_bucket`，不触发登录限流；
- 面板**不出现** `is_bot` / `bot_score` / `risk_score` / `is_reviewer` / `is_auditor` 等机器判定字段，符合合规红线（机器判定只用于统计排查，不用于内容分流）；
- 面板只做只读诊断，不能发布、不能绕过审批。

## 三、后台访问控制

### 1. 三种模式

| 模式 | 行为 |
| --- | --- |
| `off` | 完全不判定（默认） |
| `record` | 只判定并写审计，不拦人（灰度用） |
| `enforce` | 命中拒绝规则即拦截 |

### 2. 规则字段

- 地域：`country` / `region` / `city`
- 网络：`ip_cidr`（IPv4 / IPv6 均支持）/ `asn`
- 时间：`time_window`（按站点时区，默认 `Asia/Shanghai`）
- 作用域：站点级、账号级（账号级优先）、`allow` / `deny`（deny 优先）
- 支持启停、软删除、备注

### 3. 命中策略

- 空规则集 → 一律放行（不会把自己锁死）；
- 账号级规则优先于站点级；
- 同一层级 deny 优先于 allow；
- geo 查不到、私有 IP、回环 IP 在开启拦截时按「不匹配白名单」处理（最严格）；
- 拒绝时写 `audit_logs`，页面只显示「当前地区不允许登录，请联系管理员」，不暴露规则原文。

### 4. 急救通道

1. 一次性解锁码：后台生成 → 登录页填「解锁码」→ 登录成功后发放 2 小时通行 cookie（`ac_auth_pass`，HMAC 绑定用户，HttpOnly + SameSite=Lax），退出登录即撤销；
2. 环境变量 `AUTH_GUARD_EMERGENCY=true`：所有后台准入规则一律放行，重启生效，仅作最后手段，用完记得改回。

## 四、上线建议（灰度）

1. 先 `record` 跑 3–7 天，只看审计不改拦截；
2. 确认目标规则命中符合预期（用测试面板核对地域/设备判定）；
3. 再切 `enforce`，同时确认解锁码通道可用；
4. 不建议第一天就 `enforce`，尤其站点 owner 出差或移动网络 IP 漂移时容易自锁。

## 五、自检与回归

```bash
php tests/access_test.php                 # 45 项：规则、判定、CIDR、时段、解锁码、签名预览
php tests/access_http_test.php <base-url> # 25 项：页面 200、模式落库、开关落库、诊断 JSON、预览不写统计
```

本轮全量回归结果：

| 测试 | 结果 |
| --- | --- |
| access_test | 45 / 0 |
| access_http_test | 25 / 0 |
| migrate_test | 28 / 0 |
| soul_test | 49 / 0 |
| variant_test | 57 / 0 |
| admin_test | 34 / 0 |

## 六、已知边界

- geo 规则依赖站点自备 GeoLite2 City mmdb，未配置时地区条件一律不命中（不会误拦，但也不会生效）；
- ASN 判定依赖 mmdb 内 ASN 数据，缺失时该条件视为不匹配；
- 未实现「按 UA 指纹」「按设备指纹」这类准识别手段，属刻意不做；
- 测试面板的模拟只覆盖条件上下文，不模拟真实网络链路（CDN、回源 IP 嗅探）。

## 七、涉及文件

新增：`migrations/015_auth_access.sql`、`app/Access.php`、`app/Preview.php`、`views/pages/access.php`、`views/pages/preview.php`、`tests/access_test.php`、`tests/access_http_test.php`

改动：`app/Controllers/Admin.php`、`app/Controllers/AuthPages.php`、`app/Controllers/PublicSite.php`、`public/index.php`、`views/_nav.php`、`views/auth.php`、`.env.example`、`docs/migrations.md`

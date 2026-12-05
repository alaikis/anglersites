# 设计：分身分层体系条件测试面板（前台内嵌）

## 总体

把现有的"后台测试面板 + 前台只读 banner"升级为**前台内嵌的分身分层条件测试面板**：管理员在前台预览时，页内直接看到当前模拟条件下 `Gate → Souls → entry/block/tag/field 变体` 的完整命中与生效，并能切换条件、直达编辑。核心扩展点在 `app/Preview.php` 与前台注入点 `PublicSite::render()`。

## 关键决策（已与用户确认）

- **诊断入口**：前台内嵌诊断面板（非跳后台）。
- **编辑链接**：仅 post 详情页能定位条目时给"编辑此条目"；首页/列表页不强行解析。
- **覆盖率/自动化测试基建**：不在本变更（已从范围移除）。

## 架构

### 1. 诊断数据：扩展 `Preview::diagnose()`

现有 `diagnose()` 已返回分层结构，需确保覆盖完整链路：

- `gate`：`decision`/`reason`/`geo_mode`/`rating`（站点合规门禁对该模拟地理的决策）——已有，按需补齐字段。
- `souls[]`：每个 Soul 的 `label`/`status`/`conditional`/`matched`/`effective`/`detail`（逐条件 explain）/`text`。
- `entry[]`/`block[]`/`tag[]`/`field[]`：各变体的同结构结果（`Variants` 按 target 归类）。
- `ctx`：当前生效的模拟上下文（访客可见维度子集）。

`detail` 用 `Conditions::explain($conds, $ctx)`（逐条件的 `field/op/want/got/hit`），`matched` 用 `Conditions::matches()`。`effective = isActive && matched`。机器判定字段（`is_bot` 等）不进 `ctx` 诊断输出。

### 2. 前台渲染：新增 `Preview::adminbar()`

- **形态**：顶部固定工具条（`position:fixed;top:0;z-index:2147483647`）+ 可展开/收起的诊断抽屉。区别于底部 `banner()`（保留"不写入统计"合规提示）。
- **工具条内容**：站点名 + "预览模式" + 当前模拟上下文摘要（地区/设备/语言/来源/UTM/桶，`Str::h()` 转义）+ 展开按钮 + 条件预设下拉 + 关键操作。
- **诊断抽屉内容**：渲染 `diagnose()` 结果——Gate 决策一行；Souls 列表；entry/block/tag/field 分组列表；每项显示命中徽标（无条件生效/命中/未命中/停用）+ 条件文本 + 未命中原因（`field op want（实际 got）`）。
- **条件切换**：预设下拉（`presets()`）与自定义条件，切换即跳转 `urlFor($site, $path, $overrides)` 生成的带新 HMAC 签名的预览 URL（无状态 GET，复用现有 `/preview/{slug}/...` 通道，不新增写端点）。
- **编辑直达**：当前 `path` 匹配 `/post/{slug}` 时，用 `Entries::publicFind()` 定位条目，给 `编辑此条目` → `/admin/s/{site}/entries/{id}`；定位不到则不显示。
- **注入**：与 `banner()` 一致，`<body ...>` 后插入；原生 JS 处理展开/收起与下拉跳转，无构建链。

### 3. 注入点：`PublicSite::render()`

现有：`if ($preview && Preview::isActive()) { $out['html'] = Preview::banner(...); }`。改为同时注入 `adminbar()`（顶部）与 `banner()`（底部），二者职责不重叠：adminbar 承载操作与诊断，banner 仅合规提示。

### 4. 触发与安全边界（继承）

- 仅 `Preview::enabled()` + owner/admin（`Access::roleOf` ∈ `owner`/`admin`）+ 有效 HMAC 签名（`__pv`/`__sig`，TTL 1800s）时激活；激活入口为后台同源 `/preview/{slug}/...`。
- 普通访客/未签名/签名过期：完全不注入面板，行为与现状一致。
- 面板只出现访客可见维度；不含 `is_bot`/`risk_score`/审核员判定；无审核规避入口。
- 所有插值 `Str::h()`；富 HTML 走 `Render::sanitizeHtml()`。

## 数据流

预览请求 → `Preview::attach()` 校验签名 → 写 `Context` 模拟上下文 → `PublicSite::build()` 正常渲染 → 渲染后 `Preview::adminbar()`（用当前 `$site`/`$path`/`overrides()` 现算 `diagnose()`）注入顶部面板 + `banner()` 注入底部 → owner/admin 看到可操作诊断面板；非授权请求全程不注入。

## 权衡

- **无状态 GET 优先**：条件切换/诊断全走带签名 GET，零新增写端点、零 CSRF 写面；代价是"记住上次条件"这类便利需额外状态，本次不做。
- **前台现算 diagnose()**：面板在渲染时现算诊断，保证与页面实际上下文一致；诊断是只读复算，不写库不计数，开销可控。
- **不重写后台面板**：后台 `preview.php` 已可用，作为后台入口保留；本次只做前台内嵌，避免重复建设。

## 测试策略

- 新增 `tests/preview_adminbar_test.php`：覆盖激活条件（开关/角色/签名）、面板 HTML 注入位置、上下文摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（post 命中/未命中）、敏感字段（`is_bot`/`risk_score`）不出现。
- 复用现有 `tests/preview` 相关测试模式（临时 SQLite 副本 + `ok()` 断言）。
- 回归：现有后台 preview 面板与前台 `banner()` 测试不破坏。

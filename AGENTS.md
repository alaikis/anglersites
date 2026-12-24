# 项目记忆（anglercms / anglersites）

## 版本与发布纪律

**VERSION 段位约束（默认硬约束）**：
- 默认**只允许第三位小版本递增**：例如 `1.3.000 → 1.3.001 → 1.3.002`。
- 除非用户/人为明确指定“做前两位版本更新”，否则**不得**修改前两位语义版本段（如 `1.3.*` 的 `1.3` 部分，或跳到 `1.4.*` / `2.0.*`）。
- 若用户明确要求跨大版本/中版本（前两位变化），必须在其消息中显式指定目标版本号或语义；不得自行把普通功能迭代升级为前两位变更。
- 每次提交/发布前检查 `VERSION` 是否符合上述段位规则；不符合时先纠正为“当前前两位 + 第三位 +1”的三位小数格式（如 `1.3.000`）。

## 相关约定
- 工程目录与扩展：新代码按 docs/conventions/project-layout.md 分层；第三方扩展放 extensions/<vendor>/<name>/（plugin.json + 入口），只通过 Hooks 与核心交互，后台「系统 → 扩展」启停，CLI in/plugin.php。
- 术语统一：投放位(slot) / 响应组(group) / 响应(response，本体 origin / 分身 derivative) / 受众条件组(audience group) / 内容变体(variant)，旧称只作兼容别名，见 `docs/conventions/terminology.md`。
- 发布链：push `main` 触发自动构建/部署；不要并行手动 dispatch Actions（沿用既有发布纪律）。
- 提交信息要清楚标注是“小版本/第三位递增”，除非用户指定前两位变更。

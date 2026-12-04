---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_bb10c490ef5d11f1a20652540072b1e8
    ReservedCode1: mIKhXyOTKcyZWhFIE4Jq201peD45qOqwLG+pr1lbKXeiwvhF1VbvnbtN14kXprrZifGXCLOk+fXjno9SF6/+y97bNgev5En0YH1MnC0UKmvOjZqnGNPNcsgWuQP73FZQZk4f+MffmAKTlfoWyFlCGmdAMSAkTzkW8nSV5HoIcmvH856tFxdKdgjNGwA=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_bb10c490ef5d11f1a20652540072b1e8
    ReservedCode2: mIKhXyOTKcyZWhFIE4Jq201peD45qOqwLG+pr1lbKXeiwvhF1VbvnbtN14kXprrZifGXCLOk+fXjno9SF6/+y97bNgev5En0YH1MnC0UKmvOjZqnGNPNcsgWuQP73FZQZk4f+MffmAKTlfoWyFlCGmdAMSAkTzkW8nSV5HoIcmvH856tFxdKdgjNGwA=
---

# 提案：可配置 PHP Agent 内核（内容生成 / 页面美化）+ 小白化

## 背景

用户提出两件事：一是要把系统「小白化」，二是要能用一套可配置的 PHP agent 框架来做内容生成、页面美化。
现状：后台已经完成侧边栏分组、条件行表单化、块编辑器（`2026-12-04-block-editor`）与模板标签体系；但**没有任何 AI 能力**，也没有统一的「谁来调模型、谁来调工具、失败怎么留痕」的约定。

项目无 Composer、无 vendor，因此不直接引入 Neuron AI 这类框架，改为「协议对齐 + 自研薄内核」，接口保持与主流 PHP Agentic 框架一致，将来需要替换时不用改业务代码。

## 目标

1. 四层内核：**Provider → Agent → Tool → Run**，层级之间只通过数组/JSON 交互。
2. 全部可配置：模型地址、模型名、提示词、工具白名单、输出格式，都在后台表单里配，不写死在代码。
3. AI 产出必须落成**可编辑的结构**：内容生成输出块 JSON，过 `Blocks::normalizeDocument()`；页面美化只输出 theme token 与模板骨架，过 `Render::sanitizeHtml($body, true)`。
4. 全部留痕：一次 run 的输入、每步工具调用、token 用量、耗时、错误都能回看与重放。
5. 小白化同步推进：所有 JSON 输入框换成表单或「一行一条」文本协议；新增四步开通向导。

## 非目标

- 不做独立 AI 聊天工作台（和建站是两条动线）。
- 不做 embedding 检索与模型微调。
- 不做查重、AI 内容检测、社区。
- 不让 agent 直接改线上内容、直接创建分身、直接写 CSS/JS 文件。

## 方案要点

### 表结构（迁移 `014_ai_agents.sql`）

| 表 | 关键字段 |
|---|---|
| `ai_providers` | id, site_id(null=全局), name, base_url, model, api_key_enc, timeout, status |
| `ai_agents` | id, site_id, slug, name, system_prompt, temperature, max_tokens, tools_json, output_schema_json, status |
| `ai_runs` | id, site_id, agent_id, entry_id, user_id, action, input_json, output_json, status, tokens_in, tokens_out, cost_ms, error, created_at |
| `ai_steps` | id, run_id, seq, kind(llm/tool), tool_name, args_json, result_json, tokens, cost_ms |

### 工具清单（默认只读）

`search_web`、`fetch_url`、`get_entry`、`get_theme`、`get_taxonomy` 只读直接放行；
`save_blocks`、`set_theme`、`translate` 属于写操作，必须后台点确认，且默认不进白名单。

### 内置 agent

| slug | 用途 | 产出 |
|---|---|---|
| `writer` | 主题 → 大纲 → 逐节正文 | 块 JSON 数组 |
| `styler` | 皮肤与骨架建议 | tokens + `[[tag:]]` 骨架 |
| `fixer` | 纠错、格式整理、语气调整 | 段落级 diff 建议 |

## 合规红线

- AI 与分流不得用于 cloaking、识别审核员后换内容。
- `Conditions::MACHINE_FIELDS` 在 agent 工具层同样拒绝。
- AI 产出默认草稿，发布必须人点。
- 调外部模型时内容出网，后台需明确提示并留总开关（默认关）。

## 验收

- 后台能配置 provider 与 agent，能对一条内容生成 3 个块并保存为草稿；`ai_runs` 有完整记录。
- 全程没有 JSON 输入框暴露给普通用户。
- 关闭 AI 总开关后，所有入口隐藏且后端拒绝调用。
*（内容由AI生成，仅供参考）*

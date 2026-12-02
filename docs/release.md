---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_3add1eb6ed1e11f1a20652540072b1e8
    ReservedCode1: TPMn9UK+Hg7tKQ9IBQAXEl7PEo2HP83PPc8r5o1Wdadz2cIriygf9/b4C1n2WvkALdHritT/Gg7zoFaQ9KtJWLTtPmLoJRCmrNqKSG07qr7DMrElroqdzxpG1CzVRnpIfqqBL+EqCJ9Mtzbr4fam+3kuMnhbYb0HU57/A7d2KBzTh5YMSH6yWva0q4A=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_3add1eb6ed1e11f1a20652540072b1e8
    ReservedCode2: TPMn9UK+Hg7tKQ9IBQAXEl7PEo2HP83PPc8r5o1Wdadz2cIriygf9/b4C1n2WvkALdHritT/Gg7zoFaQ9KtJWLTtPmLoJRCmrNqKSG07qr7DMrElroqdzxpG1CzVRnpIfqqBL+EqCJ9Mtzbr4fam+3kuMnhbYb0HU57/A7d2KBzTh5YMSH6yWva0q4A=
---

# 发版流程（GitHub Actions 自动打标签 + 自动发布）

仓库：`alaikis/anglersites` ｜ 工作流：`.github/workflows/release.yml`

一句话：**改 `VERSION` 并 push 到 `main`，剩下的交给 Actions** —— 自动创建 `vX.Y.Z` 标签、打包、发 Release。

## 1. 三种触发方式

| 方式 | 操作 | 结果 |
| --- | --- | --- |
| 改版本号（推荐） | 把根目录 `VERSION` 改成新版本（如 `1.0.1`）并 push 到 `main` | 自动打 `v1.0.1` 标签并发 Release |
| 手动升位 | Actions → `release` → Run workflow，`bump` 选 `patch` / `minor` / `major` | 自动改写 `VERSION` 并提交、打标签、发 Release |
| 指定版本 | Run workflow，`version` 填 `1.2.0`（优先于 `bump`） | 以该版本号打标签发 Release；`VERSION` 不一致会先等 bump 步骤同步 |

不再需要手工 `git tag`；手工推的 `v*` 标签只作为历史仓库，不参与自动流程。

## 2. 流水线四段

1. **计算版本与检查标签**（`prepare`）：读 `VERSION`、按 `bump`/`version` 算出目标版本，检查 `vX.Y.Z` 标签与 Release 是否已存在。
2. **升版本并提交 VERSION**（`bump`）：仅当目标版本 ≠ `VERSION` 时执行，改 `VERSION` 后以 `github-actions[bot]` 提交并推回 `main`。
3. **创建标签**（`tag`）：目标标签不存在时，创建 annotated tag 并推送。
4. **打包并发布 Release**（`release`）：PHP 语法检查 → 打包 → 生成说明 → 发布。

幂等：标签与 Release 都存在时只做预检就结束；Release 存在但资产需更新时走 `gh release upload --clobber` 覆盖。

## 3. 产物

| 资产 | 内容 |
| --- | --- |
| `anglersites-<版本>.zip` | 完整程序，单一顶层目录 `anglersites-<版本>/`，已排除 `.env`、`data/`、`backups/`、`temp/`、`.git`、`.github`、日志与临时文件 |
| `SHA256SUMS.txt` | 上面 zip 的 SHA256，更新器安装前强制校验 |

安装包与 `app/Update.php` 对齐：

- 资产名匹配 `*.zip`，校验文件匹配名称含 `sha256` / `checksums`；
- 解包后有 `flattenSingleDir()` 兼容单顶层目录布局；
- 覆盖程序文件时保留 `.env` 与 `data/`。

## 4. 安全闸门

打包阶段有硬校验，命中即终止发布：

- 包内出现 `.env`、`data/`、`backups/` → 失败退出；
- 包内缺少 `.env.example` → 失败退出（安装包不完整）；
- `VERSION` 与目标版本不一致 → 失败退出；
- 全部 PHP 文件跑 `php -l` 语法检查。

## 5. 排障

| 现象 | 处理 |
| --- | --- |
| 工作流失败在「创建标签」/「推送」 | 仓库 Settings → Actions → General → Workflow permissions 需为 **Read and write permissions** |
| 改了 `VERSION` 但没发版 | Actions 里看最近一次 `release` 运行；`VERSION` 与已有标签一致时会按幂等跳过 |
| 想重发同一版本 | Release 已存在 → 重新 Run workflow（`version` 填该版本）会覆盖上传资产与说明 |
| 标签推错了版本 | 删除远端标签后重跑：`git push origin :refs/tags/vX.Y.Z` |

## 6. 版本号口径

- `VERSION` 文件为唯一真源，格式 `x.y.z`，可带预发布后缀（如 `1.1.0-beta.1`）。
- 带 `-` 的版本自动标记为 prerelease。
*（内容由AI生成，仅供参考）*

---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_c067788cecb011f1961f525400f8a581
    ReservedCode1: o5yCVKb8U8y3bhC295+VRCo0m4Q8Q9R+LmZUPe5Au+CN3Kgz7041olcygr+jFYxNUzYg5gavThPnFF6BhX3ldzNu5niSG1XWcul5HRbRJBT+T66DpRxj9Ur7on2bLzFmOOUj5aLb5e1RmNeruIo3ZcsaHWt2k62OzI+s0ejSILOeAoQcxmxEjpIwj+c=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_c067788cecb011f1961f525400f8a581
    ReservedCode2: o5yCVKb8U8y3bhC295+VRCo0m4Q8Q9R+LmZUPe5Au+CN3Kgz7041olcygr+jFYxNUzYg5gavThPnFF6BhX3ldzNu5niSG1XWcul5HRbRJBT+T66DpRxj9Ur7on2bLzFmOOUj5aLb5e1RmNeruIo3ZcsaHWt2k62OzI+s0ejSILOeAoQcxmxEjpIwj+c=
---

# 纳管义务说明（PHP 边沿侧）

本仓是渔夫建站（AnglerSites）的 PHP 边沿建站程序，**不包含控制面实现**。控制面与 Agent 在
[alaikis/angaler-cloud](https://github.com/alaikis/angaler-cloud) 仓。

边界一句话：**Go 管机器和进程，PHP 管站点和内容，两边不互相伸手。**

- PHP 侧**永不主动回连控制面**；控制面不可达时，站点照常对外服务。
- Agent 只允许主动出站，不开放任意 shell 执行。

## PHP 侧对 Agent 暴露的三条链路

| 用途 | 调用方式 | 说明 |
|---|---|---|
| 升级 | `php bin/update.php --apply --yes` | 下载 Release 包、校验 SHA256、失败回滚 |
| 备份 | `php bin/backup.php --out <path>` | SQLite `VACUUM INTO` 一致性快照；**不可直接复制 WAL 模式的库文件** |
| 探活 | `GET /healthz` | 无需鉴权，仅返回存活状态 |

另有 `GET /api/v1/system/info`（PAT + admin scope）供控制面采集版本、站点数、磁盘余量等运行指标。

## 退出码约定

PHP 侧脚本统一遵循，Agent 据此判断处置方式：

| 码 | 含义 |
|---|---|
| 0 | 成功 |
| 1 | 执行失败 |
| 2 | 参数错误 |
| 3 | 需人工介入（磁盘不足、校验失败等） |

## 契约

控制面与 Agent 的接口契约、安装脚本、部署说明均在 angaler-cloud 仓 `docs/` 与 `scripts/` 下，
本仓不复述，避免两份定义漂移。
*（内容由AI生成，仅供参考）*

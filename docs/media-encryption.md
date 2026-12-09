# 媒体内容加密 + 多 S3 渠道

## 内容加密（AES-256-CBC 混合加密）

媒体文件（APK/素材/视频）存 S3/本地时，**内容加密**，S3 运维/云厂商/上下游拿密文无法解密：

```
主密钥 MEDIA_ENC_MASTER_KEY（32 字节，Env/KMS，实例级，不落库）
   │ AES-256-CBC 加密 per-file 密钥（iv 随机）
   ▼
enc_key = base64(iv || AES-CBC(per_file_key, master_key))   ← 存 media.enc_key
   │
per-file 密钥（32 字节随机，每文件独立）
   │ AES-256-CBC 加密文件内容（iv 16B 随机）
   ▼
blob = iv(16) || ciphertext                                    ← 存 S3/本地
```

**安全边界**：S3 运维拿到 `enc_key` + 密文，**无主密钥 → 解不出 per-file 密钥 → 无法解密**。上下游（CDN/边缘）只转发后端出的临时明文流，不持有主密钥。

### 开关

| 变量 | 作用 | 默认 |
|---|---|---|
| `MEDIA_ENCRYPTION` | 1/true/on 启用内容加密 | `0`（off，旧明文零回归） |
| `MEDIA_ENC_MASTER_KEY` | 主密钥（32 字节 hex 64 字符 或 base64） | 必填（开启加密时） |

`MEDIA_ENCRYPTION=1` 但未配主密钥 → 启动报错（不静默降级明文）。

### 主密钥轮换

双主密钥期：
1. 配 `MEDIA_ENC_MASTER_KEY`（新）+ `MEDIA_ENC_MASTER_KEY_2`（旧）
2. 新上传用新主密钥加密 per-file 密钥
3. 旧 `enc_key` 仍用旧主密钥解（下载时尝试新→旧）
4. 全量重加密（运维脚本重传媒体）后废弃旧主密钥

> 生产建议主密钥走 KMS（硬件保护），本实现 Env 注入；KMS 对接仅文档建议（Non-Goal）。

### 下载

- 加密媒体：后端取 `enc_key` → 主密钥解 per-file 密钥 → AES-CBC 解密 → **临时明文流出**（不落盘，响应后丢弃）
- CBC 支持 Range 请求（按块解密）；大视频配 CDN 缓存解密结果（CDN 只转发，不持主密钥）
- 旧明文（`enc_key IS NULL`）：原路径，零回归

---

## 多 S3 渠道（实例级）

`S3Driver` 已兼容任意 S3 协议（path-style + SigV4 自实现），**配 `S3_ENDPOINT` 即切换供应商**，零代码改动：

| 供应商 | `S3_ENDPOINT` | 备注 |
|---|---|---|
| AWS S3 | `https://s3.{region}.amazonaws.com` | 原生 |
| Cloudflare R2 | `https://{acct}.r2.cloudflaresolutions.com` | 无出口流量费 |
| 阿里云 OSS | `https://{bucket}.oss-{region}.aliyuncs.com` | 国内 |
| 腾讯云 COS | `https://{bucket}.cos.{region}.myqcloud.com` | 国内 |
| 七牛 Kodo | `https://s3.{region}.qiniucdn.com` | 国内 |
| MinIO（自托管） | `http://minio-host:9000` | 私有化 |

每实例独立 `.env`：

```ini
# 实例 A → 阿里云 OSS
MEDIA_MODE=s3
S3_ENDPOINT=https://my-bucket.oss-cn-hangzhou.aliyuncs.com
S3_BUCKET=my-bucket
S3_REGION=cn-hangzhou
S3_ACCESS_KEY=...
S3_SECRET_KEY=...

# 实例 B → Cloudflare R2（另一台机器/容器）
MEDIA_MODE=s3
S3_ENDPOINT=https://{acct}.r2.cloudflaresolutions.com
S3_BUCKET=r2-bucket
S3_REGION=auto
S3_ACCESS_KEY=...
S3_SECRET_KEY=...
```

**单机多实例**：各实例独立 `.env` + 独立 `APP_ID`（app-isolation 目录隔离）→ 各自上传到不同 S3 供应商。
**同实例多渠道**（按站点选 S3）：需 `media.storage_channel` 列 + 多组 S3 配置（超出本变更，按需另开）。

## 验证

```bash
# 加密往返
php -r "require 'app/Storage.php'; Env::load('.env');
  \$k = random_bytes(32); \$e = Media::genEncKey(\$k); \$d = Media::decryptPfKey(\$e);
  echo hash_equals(\$k, \$d) ? 'OK' : 'FAIL';"

# CBC 加解密
php -r "require 'app/Storage.php';
  \$k = random_bytes(32); \$blob = Media::encryptBlob('hello', \$k);
  \$plain = Media::decryptBlob(\$blob, \$k);
  echo \$plain === 'hello' ? 'OK' : 'FAIL';"
```

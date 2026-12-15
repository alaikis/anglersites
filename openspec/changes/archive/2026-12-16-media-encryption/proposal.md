# Proposal: media-encryption

## Problem

媒体文件（APK/素材/视频）存 S3/本地，bucket 虽 private 但 **S3 运维、云厂商、上下游拿到密文/明文存储即拥有文件内容**——媒体平台交付付费 APK 时，内容方要求「下载后其它渠道无法解密、上下游均不行」。当前 `Media` 明文存储，无内容加密。

## Goals

1. **内容加密（AES-256-GCM 混合加密模型）**：
   - 每个媒体文件生成随机 **per-file 密钥**（256-bit）
   - 文件内容用 per-file 密钥 AES-256-GCM 加密后存 S3/本地（存密文 + nonce + tag）
   - per-file 密钥用**主密钥**（`MEDIA_ENC_MASTER_KEY`，32 字节，Env/KMS 注入）加密后存 `media.enc_key` 列
   - 下载时后端：取 `enc_key` → 主密钥解密出 per-file 密钥 → AES-256-GCM 解密文件流 → 临时明文返回访客
   - **S3 运维/云厂商拿到的只是密文 + 加密的 enc_key，无主密钥无法解密**；上下游（CDN/边缘）只转发密文或后端出的临时明文，不持有主密钥
2. **主密钥管理**：`MEDIA_ENC_MASTER_KEY`（32 字节 hex/base64）经 Env 注入或 KMS；轮换机制（新旧双主密钥期）
3. **兼容**：加密开关 `MEDIA_ENCRYPTION`（默认 off，灰度）；旧明文媒体（无 enc_key）走原路径零回归
4. **多 S3 渠道**：文档化 `S3_ENDPOINT`/`S3_BUCKET` 实例级配置（不同实例配不同 S3 供应商），S3Driver 已兼容任意 S3 协议（AWS/阿里云OSS/腾讯云COS/七牛/R2/MinIO）

## Non-Goals

- 不做客户端解密（加密解密全在服务端，访客拿到的就是明文流）
- 不做 KMS 硬件模块对接（主密钥走 Env 注入，KMS 仅文档建议）
- 不做媒体内容 DRM（流媒体 DRM 另开）
- 不做 per-site 主密钥（主密钥实例级；多实例各自配）

## Scope

- `media` 表加 `enc_key`（TEXT，加密的 per-file 密钥）+ `enc_algo`（默认 aes-256-gcm）列（迁移）
- `Media::begin` 生成 per-file 密钥 + 主密钥加密存 `enc_key`
- `MediaStorage` 写入路径：`putFile` 前加密（per-file 密钥 AES-256-GCM）
- 下载路径（`/media/{id}`）：`readStream` 后解密（per-file 密钥）→ 临时明文流
- `MEDIA_ENC_MASTER_KEY` Env + 校验（32 字节）
- `MEDIA_ENCRYPTION` 开关（默认 off）+ 旧明文兼容
- 文档 `docs/media-encryption.md`：主密钥轮换 + 多 S3 渠道配置
- 测试 `tests/media_enc_test.php`：加密/解密往返 + GCM 完整性 + 旧明文兼容 + 主密钥校验

## Success

- 开 `MEDIA_ENCRYPTION=1` 上传媒体 → S3 存的是密文（肉眼不可读）
- 下载 `/media/{id}` → 后端解密出原明文，访客拿到正常文件
- 把 S3 密文 + `enc_key` 拷走但无主密钥 → 无法解密（per-file 密钥被主密钥加密）
- 关 `MEDIA_ENCRYPTION`（默认）→ 旧行为不变（明文，零回归）
- 多实例配不同 `S3_ENDPOINT` → 各自上传到不同 S3 供应商（实例级多 S3）

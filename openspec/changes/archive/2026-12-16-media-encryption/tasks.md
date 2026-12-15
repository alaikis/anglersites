# Tasks: media-encryption

## 迁移
- [x] `migrations/27_media_encryption.sql`：`media` 加 `enc_key`（TEXT NULL）+ `enc_algo`（TEXT DEFAULT 'aes-256-gcm'）

## 加密核心
- [x] `Media::masterKey()`：读 `MEDIA_ENC_MASTER_KEY`（32 字节 hex/base64 校验）
- [x] `Media::genEncKey(string $pfKey): string`：主密钥 AES-256-CBC 加密 per-file 密钥 → `base64(iv||cipher)`
- [x] `Media::decrypfKey(string $encKey): string`：主密钥解密出 per-file 密钥
- [x] `Media::encryptBlob(string $plain, string $pfKey): string`：AES-256-CBC → `iv(16)||cipher`（GCM 在 OpenSSL 3.0.15/Windows 损坏，改用 CBC）
- [x] `Media::decryptBlob(string $blob, string $pfKey): string`：AES-256-CBC 解密

## 上传路径
- [x] `Media::begin`（`MEDIA_ENCRYPTION=1`）：生成 per-file 密钥 + 存 `media.enc_key`
- [x] `MediaStorage::putFile` / `appendChunk` 完成时：加密 blob 写存储（加密模式强制 proxy，不走 S3 直传）

## 下载路径
- [x] `public/index.php /media/{id}`：`enc_key` 非空 → 解密临时明文流出；NULL → 原明文路径（兼容）
- [x] 加密媒体 Range 降级全量（CBC 非随机访问）

## 开关
- [x] `MEDIA_ENCRYPTION`（默认 off）+ `MEDIA_ENC_MASTER_KEY` 校验（开加密但无主密钥 → 启动报错）

## 多 S3 渠道
- [x] `docs/media-encryption.md`：主密钥轮换 + 多 S3 实例级配置（S3_ENDPOINT 切换供应商）

## 测试
- [x] `tests/media_enc_test.php`：加解密往返 / CBC 完整性 / 无主密钥解不出 / 旧明文兼容 / 主密钥校验 / 开关 off 零回归（10/10）
- [x] `php -l` 全改动文件
- [x] 回归 `media_i18n_test` / `migrate_test`

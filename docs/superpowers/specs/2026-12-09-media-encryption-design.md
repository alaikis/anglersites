---
archived-with: 2026-12-16-media-encryption
status: final
status: final
---
# Design: media-encryption

## 现状

| 层 | 位置 | 行为 |
|---|---|---|
| 存储 | `Storage.php` `LocalDriver`/`S3Driver` | 明文存 S3/本地，bucket private |
| 上传 | `Media::begin` → `MediaStorage::presignPut`/`appendChunk` → `putFile` | 明文入库 |
| 下载 | `public/index.php:292` `/media/{id}` → `Media::driver()->readStream($key)` | 明文流出 |
| S3 配置 | `S3_ENDPOINT`/`S3_BUCKET`/`S3_REGION`/`S3_ACCESS_KEY`/`S3_SECRET_KEY`（Env） | 单实例单 S3 |

## 方案：AES-256-GCM 混合加密

### 1. 密钥模型（两层）

```
主密钥 MEDIA_ENC_MASTER_KEY（32 字节，Env/KMS 注入，实例级，不入库）
   │  加密 per-file 密钥
   ▼
per-file 密钥（32 字节随机，每文件独立）
   │  AES-256-GCM 加密文件内容
   ▼
密文 = nonce(12B) || ciphertext || tag(16B)   ← 存 S3/本地
enc_key = AES-256-CBC( per-file 密钥, 主密钥, iv )  ← 存 media.enc_key
```

- **per-file 密钥**：上传时 `random_bytes(32)`，加密该文件内容
- **主密钥**：加密 per-file 密钥（存 `enc_key` 列）；**主密钥永不落 S3/DB**（仅 Env/KMS 内存）
- 安全边界：S3 运维拿到 `enc_key` + 密文，**无主密钥 → 无法解出 per-file 密钥 → 无法解密文件**

### 2. 加密算法

- 内容加密：**AES-256-GCM**（认证加密，防篡改；`openssl_encrypt` 或纯 PHP GCM）
  - nonce 12 字节随机，前缀存密文头
  - 格式：`nonce(12) || ciphertext || tag(16)`
- per-file 密钥加密：**AES-256-CBC**（主密钥加密 per-file 密钥）
  - iv 16 字节随机，`enc_key = base64( iv(16) || AES-CBC(per_file_key, master_key, iv) )`
- PHP 8 内置 `openssl` 扩展；无 GCM 时用 `openssl_encrypt(..., 'aes-256-gcm', $key, $tag, $nonce)`

### 3. 迁移 `27_media_encryption.sql`

```sql
ALTER TABLE media ADD COLUMN enc_key TEXT;      -- 加密的 per-file 密钥（NULL=旧明文）
ALTER TABLE media ADD COLUMN enc_algo TEXT DEFAULT 'aes-256-gcm';
```

幂等（ALTER 护栏 + 默认值）。`enc_key IS NULL` = 旧明文媒体（兼容）。

### 4. 上传路径

`Media::begin`（开启 `MEDIA_ENCRYPTION=1` 时）：
```php
$pfKey = random_bytes(32);
$iv = random_bytes(16);
$encKey = base64_encode($iv . openssl_encrypt($pfKey, 'aes-256-cbc', $masterKey, OPENSSL_RAW_DATA, $iv));
// 存 media.enc_key = $encKey
// 文件内容加密在 putFile/complete 时：nonce + AES-GCM(pfKey)
```

`MediaStorage::putFile`（加密模式）：
```php
$nonce = random_bytes(12);
$cipher = openssl_encrypt($plain, 'aes-256-gcm', $pfKey, OPENSSL_RAW_DATA, $tag, $nonce);
$blob = $nonce . $cipher . $tag;  // 写 S3/本地
```

### 5. 下载路径（临时解密）

`/media/{id}`（`public/index.php`）：
```php
$encKey = $row['enc_key'];
if ($encKey !== null) {  // 加密媒体
    [$pfKey] = Media::decrypfKey($encKey, $masterKey);  // 主密钥解 per-file 密钥
    $plain = Media::decryptStream($key, $pfKey);        // AES-GCM 解密
    // 流出 $plain（临时明文，响应后丢弃，不落盘）
} else {                 // 旧明文媒体
    Media::driver()->readStream($key);                  // 原路径
}
```

**Range 请求**：加密媒体暂不支持 Range（GCM 非流式随机访问），降级全量下载；视频大文件建议配 CDN 缓存解密结果（CDN 只转发，不持主密钥）。

### 6. 主密钥管理

- `MEDIA_ENC_MASTER_KEY`：32 字节（hex 64 字符或 base64），Env 注入
- 校验：长度/格式错误 → 启动报错（不静默）
- 轮换：双主密钥期（`MEDIA_ENC_MASTER_KEY_2`），新上传用新主密钥，旧 `enc_key` 仍可用旧主密钥解；全量重加密后废弃旧主密钥（运维脚本，Non-Goal）

### 7. 多 S3 渠道（实例级）

**零代码改动**：每实例 `.env` 配不同 S3 供应商：
```
# 实例 A（阿里云 OSS）
MEDIA_MODE=s3
S3_ENDPOINT=https://oss-cn-hangzhou.aliyuncs.com
S3_BUCKET=my-bucket
S3_REGION=cn-hangzhou
S3_ACCESS_KEY=...
S3_SECRET_KEY=...
# 实例 B（腾讯云 COS）/ 实例 C（AWS R2）同理
```
`S3Driver` 已兼容任意 S3 协议（path-style + SigV4），配 `S3_ENDPOINT` 即切换供应商。多实例同机部署用 `APP_ID` 隔离（app-isolation 已做）。

## 风险

| 风险 | 缓解 |
|---|---|
| GCM 无 Range（视频卡） | 加密媒体 Range 降级全量；大视频配 CDN 缓存解密流 |
| 主密钥泄露 | 主密钥仅 Env/KMS，轮换机制（双主密钥期）；KMS 建议硬件保护 |
| 旧明文兼容 | `enc_key IS NULL` 走原路径，`MEDIA_ENCRYPTION` 默认 off 灰度 |
| per-file 密钥存 DB | 被主密钥加密，DB 泄露无主密钥仍不解密（纵深防御） |
| 上传直传 S3 绕过加密 | 加密模式强制 proxy（不走 S3 直传 presignPut），服务端加密后上传 |

## 测试

`tests/media_enc_test.php`：
1. 加密/解密往返（AES-256-GCM 明文一致）
2. GCM 完整性（篡改密文 → tag 校验失败）
3. per-file 密钥被主密钥加密（无主密钥解不出）
4. 旧明文（enc_key NULL）走原路径（兼容）
5. `MEDIA_ENC_MASTER_KEY` 长度校验（32 字节）
6. `MEDIA_ENCRYPTION` off 时不加密（零回归）

-- 27_media_encryption.sql：媒体内容加密（AES-256-GCM 混合加密）
-- media 加 enc_key（加密的 per-file 密钥，NULL=旧明文）+ enc_algo（默认 aes-256-gcm）。
-- 主密钥 MEDIA_ENC_MASTER_KEY 经 Env/KMS 注入，不落库；enc_key 被主密钥加密，DB 泄露无主密钥不解。
-- 兼容：enc_key NULL 的旧明文媒体零回归（走原下载路径）。
--
-- 幂等：ALTER ADD COLUMN（迁移器护栏跳过重复列）。

ALTER TABLE media ADD COLUMN enc_key TEXT;
ALTER TABLE media ADD COLUMN enc_algo TEXT DEFAULT 'aes-256-gcm';

<?php
declare(strict_types=1);

/* ============================================================
 * 媒体存储：LocalDriver / S3Driver（SigV4 自实现）
 * 约束：bucket 全程 private；endpoint 只在服务端可见；对外只暴露 /media/{id}
 * ============================================================ */

interface MediaStorage
{
    public function putFile(string $key, string $localPath): void;
    public function readStream(string $key);
    public function exists(string $key): bool;
    public function delete(string $key): void;
    public function presignPut(string $key, int $ttl = 900): array;
}

final class LocalDriver implements MediaStorage
{
    public function __construct(private string $root)
    {
        if (!is_dir($root)) {
            mkdir($root, 0775, true);
        }
    }

    private function path(string $key): string
    {
        $safe = str_replace(['..', '\\'], ['', '/'], $key);
        $p = $this->root . '/' . ltrim($safe, '/');
        if (!is_dir(dirname($p))) {
            mkdir(dirname($p), 0775, true);
        }
        return $p;
    }

    public function putFile(string $key, string $localPath): void
    {
        $dest = $this->path($key);
        if (!@rename($localPath, $dest)) {
            copy($localPath, $dest);
            @unlink($localPath);
        }
    }

    public function readStream(string $key)
    {
        $p = $this->path($key);
        if (!is_file($p)) {
            throw new HttpError('文件不存在', 404, 'MEDIA_NOT_FOUND');
        }
        return fopen($p, 'rb');
    }

    public function exists(string $key): bool
    {
        return is_file($this->path($key));
    }

    public function delete(string $key): void
    {
        $p = $this->path($key);
        if (is_file($p)) {
            @unlink($p);
        }
    }

    public function presignPut(string $key, int $ttl = 900): array
    {
        // 本地模式不支持直传；由 handler 回落 proxy
        return ['mode' => 'proxy', 'url' => null, 'headers' => []];
    }
}

final class S3Driver implements MediaStorage
{
    private string $endpoint;
    private string $bucket;
    private string $region;
    private string $ak;
    private string $sk;

    public function __construct()
    {
        $this->endpoint = rtrim((string) Env::get('S3_ENDPOINT', ''), '/');
        $this->bucket = (string) Env::get('S3_BUCKET', '');
        $this->region = (string) Env::get('S3_REGION', 'auto');
        $this->ak = (string) Env::get('S3_ACCESS_KEY', '');
        $this->sk = (string) Env::get('S3_SECRET_KEY', '');
        if ($this->endpoint === '' || $this->bucket === '') {
            throw new RuntimeException('S3 配置不完整');
        }
    }

    private function host(): string
    {
        return (string) parse_url($this->endpoint, PHP_URL_HOST);
    }

    /** path-style：{endpoint}/{bucket}/{key}，对 R2/MinIO 兼容性最好 */
    private function objectUrl(string $key): string
    {
        return $this->endpoint . '/' . $this->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
    }

    private function sign(string $method, string $canonicalUri, string $canonicalQuery, array $headers, string $payloadHash): array
    {
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $headers['host'] = $this->host();
        if (!isset($headers['x-amz-content-sha256'])) {
            $headers['x-amz-content-sha256'] = $payloadHash;
        }
        $headers['x-amz-date'] = $amzDate;
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= strtolower($k) . ':' . trim((string) $v) . "\n";
        }
        $signedHeaders = implode(';', array_map('strtolower', array_keys($headers)));
        $canonicalRequest = implode("\n", [
            $method, $canonicalUri, $canonicalQuery, $canonicalHeaders, $signedHeaders, $payloadHash,
        ]);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $k = hash_hmac('sha256', $date, 'AWS4' . $this->sk, true);
        $k = hash_hmac('sha256', $this->region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $signature = hash_hmac('sha256', $stringToSign, $k);
        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->ak, $scope, $signedHeaders, $signature
        );
        return $headers;
    }

    private function request(string $method, string $key, ?string $body = null, array $extra = []): array
    {
        $url = $this->objectUrl($key);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $payloadHash = $body === null ? hash('sha256', '') : hash('sha256', $body);
        $headers = $this->sign($method, $path, '', $extra, $payloadHash);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_TIMEOUT => 60,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($status >= 400) {
            Log::error('s3.request_failed', ['status' => $status, 'key' => $key, 'method' => $method, 'err' => $err]);
            throw new HttpError('对象存储操作失败', 502, 'STORAGE_ERROR');
        }
        return ['status' => $status, 'body' => $resp];
    }

    public function putFile(string $key, string $localPath): void
    {
        $body = file_get_contents($localPath);
        if ($body === false) {
            throw new HttpError('读取临时文件失败', 500, 'STORAGE_ERROR');
        }
        $this->request('PUT', $key, $body, ['content-type' => 'application/octet-stream']);
        @unlink($localPath);
    }

    public function readStream(string $key)
    {
        $resp = $this->request('GET', $key);
        $tmp = tempnam(sys_get_temp_dir(), 'ac_s3_');
        file_put_contents($tmp, $resp['body']);
        return fopen($tmp, 'rb');
    }

    public function exists(string $key): bool
    {
        try {
            $this->request('HEAD', $key);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function delete(string $key): void
    {
        $this->request('DELETE', $key);
    }

    /** 直传预签名：只给一条 PUT URL，不暴露 endpoint 之外的任何凭证 */
    public function presignPut(string $key, int $ttl = 900): array
    {
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $path = '/' . $this->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        $q = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->ak . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $ttl,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($q);
        // 查询串必须按 RFC3986 编码且已排序，否则签名对不上
        $query = implode('&', array_map(
            fn($k) => rawurlencode($k) . '=' . rawurlencode($q[$k]),
            array_keys($q)
        ));
        $canonicalRequest = implode("\n", ['PUT', $path, $query, 'host:' . $this->host() . "\n", 'host', 'UNSIGNED-PAYLOAD']);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $k = hash_hmac('sha256', $date, 'AWS4' . $this->sk, true);
        $k = hash_hmac('sha256', $this->region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $sig = hash_hmac('sha256', $stringToSign, $k);
        return [
            'mode' => 'direct',
            'url' => $this->endpoint . $path . '?' . $query . '&X-Amz-Signature=' . $sig,
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'expires_in' => $ttl,
        ];
    }
}

final class Media
{
    public static function driver(): MediaStorage
    {
        static $d = null;
        if ($d !== null) {
            return $d;
        }
        $mode = strtolower((string) Env::get('MEDIA_MODE', 'local'));
        $d = $mode === 's3' ? new S3Driver() : new LocalDriver((string) Env::get('STORAGE_DIR', APP_ROOT . '/data/uploads'));
        return $d;
    }

    public static function begin(string $siteId, string $filename, string $mime, int $size, ?string $sha256 = null, ?string $locale = null): array
    {
        if ($size <= 0) {
            throw new HttpError('文件大小无效', 422, 'INVALID_SIZE');
        }
        $quota = (int) Db::val('SELECT quota_media_bytes FROM sites WHERE id = ?', [$siteId]);
        $used = (int) Db::val("SELECT COALESCE(SUM(size),0) FROM media WHERE site_id = ? AND status != 'trashed'", [$siteId]);
        if ($used + $size > $quota) {
            throw new HttpError('媒体空间配额不足', 413, 'QUOTA_EXCEEDED', );
        }
        if ($sha256) {
            // 多语言：同 sha 同语言已存在 → 复用（不同语言版本各自独立）
            $dupQ = $locale !== null && $locale !== ''
                ? "SELECT * FROM media WHERE site_id = ? AND sha256 = ? AND status = 'ready' AND locale = ? LIMIT 1"
                : "SELECT * FROM media WHERE site_id = ? AND sha256 = ? AND status = 'ready' AND locale IS NULL LIMIT 1";
            $dupArgs = $locale !== null && $locale !== '' ? [$siteId, $sha256, $locale] : [$siteId, $sha256];
            $dup = Db::one($dupQ, $dupArgs);
            if ($dup) {
                return ['media' => $dup, 'reused' => true, 'upload' => null];
            }
        }
        $id = Str::shortuuid();
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: self::extFromMime($mime);
        $key = sprintf('%s/%s/%s/%s/%s.%s', $siteId, 'uploads', gmdate('Y'), gmdate('m'), $id, $ext);
        Db::insert('media', [
            'id' => $id,
            'site_id' => $siteId,
            'key' => $key,
            'filename' => mb_substr($filename, 0, 200),
            'mime' => $mime,
            'size' => $size,
            'sha256' => $sha256 ?: '',
            'status' => 'uploading',
            'locale' => ($locale !== null && $locale !== '') ? $locale : null,
            'created_at' => Str::now(),
        ]);
        $dir = (string) Env::get('TEMP_DIR', APP_ROOT . '/data/tmp');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $presign = self::driver()->presignPut($key);
        $proxyUrl = '/api/media/' . $id . '/chunk';
        return [
            'media' => Db::one('SELECT * FROM media WHERE id = ?', [$id]),
            'reused' => false,
            'upload' => $presign['mode'] === 'direct'
                ? ['mode' => 'direct', 'url' => $presign['url'], 'headers' => $presign['headers'], 'expires_in' => $presign['expires_in'], 'fallback' => $proxyUrl]
                : ['mode' => 'proxy', 'url' => $proxyUrl, 'headers' => [], 'max_chunk' => 8388608],
        ];
    }

    public static function appendChunk(string $siteId, string $mediaId): int
    {
        $m = self::get($siteId, $mediaId);
        if ($m['status'] !== 'uploading') {
            throw new HttpError('该媒体不在上传状态', 409, 'MEDIA_STATE_INVALID');
        }
        $part = self::partPath($mediaId);
        $offset = (int) ($_SERVER['HTTP_X_CHUNK_OFFSET'] ?? 0);
        $expected = is_file($part) ? filesize($part) : 0;
        if ($offset !== 0 && $offset !== $expected) {
            throw new HttpError('分片偏移不连续', 409, 'CHUNK_OFFSET_MISMATCH');
        }
        $in = fopen('php://input', 'rb');
        $out = fopen($part, $offset === 0 ? 'wb' : 'ab');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        $total = filesize($part);
        if ($total > $m['size']) {
            @unlink($part);
            throw new HttpError('上传超出声明大小', 413, 'SIZE_OVERFLOW');
        }
        return $total;
    }

    public static function complete(string $siteId, string $mediaId, ?string $clientSha = null): array
    {
        $m = self::get($siteId, $mediaId);
        if ($m['status'] === 'ready') {
            return $m;
        }
        $part = self::partPath($mediaId);
        if (!is_file($part)) {
            // 直传模式：对象已在存储里
            if (self::driver()->exists($m['key'])) {
                return self::finalize($siteId, $m, $clientSha, null);
            }
            throw new HttpError('未找到上传内容', 409, 'UPLOAD_MISSING');
        }
        return self::finalize($siteId, $m, $clientSha, $part);
    }

    private static function finalize(string $siteId, array $m, ?string $clientSha, ?string $partPath): array
    {
        $actualSize = $partPath ? filesize($partPath) : ($m['size']);
        if ((int) $m['size'] > 0 && $actualSize !== (int) $m['size'] && $partPath) {
            throw new HttpError('文件大小与声明不一致', 422, 'SIZE_MISMATCH', );
        }
        $hash = $partPath ? hash_file('sha256', $partPath) : ($clientSha ?: '');
        if ($clientSha && $hash && !hash_equals($clientSha, $hash)) {
            @unlink($partPath);
            throw new HttpError('文件校验失败（sha256 不匹配）', 422, 'CHECKSUM_MISMATCH');
        }
        $dim = $partPath ? @getimagesize($partPath) : false;
        if ($partPath) {
            self::driver()->putFile($m['key'], $partPath);
        }
        Db::update('media', [
            'status' => 'ready',
            'sha256' => $hash,
            'size' => $actualSize,
            'width' => is_array($dim) ? $dim[0] : null,
            'height' => is_array($dim) ? $dim[1] : null,
        ], 'id = :id', ['id' => $m['id']]);
        return Db::one('SELECT * FROM media WHERE id = ?', [$m['id']]);
    }

    public static function get(string $siteId, string $mediaId): array
    {
        $m = Db::one('SELECT * FROM media WHERE site_id = ? AND id = ?', [$siteId, $mediaId]);
        if (!$m) {
            throw new HttpError('媒体不存在', 404, 'MEDIA_NOT_FOUND');
        }
        return $m;
    }

    /** 后台上传：会话态不走三段式，直接落盘后置为 ready（与 API 三段式共用同一张 media 表） */
    public static function storeFromPath(string $siteId, string $tmpPath, string $filename, ?string $mime = null): array
    {
        if (!is_file($tmpPath)) {
            throw new HttpError('临时文件不存在', 422, 'UPLOAD_MISSING');
        }
        $size = (int) filesize($tmpPath);
        $detected = $mime ?: (string) (mime_content_type($tmpPath) ?: 'application/octet-stream');
        $allowed = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'application/pdf', 'video/mp4'];
        if (!in_array($detected, $allowed, true)) {
            throw new HttpError('不支持的文件类型：' . $detected, 415, 'MIME_NOT_ALLOWED');
        }
        $sha = hash_file('sha256', $tmpPath) ?: null;
        $b = self::begin($siteId, $filename, $detected, $size, $sha);
        $m = $b['media'];
        if (!empty($b['reused'])) {
            return $m;
        }
        self::driver()->putFile($m['key'], $tmpPath);
        $dim = @getimagesize($tmpPath);
        Db::update('media', [
            'status' => 'ready',
            'width' => is_array($dim) ? $dim[0] : null,
            'height' => is_array($dim) ? $dim[1] : null,
        ], 'id = :id', ['id' => $m['id']]);
        Audit::log('media.upload', $siteId, 'media', $m['id'], ['size' => $size, 'mime' => $detected]);
        return Db::one('SELECT * FROM media WHERE id = ?', [$m['id']]);
    }

    public static function listOf(string $siteId, int $page = 1, int $per = 24, ?string $locale = null): array
    {
        $where = "site_id = ? AND status != 'trashed'";
        $args = [$siteId];
        if ($locale !== null && $locale !== '') {
            $where .= ' AND locale = ?';
            $args[] = $locale;
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM media WHERE {$where}", $args);
        $rows = Db::all(
            "SELECT * FROM media WHERE {$where} ORDER BY created_at DESC LIMIT ? OFFSET ?",
            array_merge($args, [$per, max(0, ($page - 1) * $per)])
        );
        return ['total' => $total, 'page' => $page, 'items' => $rows];
    }

    public static function trash(string $siteId, string $mediaId): void
    {
        $m = self::get($siteId, $mediaId);
        Db::update('media', ['status' => 'trashed'], 'id = :id', ['id' => $mediaId]);
        Audit::log('media.trash', $siteId, 'media', $mediaId, ['key_hash' => substr(hash('sha256', $m['key']), 0, 12)]);
    }

    public static function usageOf(string $siteId): array
    {
        $q = (int) Db::val('SELECT quota_media_bytes FROM sites WHERE id = ?', [$siteId]);
        $used = (int) Db::val("SELECT COALESCE(SUM(size),0) FROM media WHERE site_id = ? AND status != 'trashed'", [$siteId]);
        $count = (int) Db::val("SELECT COUNT(*) FROM media WHERE site_id = ? AND status != 'trashed'", [$siteId]);
        return ['used_bytes' => $used, 'quota_bytes' => $q, 'percent' => $q > 0 ? round($used / $q * 100, 1) : 0, 'files' => $count];
    }

    public static function partPath(string $mediaId): string
    {
        $dir = (string) Env::get('TEMP_DIR', APP_ROOT . '/data/tmp');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir . '/upload-' . preg_replace('/[^A-Za-z0-9]/', '', $mediaId) . '.part';
    }

    private static function extFromMime(string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
            'application/pdf' => 'pdf',
            'video/mp4' => 'mp4',
            default => 'bin',
        };
    }
}

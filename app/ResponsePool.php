<?php
/**
 * 渔夫建站 · 媒体资产 + 动态暗响应
 *
 * 两件事：
 *   1) Asset        媒体资产（APK / 图片 / 视频 / 文件），站内 media 与外部镜像池统一收口；
 *   2) ResponsePool 投放位。一个投放位 = 兜底 + 若干响应组，命中后输出 download / html / image / video / redirect。
 *
 * 为什么要有兜底：条件永远可能全不命中（新地区、新机型、GeoIP 缺失），
 * 没兜底就是白屏 404，投放等于烧钱。兜底按权重轮换，保证任何访客都有东西可拿。
 *
 * 为什么地址要签名：/dl/{ref} 是公开入口，签了名才能防盗链、防被别人拿去做分发。
 */
declare(strict_types=1);

require_once __DIR__ . '/Risk.php';

final class Asset
{
    public const KINDS = ['apk', 'image', 'video', 'file'];
    public const STATUSES = ['active', 'disabled'];

    // ------------------------------------------------------------ 资产

    public static function create(string $siteId, array $in): array
    {
        $ref = trim((string) ($in['ref'] ?? ''));
        if ($ref === '') {
            $ref = 'asset-' . strtolower(substr(Str::shortuuid(), -8));
        }
        if (!preg_match('#^[A-Za-z0-9._-]{1,64}$#', $ref)) {
            throw new HttpError('资产 ref 只允许字母、数字与 . _ -', 422);
        }
        if (self::byRef($siteId, $ref) !== null) {
            throw new HttpError('资产 ref 已存在：' . $ref, 409);
        }
        $kind = strtolower(trim((string) ($in['kind'] ?? 'file')));
        if (!in_array($kind, self::KINDS, true)) {
            throw new HttpError('未知资产类型：' . $kind, 422);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('资产名称不能为空', 422);
        }
        $mediaId = ($in['media_id'] ?? null) ?: null;
        $external = ($in['external_url'] ?? null) ?: null;
        if ($mediaId === null && $external === null) {
            throw new HttpError('资产必须提供 media_id 或 external_url', 422);
        }
        $mime = (string) ($in['mime'] ?? '');
        $size = (int) ($in['size'] ?? 0);
        $sha = ($in['sha256'] ?? null) ?: null;
        if ($mediaId !== null) {
            $m = Db::one("SELECT * FROM media WHERE id = ? AND site_id = ? AND status = 'ready'", [$mediaId, $siteId]);
            if (!$m) {
                throw new HttpError('媒体不存在或不属于本站点', 404);
            }
            $mime = $mime !== '' ? $mime : (string) $m['mime'];
            $size = $size > 0 ? $size : (int) $m['size'];
            $sha = $sha ?? (($m['sha256'] ?? '') !== '' ? (string) $m['sha256'] : null);
        } else {
            if (!self::safeUrl($external)) {
                throw new HttpError('外部地址必须是 http(s) 链接', 422);
            }
        }

        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'entry_id' => ($in['entry_id'] ?? null) ?: null,
            'ref' => $ref,
            'kind' => $kind,
            'name' => mb_substr($name, 0, 120),
            'media_id' => $mediaId,
            'external_url' => $external,
            'mime' => $mime !== '' ? $mime : 'application/octet-stream',
            'size' => max(0, $size),
            'sha256' => $sha,
            'version_label' => ($in['version_label'] ?? null) ? mb_substr((string) $in['version_label'], 0, 40) : null,
            'status' => self::status((string) ($in['status'] ?? 'active')),
        ];
        Db::insert('media_assets', $row);
        return self::get($siteId, $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('资产不存在', 404);
        }
        $row = [];
        if (isset($in['name'])) {
            $name = trim((string) $in['name']);
            if ($name === '') {
                throw new HttpError('资产名称不能为空', 422);
            }
            $row['name'] = mb_substr($name, 0, 120);
        }
        if (isset($in['status'])) {
            $row['status'] = self::status((string) $in['status']);
        }
        if (isset($in['external_url'])) {
            $url = (string) $in['external_url'];
            if ($url !== '' && !self::safeUrl($url)) {
                throw new HttpError('外部地址必须是 http(s) 链接', 422);
            }
            $row['external_url'] = $url !== '' ? $url : null;
        }
        if (isset($in['version_label'])) {
            $row['version_label'] = mb_substr((string) $in['version_label'], 0, 40);
        }
        if ($row === []) {
            return $cur;
        }
        Db::update('media_assets', $row, 'id = :wid AND site_id = :wsite', ['wid' => $id, 'wsite' => $siteId]);
        return self::get($siteId, $id) ?? $cur;
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM media_assets WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    public static function byRef(string $siteId, string $ref): ?array
    {
        return Db::one('SELECT * FROM media_assets WHERE ref = ? AND site_id = ? AND deleted_at IS NULL', [$ref, $siteId]);
    }

    /**
     * 按语言取媒体版本：命中该 lang 版（locale）→ 回落默认版（locale NULL）→ 回落该 ref 任意 active 版。
     * $locale 为空则直接按默认版取（兼容旧调用，行为同 byRef）。
     */
    public static function byRefLocale(string $siteId, string $ref, string $locale = ''): ?array
    {
        if ($locale === '') {
            return self::byRef($siteId, $ref);
        }
        $hit = Db::one(
            'SELECT * FROM media_assets WHERE site_id=? AND ref=? AND lower(locale)=? AND status=? AND deleted_at IS NULL LIMIT 1',
            [$siteId, $ref, strtolower($locale), 'active']
        );
        if ($hit) {
            return $hit;
        }
        // 回落默认版
        return Db::one(
            'SELECT * FROM media_assets WHERE site_id=? AND ref=? AND locale IS NULL AND status=? AND deleted_at IS NULL LIMIT 1',
            [$siteId, $ref, 'active']
        );
    }

    public static function listOf(string $siteId, ?string $kind = null, ?string $locale = null): array
    {
        if ($locale !== null && $locale !== '') {
            $rows = Db::all(
                'SELECT * FROM media_assets WHERE site_id = ? AND locale = ? AND deleted_at IS NULL ORDER BY created_at DESC',
                [$siteId, $locale]
            );
            if ($kind !== null && $kind !== '') {
                return array_values(array_filter($rows, static fn($r): bool => (string) ($r['kind'] ?? '') === $kind));
            }
            return $rows;
        }
        if ($kind !== null && $kind !== '') {
            return Db::all(
                'SELECT * FROM media_assets WHERE site_id = ? AND kind = ? AND deleted_at IS NULL ORDER BY created_at DESC',
                [$siteId, $kind]
            );
        }
        return Db::all('SELECT * FROM media_assets WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC', [$siteId]);
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::q('UPDATE media_assets SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
    }

    // ------------------------------------------------------------ 镜像池

    public static function addMirror(string $siteId, string $assetId, string $url, int $weight = 100): array
    {
        $asset = self::get($siteId, $assetId);
        if ($asset === null) {
            throw new HttpError('资产不存在', 404);
        }
        $url = trim($url);
        if (!self::safeUrl($url)) {
            throw new HttpError('镜像地址必须是 http(s) 链接', 422);
        }
        $exists = Db::one('SELECT id FROM media_mirrors WHERE asset_id = ? AND url = ?', [$assetId, $url]);
        if ($exists) {
            throw new HttpError('该镜像已存在', 409);
        }
        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'asset_id' => $assetId,
            'url' => $url,
            'weight' => max(1, min(1000, $weight)),
            'status' => 'active',
            'fail_count' => 0,
        ];
        Db::insert('media_mirrors', $row);
        return Db::one('SELECT * FROM media_mirrors WHERE id = ?', [$row['id']]) ?? $row;
    }

    /** @return array<int,array> */
    public static function mirrors(string $assetId, bool $onlyActive = true): array
    {
        $sql = 'SELECT * FROM media_mirrors WHERE asset_id = ?';
        if ($onlyActive) {
            $sql .= " AND status = 'active'";
        }
        $sql .= ' ORDER BY weight DESC, created_at ASC';
        return Db::all($sql, [$assetId]);
    }

    /**
     * 加权轮换：同一个 bucket（访客指纹）永远拿到同一个镜像，
     * 免得用户点两次下载跳到两个不同域名，看起来像钓鱼站。
     */
    public static function pickMirror(array $mirrors, string $bucket, string $assetId = ''): ?array
    {
        $list = [];
        $total = 0;
        foreach ($mirrors as $m) {
            if ((string) ($m['status'] ?? '') !== 'active') {
                continue;
            }
            $w = max(1, (int) ($m['weight'] ?? 100));
            $list[] = [$m, $w];
            $total += $w;
        }
        if ($list === [] || $total <= 0) {
            return null;
        }
        $seed = (int) (hexdec(substr(hash('sha256', $bucket . '|' . $assetId), 0, 8)) % $total);
        $acc = 0;
        foreach ($list as [$m, $w]) {
            $acc += $w;
            if ($seed < $acc) {
                return $m;
            }
        }
        return $list[0][0];
    }

    public static function markFail(string $mirrorId): void
    {
        try {
            Db::q('UPDATE media_mirrors SET fail_count = fail_count + 1, updated_at = ? WHERE id = ?', [Str::now(), $mirrorId]);
            Db::q("UPDATE media_mirrors SET status = 'broken' WHERE id = ? AND fail_count >= 3 AND status = 'active'", [$mirrorId]);
        } catch (Throwable $e) {
            Log::error('mirror_fail_mark_failed', ['msg' => $e->getMessage()]);
        }
    }

    public static function markOk(string $mirrorId): void
    {
        try {
            Db::q("UPDATE media_mirrors SET fail_count = 0, last_ok_at = ?, status = CASE WHEN status = 'broken' THEN 'active' ELSE status END, updated_at = ? WHERE id = ?", [Str::now(), Str::now(), $mirrorId]);
        } catch (Throwable $e) {
            Log::error('mirror_ok_mark_failed', ['msg' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------ 签名与落地地址

    /** 对外入口一律走签名地址，真实地址不落到 HTML 里 */
    public static function publicUrl(array $asset, string $bucket = '', int $ttl = 3600): string
    {
        $exp = time() + max(60, min(86400, $ttl));
        $sig = hash_hmac('sha256', 'dl|' . (string) $asset['site_id'] . '|' . (string) $asset['ref'] . '|' . $exp, self::secret());
        return '/dl/' . rawurlencode((string) $asset['ref']) . '?e=' . $exp . '&s=' . substr($sig, 0, 32);
    }

    public static function verify(string $siteId, string $ref, string $exp, string $sig): bool
    {
        if ($exp === '' || $sig === '' || !ctype_digit($exp)) {
            return false;
        }
        if ((int) $exp < time()) {
            return false;
        }
        $want = substr(hash_hmac('sha256', 'dl|' . $siteId . '|' . $ref . '|' . $exp, self::secret()), 0, 32);
        return hash_equals($want, $sig);
    }

    /** 真实落地地址：优先镜像池，其次站内媒体，最后外链 */
    public static function targetUrl(array $asset, string $bucket = ''): string
    {
        $mirrors = self::mirrors((string) $asset['id']);
        if ($mirrors !== []) {
            $m = self::pickMirror($mirrors, $bucket, (string) $asset['id']);
            if ($m !== null) {
                return (string) $m['url'];
            }
        }
        $mediaId = (string) ($asset['media_id'] ?? '');
        if ($mediaId !== '') {
            return '/media/' . rawurlencode($mediaId) . '/file';
        }
        $url = (string) ($asset['external_url'] ?? '');
        if ($url !== '') {
            return $url;
        }
        throw new HttpError('资产没有可用地址', 404);
    }

    public static function status(string $s): string
    {
        $s = strtolower(trim($s));
        return in_array($s, self::STATUSES, true) ? $s : 'active';
    }

    public static function safeUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        return $host !== '';
    }

    private static function secret(): string
    {
        $s = (string) (Env::get('APP_SECRET') ?? '');
        return $s !== '' ? $s : 'anglersites-local-secret';
    }
}

final class ResponsePool
{
    public const TYPES = ['download', 'html', 'image', 'video', 'redirect'];
    public const STATUSES = ['draft', 'active', 'paused'];

    // ------------------------------------------------------------ 槽

    public static function slotCreate(string $siteId, array $in): array
    {
        $ref = trim((string) ($in['ref'] ?? ''));
        if ($ref === '') {
            $ref = 'r-' . strtolower(substr(Str::shortuuid(), -8));
        }
        if (!preg_match('#^[A-Za-z0-9._-]{1,64}$#', $ref)) {
            throw new HttpError('响应槽 ref 只允许字母、数字与 . _ -', 422);
        }
        if (self::slot($siteId, $ref) !== null) {
            throw new HttpError('响应槽已存在：' . $ref, 409);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('响应槽名称不能为空', 422);
        }
        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'ref' => $ref,
            'name' => mb_substr($name, 0, 120),
            'status' => in_array((string) ($in['status'] ?? 'active'), ['active', 'paused'], true) ? (string) ($in['status'] ?? 'active') : 'active',
            'note' => ($in['note'] ?? null) ? mb_substr((string) $in['note'], 0, 255) : null,
        ];
        Db::insert('response_slots', $row);
        return self::slot($siteId, $ref) ?? $row;
    }

    public static function slot(string $siteId, string $ref): ?array
    {
        return Db::one('SELECT * FROM response_slots WHERE site_id = ? AND ref = ? AND deleted_at IS NULL', [$siteId, $ref]);
    }

    /** @return array<int,array> */
    public static function slots(string $siteId): array
    {
        return Db::all('SELECT * FROM response_slots WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC', [$siteId]);
    }

    /**
     * 槽级防飘设置：cookie 是主锚点，必须排第一；其它维度只在 cookie 拿不到时才降级启用。
     * @param array<int,string> $seeds
     */
    public static function slotSeed(string $siteId, string $ref, array $seeds): array
    {
        $slot = self::slot($siteId, $ref);
        if ($slot === null) {
            throw new HttpError('响应槽不存在：' . $ref, 404);
        }
        $clean = [];
        foreach ($seeds as $d) {
            $d = strtolower(trim((string) $d));
            if (in_array($d, Doppelganger::SEEDS, true) && !in_array($d, $clean, true)) {
                $clean[] = $d;
            }
        }
        if (in_array('cookie', $clean, true)) {
            $rest = array_values(array_filter($clean, static fn(string $d): bool => $d !== 'cookie'));
            $clean = array_merge(['cookie'], $rest);
        }
        if ($clean === []) {
            $clean = ['cookie'];
        }
        Db::update('response_slots', ['seed_json' => json_encode($clean, JSON_UNESCAPED_UNICODE)], 'id = :id', ['id' => (string) $slot['id']]);
        return self::slot($siteId, $ref) ?? $slot;
    }

    // ------------------------------------------------------------ 响应条目

    /**
     * 校验分身血缘：只允许「本体 ← 分身」一层，同投放位、不能自指、分身不能再当本体。
     */
    public static function parentOf(string $siteId, string $parentId, string $slotId): string
    {
        $parentId = trim($parentId);
        if ($parentId === '') {
            return '';
        }
        $p = self::get($siteId, $parentId);
        if ($p === null || (string) $p['slot_id'] !== $slotId) {
            throw new HttpError('本体不存在，或不在同一个投放位里', 422);
        }
        if (trim((string) ($p['parent_id'] ?? '')) !== '') {
            throw new HttpError('分身不能再派生分身，只支持一层', 422);
        }
        return $parentId;
    }

    public static function create(string $siteId, array $in): array
    {
        $slotRef = (string) ($in['slot'] ?? '');
        if ($slotRef === '') {
            throw new HttpError('必须指定响应槽 --slot', 422);
        }
        $slot = self::slot($siteId, $slotRef);
        if ($slot === null) {
            throw new HttpError('响应槽不存在：' . $slotRef, 404);
        }
        $type = strtolower(trim((string) ($in['type'] ?? 'html')));
        if (!in_array($type, self::TYPES, true)) {
            throw new HttpError('未知响应类型：' . $type, 422);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('响应名称不能为空', 422);
        }
        $isFallback = (int) ($in['is_fallback'] ?? 0) === 1 ? 1 : 0;
        $conds = self::decodeJson($in['conditions_json'] ?? '{"all":[]}', '条件表达式');
        if ($isFallback === 1) {
            $conds = ['all' => []];
        }
        self::assertConditions($conds);
        $payload = self::decodeJson($in['payload_json'] ?? '{}', '响应载荷');
        self::assertPayload($siteId, $type, $payload);

        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'slot_id' => (string) $slot['id'],
            'group_key' => self::groupKey((string) ($in['group_key'] ?? '')),
            'type' => $type,
            'name' => mb_substr($name, 0, 120),
            'priority' => max(-1000, min(1000, (int) ($in['priority'] ?? 100))),
            'status' => self::status((string) ($in['status'] ?? 'draft')),
            'is_fallback' => $isFallback,
            'weight' => max(1, min(1000, (int) ($in['weight'] ?? 100))),
            'conditions_json' => self::json($conds),
            'payload_json' => self::json($payload),
            // 分身血缘：空=本体，非空=某本体的分身（只支持一层）
            'parent_id' => self::parentOf($siteId, (string) ($in['parent_id'] ?? ''), (string) $slot['id']),
            'hit_count' => 0,
        ];
        Db::insert('responses', $row);
        return self::get($siteId, $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('响应不存在', 404);
        }
        $row = [];
        if (isset($in['parent_id'])) {
            $pid = self::parentOf($siteId, (string) $in['parent_id'], (string) $cur['slot_id']);
            if ($pid === $id) {
                throw new HttpError('分身不能以自己为本体', 422);
            }
            $row['parent_id'] = $pid;
        }
        if (isset($in['name'])) {
            $name = trim((string) $in['name']);
            if ($name === '') {
                throw new HttpError('响应名称不能为空', 422);
            }
            $row['name'] = mb_substr($name, 0, 120);
        }
        if (isset($in['status'])) {
            $row['status'] = self::status((string) $in['status']);
        }
        if (isset($in['group_key'])) {
            $row['group_key'] = self::groupKey((string) $in['group_key']);
        }
        if (isset($in['priority'])) {
            $row['priority'] = max(-1000, min(1000, (int) $in['priority']));
        }
        if (isset($in['weight'])) {
            $row['weight'] = max(1, min(1000, (int) $in['weight']));
        }
        if (isset($in['is_fallback'])) {
            $row['is_fallback'] = (int) $in['is_fallback'] === 1 ? 1 : 0;
            if ($row['is_fallback'] === 1) {
                $row['conditions_json'] = '{"all":[]}';
            }
        }
        if (isset($in['conditions_json']) && !(isset($row['is_fallback']) && $row['is_fallback'] === 1)) {
            $conds = self::decodeJson($in['conditions_json'], '条件表达式');
            self::assertConditions($conds);
            $row['conditions_json'] = self::json($conds);
        }
        if (isset($in['payload_json'])) {
            $payload = self::decodeJson($in['payload_json'], '响应载荷');
            self::assertPayload($siteId, (string) ($cur['type'] ?? 'html'), $payload);
            $row['payload_json'] = self::json($payload);
        }
        if ($row === []) {
            return $cur;
        }
        Db::update('responses', $row, 'id = :wid AND site_id = :wsite', ['wid' => $id, 'wsite' => $siteId]);
        return self::get($siteId, $id) ?? $cur;
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM responses WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    /** @return array<int,array> */
    public static function listOf(string $siteId, string $slotId): array
    {
        return Db::all(
            'SELECT * FROM responses WHERE site_id = ? AND slot_id = ? AND deleted_at IS NULL ORDER BY is_fallback ASC, priority DESC, created_at ASC',
            [$siteId, $slotId]
        );
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::q('UPDATE responses SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
        // 分身下线后，粘在它身上的访客下次访问会自动重挑，不会一直撞空
        Doppelganger::unbind($id);
    }

    // ------------------------------------------------------------ 解析：条件池 → 兜底池

    /**
     * 分组解析：多个条件过滤池按组优先级竞争，组内按权重轮换选一条，全部落空再走兜底池。
     *
     * @return array{0:?array,1:string}  [命中条目, conditional|fallback|none]
     */
    /**
     * 决策链：粘性绑定 → 池门禁 → 分身条件 → 池间排序 → 池内 policy 取人 → 兜底 → 无。
     *
     * 防飘的第一层是粘性绑定：同一 dfid 上次拿了哪个分身，这次还拿哪个，
     * 连权重和池结构变了都不跳。只有绑定缺席或该分身失效，才按种子重算。
     */
    public static function resolve(string $siteId, string $slotId, array $ctx, bool $sticky = true): array
    {
        $rows = Db::all(
            "SELECT * FROM responses WHERE site_id = ? AND slot_id = ? AND status = 'active' AND deleted_at IS NULL
             ORDER BY priority DESC, created_at ASC",
            [$siteId, $slotId]
        );
        if ($rows === []) {
            return [null, 'none'];
        }
        $groups = self::groups($slotId);
        $slot = Db::one('SELECT * FROM response_slots WHERE id = ?', [$slotId]) ?? [];
        $seed = Doppelganger::seedOf($ctx, Doppelganger::seedsOf($slot));
        $bucket = (string) $seed['seed'];
        $ctx['seed_source'] = $seed['source'];
        $ctx['seed_degraded'] = $seed['degraded'];

        // 第一层：粘性绑定。老访客沿用上次的分身，前提是它还在跑、没熔断、条件仍成立。
        $stickyKey = '';
        if ($sticky) {
            $stickyKey = trim((string) ($ctx['dfid'] ?? ''));
            if ($stickyKey === '') {
                $stickyKey = Doppelganger::stickyId();
            }
            $boundId = Doppelganger::recall($slotId, $stickyKey);
            if ($boundId !== null) {
                foreach ($rows as $r) {
                    if ((string) $r['id'] !== $boundId) {
                        continue;
                    }
                    if (!Doppelganger::healthy($r)) {
                        break;
                    }
                    if ((int) ($r['is_fallback'] ?? 0) === 1) {
                        return [$r, 'fallback'];
                    }
                    $key = self::groupKeyOf($r);
                    if (!self::groupOpen($groups, $key, $ctx)) {
                        break;
                    }
                    if (!Conditions::matches(self::conditions($r), $ctx)) {
                        break;
                    }
                    return [$r, 'conditional'];
                }
            }
        }

        $fallbacks = [];
        $pools = [];
        foreach ($rows as $r) {
            if ((int) ($r['is_fallback'] ?? 0) === 1) {
                $fallbacks[] = $r;
                continue;
            }
            $key = self::groupKeyOf($r);
            if (!self::groupOpen($groups, $key, $ctx)) {
                continue;
            }
            if (Conditions::matches(self::conditions($r), $ctx)) {
                $pools[$key][] = $r;
            }
        }
        $order = array_keys($pools);
        if ($order !== []) {
            usort($order, static function (string $a, string $b) use ($groups, $pools): int {
                $ra = self::groupRank($groups, $a, $pools[$a]);
                $rb = self::groupRank($groups, $b, $pools[$b]);
                return $rb <=> $ra ?: strcmp($a, $b);
            });
            foreach ($order as $key) {
                $policy = Doppelganger::policyOf($groups[$key] ?? []);
                $pick = Doppelganger::pick($pools[$key], $bucket, $policy);
                if ($pick !== null) {
                    Doppelganger::bind($siteId, $slotId, $stickyKey, (string) $pick['id']);
                    return [$pick, 'conditional'];
                }
            }
        }
        $pick = Doppelganger::pick($fallbacks, $bucket, 'weighted');
        if ($pick !== null) {
            Doppelganger::bind($siteId, $slotId, $stickyKey, (string) $pick['id']);
            return [$pick, 'fallback'];
        }
        return [null, 'none'];
    }

    // ------------------------------------------------------------ 分组元信息

    /** @return array<string,array> group_key => 组记录 */
    public static function groups(string $slotId): array
    {
        $rows = Db::all(
            'SELECT * FROM response_groups WHERE slot_id = ? AND deleted_at IS NULL ORDER BY priority DESC',
            [$slotId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['group_key']] = $r;
        }
        return $out;
    }

    public static function groupSave(string $siteId, string $slotId, string $key, array $in): array
    {
        $slot = Db::one('SELECT * FROM response_slots WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$slotId, $siteId]);
        if ($slot === null) {
            throw new HttpError('响应槽不存在', 404);
        }
        $key = self::groupKey($key);
        if ($key === '') {
            throw new HttpError('响应分组标识不能为空', 422);
        }
        $conds = self::decodeJson($in['conditions_json'] ?? '{"all":[]}', '分组条件');
        self::assertConditions($conds);
        $cur = Db::one(
            'SELECT * FROM response_groups WHERE slot_id = ? AND group_key = ? AND deleted_at IS NULL',
            [$slotId, $key]
        );
        $status = (string) ($in['status'] ?? 'active');
        $row = [
            'name' => mb_substr(trim((string) ($in['name'] ?? $key)), 0, 120),
            'priority' => max(-1000, min(1000, (int) ($in['priority'] ?? 100))),
            'conditions_json' => self::json($conds),
            'status' => in_array($status, ['active', 'paused'], true) ? $status : 'active',
            // 池内调度策略：weighted 稳定权重 / failover 主备 / least_fail 失败少优先 / random 仅测试
            'policy' => Doppelganger::policyOf(['policy' => $in['policy'] ?? 'weighted']),
            'note' => ($in['note'] ?? null) ? mb_substr((string) $in['note'], 0, 255) : null,
        ];
        if ($cur === null) {
            $row['id'] = Str::shortuuid();
            $row['site_id'] = $siteId;
            $row['slot_id'] = $slotId;
            $row['group_key'] = $key;
            Db::insert('response_groups', $row);
            return Db::one('SELECT * FROM response_groups WHERE id = ?', [$row['id']]) ?? $row;
        }
        Db::update('response_groups', $row, 'id = :wid', ['wid' => (string) $cur['id']]);
        return Db::one('SELECT * FROM response_groups WHERE id = ?', [(string) $cur['id']]) ?? $cur;
    }

    public static function groupRemove(string $siteId, string $slotId, string $key): void
    {
        Db::q(
            'UPDATE response_groups SET deleted_at = ? WHERE site_id = ? AND slot_id = ? AND group_key = ? AND deleted_at IS NULL',
            [Str::now(), $siteId, $slotId, $key]
        );
    }

    private static function groupOpen(array $groups, string $key, array $ctx): bool
    {
        $g = $groups[$key] ?? null;
        if ($g === null) {
            return true;
        }
        if ((string) ($g['status'] ?? 'active') !== 'active') {
            return false;
        }
        return Conditions::matches(self::conditions($g), $ctx);
    }

    /** 组优先级：登记过的组用组自己的 priority，未登记的组退回组内最高条目优先级 */
    private static function groupRank(array $groups, string $key, array $rows): int
    {
        $g = $groups[$key] ?? null;
        if ($g !== null) {
            return (int) ($g['priority'] ?? 100);
        }
        return (int) ($rows[0]['priority'] ?? 0);
    }

    private static function groupKeyOf(array $row): string
    {
        $k = strtolower(trim((string) ($row['group_key'] ?? '')));
        return $k === '' ? 'default' : $k;
    }

    private static function groupKey(string $key): string
    {
        $key = strtolower(trim($key));
        if ($key === '') {
            return '';
        }
        if (!preg_match('#^[a-z0-9._-]{1,32}$#', $key)) {
            throw new HttpError('响应分组标识只允许小写字母、数字与 . _ -（最多 32 位）', 422);
        }
        return $key;
    }

    /** 命令行的 test 子命令用：把每条条件都解释一遍 */
    public static function explain(string $siteId, string $slotId, array $ctx): array
    {
        $rows = Db::all(
            "SELECT * FROM responses WHERE site_id = ? AND slot_id = ? AND deleted_at IS NULL
             ORDER BY is_fallback ASC, priority DESC, created_at ASC",
            [$siteId, $slotId]
        );
        $out = [];
        $groups = self::groups($slotId);
        foreach ($rows as $r) {
            $conds = self::conditions($r);
            $key = self::groupKeyOf($r);
            $g = $groups[$key] ?? null;
            // 响应组的门禁单独列出来，不然"响应没生效"看不出是组条件没过还是分身条件没过
            $open = self::groupOpen($groups, $key, $ctx);
            $self = (string) $r['status'] === 'active' && Conditions::matches($conds, $ctx);
            $out[] = [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
                'type' => (string) $r['type'],
                'status' => (string) $r['status'],
                'is_fallback' => (int) $r['is_fallback'] === 1,
                'priority' => (int) $r['priority'],
                'group' => $key,
                'group_exists' => $g !== null,
                'group_status' => (string) ($g['status'] ?? ''),
                'group_open' => $open,
                'group_policy' => Doppelganger::policyOf($g ?? []),
                'parent_id' => (string) ($r['parent_id'] ?? ''),
                'matched' => (int) $r['is_fallback'] === 0 && Conditions::matches($conds, $ctx),
                'hit' => (int) $r['is_fallback'] === 0 && $open && $self,
                'explain' => Conditions::explain($conds, $ctx),
                'group_explain' => $g === null ? [] : Conditions::explain(self::conditions($g), $ctx),
            ];
        }
        return $out;
    }

    private static function pickWeighted(array $rows, string $bucket): ?array
    {
        return Doppelganger::pickWeighted($rows, $bucket);
    }

    // ------------------------------------------------------------ 对外分发

    public static function dispatch(array $site, string $ref): never
    {
        $siteId = (string) $site['id'];
        $path = Req::path();
        $slot = self::slot($siteId, $ref);
        if ($slot === null || (string) $slot['status'] !== 'active') {
            self::notFound();
        }

        // 暗响应不能成为绕过合规门禁的后门：先过站点级门禁，再谈响应内容
        $geo = Geo::locate();
        $d = Gate::forSite($site, $geo);
        if ((string) $d['decision'] !== 'allow' && !Gate::hasPass($site, $d)) {
            Gate::respond($site, $d, $path);
        }

        $ctx = Context::collect($site);
        [$resp, $source] = self::resolve($siteId, (string) $slot['id'], $ctx);
        if ($resp === null) {
            self::recordEvent($site, $slot, null, 'none', 404, $path, $ctx);
            self::notFound();
        }
        self::respond($site, $slot, $resp, $source, $ctx, $path);
    }

    /** /dl/{ref}：签名校验 + 302 到真实落地地址；记录站外下载事件并累加资产点击计数 */
    public static function download(array $site, string $ref): never
    {
        $siteId = (string) $site['id'];
        $exp = (string) (Req::query('e') ?? '');
        $sig = (string) (Req::query('s') ?? '');
        if (!Asset::verify($siteId, $ref, $exp, $sig)) {
            throw new HttpError('下载链接已失效，请回页面重新点击', 403);
        }
        $asset = Asset::byRef($siteId, $ref);
        if ($asset === null || (string) $asset['status'] !== 'active') {
            throw new HttpError('资源不存在', 404);
        }
        $ctx = Context::collect($site);
        $bucket = (string) ($ctx['bucket'] ?? '');
        $url = Asset::targetUrl($asset, $bucket);
        // 站外下载效果：记一条 download 事件（target_url = 解析后的站外目标），并累加资产点击计数
        $ctx['target_url'] = $url;
        $slotRow = Db::one("SELECT * FROM response_slots WHERE site_id = ? AND ref = 'dl' LIMIT 1", [$siteId]);
        self::recordEvent($site, $slotRow ?? ['id' => '', 'ref' => 'dl'], null, 'download', 302, '/dl/' . rawurlencode($ref), $ctx);
        try {
            Db::q('UPDATE media_assets SET click_count = click_count + 1 WHERE id = ? AND site_id = ?', [(string) $asset['id'], $siteId]);
        } catch (Throwable $e) {
            // 老库没跑 32 迁移时降级：不累加点击计数，但下载本身不受影响
            Log::warn('asset_click_count_failed', ['msg' => $e->getMessage()]);
        }
        Res::header('Cache-Control', 'no-store');
        Res::header('X-Asset', (string) $asset['ref']);
        Res::redirect($url, 302);
    }

    private static function respond(array $site, array $slot, array $resp, string $source, array $ctx, string $path, bool $preview = false): never
    {
        $type = (string) $resp['type'];
        $payload = json_decode((string) $resp['payload_json'], true);
        if (!is_array($payload)) {
            $payload = [];
        }
        $conditional = $source === 'conditional';

        if (!$preview) {
            self::logAnalytics($site, $slot, $resp, $source, $path);
        }

        Res::header('X-Response-Slot', (string) $slot['ref']);
        if ((string) ($resp['group_key'] ?? '') !== '') {
            Res::header('X-Response-Group', (string) $resp['group_key']);
        }
        if ($preview) {
            Res::header('X-Preview', '1');
        }
        Res::header('X-Response-Source', $source);
        Res::header('X-Response-Id', (string) $resp['id']);
        if ($conditional) {
            // 条件池的输出不入索引，也不许 CDN 缓存，否则会把定向内容泄给所有人
            Res::header('X-Robots-Tag', 'noindex, nofollow, noarchive');
            Res::header('Cache-Control', 'private, no-store, max-age=0');
        } else {
            Res::header('X-Robots-Tag', 'noindex');
            Res::header('Cache-Control', (string) ($payload['cache'] ?? 'public, max-age=300'));
        }
        if (isset($payload['headers']) && is_array($payload['headers'])) {
            foreach ($payload['headers'] as $k => $v) {
                if (is_string($k) && is_string($v) && $k !== '') {
                    Res::header($k, $v);
                }
            }
        }

        if (!$preview) {
            self::bump((string) $resp['id']);
        }
        $statusHint = (int) ($payload['status'] ?? 0);

        switch ($type) {
            case 'download':
                $asset = self::assetOf($site, $payload, (string) ($resp['site_id'] ?? ''));
                if ($asset === null) {
                    self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, 404, $path, $ctx);
                    throw new HttpError('响应未配置可用资产', 404);
                }
                // 站外目标：记录解析后的真实地址（镜像/媒体/外链），供站外效果统计
                $target = Asset::targetUrl($asset, (string) ($ctx['bucket'] ?? ''));
                if (str_starts_with($target, 'http://') || str_starts_with($target, 'https://')) {
                    $ctx['target_url'] = $target;
                }
                self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, 302, $path, $ctx);
                Res::redirect(Asset::publicUrl($asset, (string) ($ctx['bucket'] ?? '')), 302);
                // no break: never 返回

            case 'html':
                $html = (string) ($payload['html'] ?? '');
                if ($html === '') {
                    $html = '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>'
                        . Str::h((string) $resp['name']) . '</title><p></p>';
                }
                $status = $statusHint > 0 ? $statusHint : 200;
                if ($preview) {
                    $html = self::previewBanner($slot, $resp, $source) . $html;
                }
                self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, $status, $path, $ctx);
                Res::html($html, $status);

            case 'image':
            case 'video':
                $target = self::mediaTarget($site, $payload, (string) ($ctx['bucket'] ?? ''));
                if ($target === null) {
                    self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, 404, $path, $ctx);
                    throw new HttpError('响应未配置可用媒体', 404);
                }
                self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, 302, $path, $ctx);
                Res::redirect($target, 302);

            case 'redirect':
                $url = (string) ($payload['url'] ?? '');
                if (!Asset::safeUrl($url)) {
                    self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, 422, $path, $ctx);
                    throw new HttpError('响应目标地址非法', 422);
                }
                $status = $statusHint > 0 ? $statusHint : 302;
                // 站外跳转目标：记进事件 target_url，供站外效果统计
                $ctx['target_url'] = $url;
                self::recordEvent($site, $slot, $resp, $preview ? 'preview' : $source, $status, $path, $ctx);
                Res::redirect($url, $status);

            default:
                self::notFound();
        }
    }

    private static function assetOf(array $site, array $payload, string $siteId): ?array
    {
        $ref = (string) ($payload['asset'] ?? '');
        if ($ref !== '') {
            $asset = Asset::byRef($siteId, $ref);
            if ($asset !== null && (string) $asset['status'] === 'active') {
                return $asset;
            }
        }
        $url = (string) ($payload['url'] ?? '');
        if (Asset::safeUrl($url)) {
            return [
                'id' => 'inline-' . substr(hash('sha256', $url), 0, 12),
                'site_id' => $siteId,
                'ref' => (string) ($payload['asset'] ?? 'inline'),
                'status' => 'active',
                'media_id' => null,
                'external_url' => $url,
            ];
        }
        return null;
    }

    private static function mediaTarget(array $site, array $payload, string $bucket): ?string
    {
        $mediaId = (string) ($payload['media_id'] ?? '');
        if ($mediaId !== '') {
            $m = Db::one("SELECT id FROM media WHERE id = ? AND site_id = ? AND status = 'ready'", [$mediaId, (string) $site['id']]);
            if ($m) {
                return '/media/' . rawurlencode($mediaId) . '/file';
            }
        }
        $asset = self::assetOf($site, $payload, (string) $site['id']);
        if ($asset !== null) {
            if ((string) ($asset['media_id'] ?? '') !== '') {
                return '/media/' . rawurlencode((string) $asset['media_id']) . '/file';
            }
            return Asset::targetUrl($asset, $bucket);
        }
        $url = (string) ($payload['url'] ?? '');
        return Asset::safeUrl($url) ? $url : null;
    }

    private static function assertPayload(string $siteId, string $type, array $payload): void
    {
        $has = static fn(string $k): bool => isset($payload[$k]) && (string) $payload[$k] !== '';
        switch ($type) {
            case 'download':
                if (!$has('asset') && !$has('url')) {
                    throw new HttpError('下载型响应必须提供 asset 或 url', 422);
                }
                break;
            case 'html':
                if (!$has('html')) {
                    throw new HttpError('HTML 型响应必须提供 html', 422);
                }
                break;
            case 'image':
            case 'video':
                if (!$has('media_id') && !$has('asset') && !$has('url')) {
                    throw new HttpError('媒体型响应必须提供 media_id、asset 或 url', 422);
                }
                break;
            case 'redirect':
                if (!$has('url') || !Asset::safeUrl((string) $payload['url'])) {
                    throw new HttpError('跳转型响应必须提供合法的 http(s) url', 422);
                }
                break;
        }
        if (isset($payload['url']) && (string) $payload['url'] !== '' && !Asset::safeUrl((string) $payload['url'])) {
            throw new HttpError('url 必须是 http(s) 链接', 422);
        }
    }

    // ------------------------------------------------------------ 计数与流水

    public static function bump(string $id): void
    {
        if ((string) (Env::get('RESPONSE_COUNT_HITS') ?? '1') === '0') {
            return;
        }
        try {
            Db::q('UPDATE responses SET hit_count = hit_count + 1 WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            Log::error('response_hit_count_failed', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * 访问日志：/r/ 分发不走 PublicSite 的 track，这里单独记一条，
     * 带上本体/分身、响应组、兜底与命中条件，统计日志里可直接看。
     */
    private static function logAnalytics(array $site, array $slot, array $resp, string $source, string $path): void
    {
        if ((string) (Env::get('ANALYTICS_TRACK') ?? '1') === '0') {
            return;
        }
        try {
            $parentId = (string) ($resp['parent_id'] ?? '');
            $gkey = (string) ($resp['group_key'] ?? '');
            $conds = self::conditions($resp);
            $condText = is_array($conds) && ($conds['all'] ?? []) !== [] ? Conditions::toText($conds) : '';
            $rule = '投放位 ' . (string) ($slot['ref'] ?? '');
            if ($gkey !== '') {
                $rule .= ' · 响应组 ' . $gkey;
            }
            if ($source === 'fallback') {
                $rule .= ' · 兜底';
            }
            if ($condText !== '') {
                $rule .= ' · ' . $condText;
            }
            Analytics::collect([
                'path' => $path,
                'status' => 200,
                'referrer' => (string) (Req::header('referer') ?? ''),
            ], (string) $site['id'], [
                'variant_id' => (string) ($resp['id'] ?? ''),
                'variant_name' => (string) ($resp['name'] ?? ''),
                'variant_role' => $parentId === '' ? 'origin' : 'derivative',
                'variant_source' => $source,
                'rule_key' => $source === 'fallback' ? 'fallback' : $gkey,
                'rule_text' => $rule,
            ]);
        } catch (Throwable $e) {
            Log::warn('analytics_response_log_failed', ['msg' => $e->getMessage()]);
        }
    }

    private static function recordEvent(array $site, array $slot, ?array $resp, string $decision, int $status, string $path, array $ctx): void
    {
        if ((string) (Env::get('RESPONSE_LOG_EVENTS') ?? '1') === '0') {
            return;
        }
        try {
            $bot = Context::bot();
            // 风险分只落流水，供统计剔除与排查；不进条件系统，不影响任何内容选择
            $risk = Risk::evaluate($bot);
            // 增强列：log 标签（站点可配 ads_log_tag）+ referer；快照关联由 $ctx 传入（page=element_revisions.id / asset=media_assets.id）
            $snapshot = is_array($ctx['snapshot'] ?? null) ? $ctx['snapshot'] : [];
            $logTag = trim((string) ($ctx['log_tag'] ?? (string) (Settings::all((string) $site['id'])['ads_log_tag'] ?? ''))) !== ''
                ? trim((string) ($ctx['log_tag'] ?? ''))
                : (trim((string) (Settings::all((string) $site['id'])['ads_log_tag'] ?? '')) !== '' ? trim((string) Settings::all((string) $site['id'])['ads_log_tag']) : '');
            $referer = trim((string) (Req::header('referer') ?? ''));
            // 广告归因 + 站外目标：utm/click_id 取请求 Context（一次请求只算一次）
            $ctxClickIds = is_array($ctx['click_ids'] ?? null) ? $ctx['click_ids'] : [];
            $clickIdVals = $ctxClickIds === [] ? null : self::clickIdValuesOf($ctxClickIds);
            $row = [
                'id' => Str::shortuuid(),
                'site_id' => (string) $site['id'],
                'slot_id' => (string) ($slot['id'] ?? ''),
                'response_id' => $resp !== null ? (string) ($resp['id'] ?? '') : null,
                'type' => $resp !== null ? (string) ($resp['type'] ?? '') : '',
                'decision' => $decision,
                'status' => $status,
                'path' => mb_substr($path, 0, 255),
                'country' => (string) ($ctx['country'] ?? ''),
                'region' => (string) ($ctx['region'] ?? ''),
                'device' => (string) ($ctx['device'] ?? ''),
                'browser_env' => trim((string) ($ctx['os'] ?? '') . '/' . (string) ($ctx['browser'] ?? ''), '/'),
                'ip_hash' => self::ipHash(),
                'day' => Str::day(),
                // 机器判定只落流水，供统计剔除与排查；不参与任何内容选择
                'bot_kind' => (string) $bot['kind'],
                'bot_score' => (int) $bot['score'],
                'bot_reason' => mb_substr(implode(',', (array) $bot['reasons']), 0, 255),
                'bot_platform' => (string) ($bot['platform'] ?? ''),
                'risk_score' => (int) $risk['score'],
                'risk_band' => (string) $risk['band'],
                'risk_parts' => mb_substr(self::json($risk['parts']), 0, 255),
                'fp_weak' => (string) $risk['fp_weak'],
                'log_tag' => $logTag,
                'referer' => $referer !== '' ? mb_substr($referer, 0, 1000) : null,
                'is_snapshot' => $snapshot !== [] ? 1 : 0,
                'snapshot_id' => $snapshot !== [] ? trim((string) ($snapshot['id'] ?? '')) : null,
                'snapshot_type' => $snapshot !== [] ? trim((string) ($snapshot['type'] ?? '')) : null,
                // 广告归因维度（32 迁移）：utm_medium/utm_campaign/click_id 值 + 流源平台
                'utm_medium' => (string) ($ctx['utm_medium'] ?? '') !== '' ? mb_substr((string) $ctx['utm_medium'], 0, 100) : null,
                'utm_campaign' => (string) ($ctx['utm_campaign'] ?? '') !== '' ? mb_substr((string) $ctx['utm_campaign'], 0, 100) : null,
                'click_id' => $clickIdVals,
                'source_platform' => (string) ($ctx['source_platform'] ?? '') !== '' ? mb_substr((string) $ctx['source_platform'], 0, 40) : null,
                'target_url' => $ctx['target_url'] ?? null,
            ];
            try {
                Db::insert('response_events', $row);
            } catch (Throwable $e) {
                // 老库还没跑 008/31 迁移时降级：宁可丢观测/增强列，也不能把事件本身丢了
                foreach (['bot_kind', 'bot_score', 'bot_reason', 'bot_platform', 'risk_score', 'risk_band', 'risk_parts', 'fp_weak', 'log_tag', 'referer', 'is_snapshot', 'snapshot_id', 'snapshot_type', 'utm_medium', 'utm_campaign', 'click_id', 'source_platform', 'target_url'] as $k) {
                    unset($row[$k]);
                }
                Db::insert('response_events', $row);
                Log::warn('response_event_bot_columns_missing', ['msg' => $e->getMessage()]);
            }
        } catch (Throwable $e) {
            Log::error('response_event_failed', ['msg' => $e->getMessage()]);
        }
    }

    /** IP 只留摘要，不存明文；换密钥即失效 */
    public static function ipHash(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return '';
        }
        return substr(hash_hmac('sha256', $ip, (string) (Env::get('APP_SECRET') ?: 'anglersites')), 0, 32);
    }

    /** click-id 值落库：gclid=xxx; fbclid=yyy（URL 编码，≤500 字符，可查询） */
    private static function clickIdValuesOf(array $clickIds): ?string
    {
        if ($clickIds === []) {
            return null;
        }
        $parts = [];
        foreach ($clickIds as $k => $v) {
            $parts[] = $k . '=' . rawurlencode((string) $v);
        }
        $s = implode(';', $parts);
        return strlen($s) <= 500 ? $s : substr($s, 0, 500);
    }

    /**
     * 最近事件流水。
     *
     * $onlyHuman = true 时只看真人流量，也就是报表默认口径；
     * 排查问题（谁在扫站、平台什么时候来抓）时传 false 看全量。
     */
    public static function recentEvents(string $siteId, int $limit = 30, bool $onlyHuman = false): array
    {
        if ($onlyHuman) {
            return Db::all(
                "SELECT * FROM response_events WHERE site_id = ? AND bot_kind = 'human' ORDER BY created_at DESC LIMIT ?",
                [$siteId, $limit]
            );
        }
        return Db::all('SELECT * FROM response_events WHERE site_id = ? ORDER BY created_at DESC LIMIT ?', [$siteId, $limit]);
    }

    /**
     * 流量构成：最近 N 天里，真人多少、机器多少、分别是哪些。
     *
     * 专门服务"剔除机器流量"这件事：
     *   human    真人访问
     *   machine  全部机器流量合计
     *   kinds    各档位明细
     *   platforms 平台抓取明细（含最近一次来抓的时间）
     *
     * @return array{site:string,days:int,total:int,human:int,machine:int,human_ratio:float,kinds:array<string,int>,platforms:array<string,array{count:int,last:string}>}
     */
    public static function botStats(string $siteId, int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $since = gmdate('Y-m-d', time() - ($days - 1) * 86400);
        $rows = Db::all(
            'SELECT bot_kind, bot_platform, COUNT(*) AS n, MAX(created_at) AS last_at
               FROM response_events
              WHERE site_id = ? AND day >= ?
              GROUP BY bot_kind, bot_platform',
            [$siteId, $since]
        );

        $kinds = [];
        $platforms = [];
        $total = 0;
        $human = 0;
        foreach ($rows as $r) {
            $kind = (string) ($r['bot_kind'] ?? '');
            // 迁移前的老数据没有档位，按"未判定"单列，不要偷偷算进真人里
            if ($kind === '') {
                $kind = 'unknown';
            }
            $n = (int) ($r['n'] ?? 0);
            $total += $n;
            if ($kind === 'human') {
                $human += $n;
            }
            $kinds[$kind] = ($kinds[$kind] ?? 0) + $n;

            $pf = (string) ($r['bot_platform'] ?? '');
            if ($pf !== '') {
                $cur = $platforms[$pf] ?? ['count' => 0, 'last' => ''];
                $cur['count'] += $n;
                $last = (string) ($r['last_at'] ?? '');
                if ($last > $cur['last']) {
                    $cur['last'] = $last;
                }
                $platforms[$pf] = $cur;
            }
        }
        arsort($kinds);
        arsort($platforms);

        return [
            'site' => $siteId,
            'days' => $days,
            'total' => $total,
            'human' => $human,
            'machine' => $total - $human,
            'human_ratio' => $total > 0 ? round($human / $total, 4) : 0.0,
            'kinds' => $kinds,
            'platforms' => $platforms,
        ];
    }

    /**
     * 官方 / 审核相关抓取观察：把各平台抓取方的来访次数与最近时间单列出来。
     *
     * 只做观测：数据来自响应流水里的 bot_kind / bot_platform（Bot 判定），
     * 不参与任何内容分发。审核页与用户页必须一致，这里只帮你「知道谁来过」。
     *
     * @return array{days:int,total:int,human:int,machine:int,human_ratio:float,official:array<string,array{label:string,count:int,last:string}>,review_relevant:array<string,array{label:string,count:int,last:string}>,note:string}
     */
    public static function crawlerWatch(string $siteId, int $days = 7): array
    {
        $s = self::botStats($siteId, $days);
        $labels = [
            'google' => 'Google（含 Googlebot / AdsBot / 审核抓取）',
            'bing' => 'Bing',
            'yandex' => 'Yandex',
            'baidu' => '百度',
            'duckduckgo' => 'DuckDuckGo',
            'apple' => 'Apple',
            'bytedance' => '字节 / ByteDance',
            'cn_search' => '国内搜索（搜狗 / 360 / 神马）',
            'meta' => 'Meta（外部链接预览 / 审核抓取）',
            'twitter' => 'Twitter / X',
            'linkedin' => 'LinkedIn',
            'slack' => 'Slack',
            'telegram' => 'Telegram',
            'whatsapp' => 'WhatsApp',
            'discord' => 'Discord',
            'pinterest' => 'Pinterest',
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'seo_tool' => 'SEO 工具',
            'amazon' => 'Amazon',
            'monitor' => '可用性监控',
        ];
        $official = [];
        foreach (($s['platforms'] ?? []) as $pf => $info) {
            $pf = (string) $pf;
            if ($pf === '') {
                continue;
            }
            $official[$pf] = [
                'label' => $labels[$pf] ?? $pf,
                'count' => (int) ($info['count'] ?? 0),
                'last' => (string) ($info['last'] ?? ''),
            ];
        }
        // 与广告审核最相关：Google（AdsBot-Google / InspectionTool）与 Meta（meta-externalagent）
        $reviewRelevant = [];
        foreach (['google', 'meta'] as $pf) {
            if (isset($official[$pf])) {
                $reviewRelevant[$pf] = $official[$pf];
            }
        }
        return [
            'days' => (int) ($s['days'] ?? $days),
            'total' => (int) ($s['total'] ?? 0),
            'human' => (int) ($s['human'] ?? 0),
            'machine' => (int) ($s['machine'] ?? 0),
            'human_ratio' => (float) ($s['human_ratio'] ?? 0),
            'official' => $official,
            'review_relevant' => $reviewRelevant,
            'note' => '仅统计观测，不参与内容分流；审核方看到的内容与用户一致。',
        ];
    }

    /**
     * 风险构成：最近 N 天的分档分布、平均分、高分是从哪些信号加上去的。
     *
     * 只服务两件事：统计剔除、流量排查。风险分不参与内容选择。
     *
     * @return array{site:string,days:int,total:int,avg:float,max:int,bands:array<string,int>,high:int,top_parts:array<string,int>}
     */
    public static function riskStats(string $siteId, int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $since = gmdate('Y-m-d', time() - ($days - 1) * 86400);

        $bands = ['low' => 0, 'medium' => 0, 'high' => 0, 'unknown' => 0];
        $rows = Db::all(
            'SELECT risk_band, COUNT(*) AS n FROM response_events WHERE site_id = ? AND day >= ? GROUP BY risk_band',
            [$siteId, $since]
        );
        $total = 0;
        foreach ($rows as $r) {
            $band = (string) ($r['risk_band'] ?? '');
            // 009 迁移之前的老数据没有档位，单列"未评分"，不要偷偷算进低风险
            if (!isset($bands[$band])) {
                $band = 'unknown';
            }
            $n = (int) ($r['n'] ?? 0);
            $bands[$band] += $n;
            $total += $n;
        }

        $agg = Db::one(
            'SELECT AVG(risk_score) AS avg_score, MAX(risk_score) AS max_score FROM response_events WHERE site_id = ? AND day >= ?',
            [$siteId, $since]
        ) ?? [];

        // 高分事件的信号构成：看是哪几类信号在拉分，排查时优先看这些
        $topParts = [];
        $highRows = Db::all(
            "SELECT risk_parts FROM response_events WHERE site_id = ? AND day >= ? AND risk_band = 'high' ORDER BY created_at DESC LIMIT 500",
            [$siteId, $since]
        );
        foreach ($highRows as $r) {
            $parts = json_decode((string) ($r['risk_parts'] ?? ''), true);
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $k => $v) {
                $topParts[(string) $k] = ($topParts[(string) $k] ?? 0) + (int) $v;
            }
        }
        arsort($topParts);

        return [
            'site' => $siteId,
            'days' => $days,
            'total' => $total,
            'avg' => round((float) ($agg['avg_score'] ?? 0), 1),
            'max' => (int) ($agg['max_score'] ?? 0),
            'bands' => $bands,
            'high' => $bands['high'],
            'top_parts' => $topParts,
        ];
    }

    /**
     * 高风险流水：排查"谁在扫/在刷"时直接看这一条。
     *
     * @return array<int,array>
     */
    public static function highRiskEvents(string $siteId, int $limit = 30, int $minScore = Risk::BAND_HIGH): array
    {
        return Db::all(
            'SELECT * FROM response_events WHERE site_id = ? AND risk_score >= ? ORDER BY created_at DESC LIMIT ?',
            [$siteId, max(0, min(100, $minScore)), $limit]
        );
    }

    // ------------------------------------------------------------ 审查友好：一致性自查与内部预览

    /**
     * 一致性自查：把同一响应槽里所有条目的"对外可见内容"摊开对比，由运营自己判断素材之间
     * 是否存在明显不一致。只做提示，不识别访客身份、不自动切换内容。
     *
     * @return array{slot:string,total:int,groups:array<string,int>,items:array<int,array>,warnings:array<int,string>}
     */
    public static function audit(string $siteId, string $slotId): array
    {
        $slot = Db::one('SELECT * FROM response_slots WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$slotId, $siteId]);
        if ($slot === null) {
            throw new HttpError('响应槽不存在', 404);
        }
        $rows = self::listOf($siteId, $slotId);
        $baseline = '';
        foreach ($rows as $r) {
            if ((int) ($r['is_fallback'] ?? 0) === 1 && (string) $r['status'] === 'active') {
                $baseline = self::textOf($r);
                break;
            }
        }
        $items = [];
        $groups = [];
        $warnings = [];
        foreach ($rows as $r) {
            $key = self::groupKeyOf($r);
            $groups[$key] = ($groups[$key] ?? 0) + 1;
            $text = self::textOf($r);
            $sim = ($baseline === '' || $text === '') ? null : self::similarity($baseline, $text);
            $flags = [];
            if ((string) $r['status'] !== 'active') {
                $flags[] = '非上线状态，不参与线上分发';
            }
            if ($text === '') {
                $flags[] = '没有可对比的文案内容';
            }
            if ($sim !== null && $sim < 0.35) {
                $flags[] = '与兜底版本文案差异较大，建议人工核对一致性';
            }
            $items[] = [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
                'type' => (string) $r['type'],
                'status' => (string) $r['status'],
                'group' => $key,
                'is_fallback' => (int) ($r['is_fallback'] ?? 0) === 1,
                'priority' => (int) $r['priority'],
                'fingerprint' => $text === '' ? '' : substr(hash('sha256', $text), 0, 12),
                'similarity' => $sim === null ? null : round($sim, 3),
                'flags' => $flags,
            ];
        }
        if ($baseline === '') {
            $warnings[] = '当前槽没有在线的兜底条目，异常访客会直接 404';
        }
        foreach (self::groups($slotId) as $key => $g) {
            if (!isset($groups[$key])) {
                $warnings[] = '分组 ' . $key . ' 已登记但组内没有任何条目';
            } elseif ((string) ($g['status'] ?? 'active') !== 'active') {
                $warnings[] = '分组 ' . $key . ' 处于暂停状态，组内条目不会被命中';
            }
        }
        if ($items === []) {
            $warnings[] = '该响应槽还没有任何条目';
        }
        $compared = 0;
        $divergent = 0;
        foreach ($items as $it) {
            if ($it['similarity'] === null) {
                continue;
            }
            $compared++;
            if ((float) $it['similarity'] < 0.35) {
                $divergent++;
            }
        }
        $consistent = $compared > 0 && $divergent === 0;
        $summary = $compared === 0
            ? '暂无可对比的文案（缺兜底或内容为空）'
            : ($consistent
                ? '一致性良好：' . $compared . ' 条与兜底版本相似度均 ≥ 0.35'
                : '有 ' . $divergent . ' 条与兜底版本差异较大，建议人工核对');

        return [
            'slot' => (string) $slot['ref'],
            'total' => count($items),
            'groups' => $groups,
            'items' => $items,
            'warnings' => $warnings,
            'consistent' => $consistent,
            'compared' => $compared,
            'divergent' => $divergent,
            'summary' => $summary,
        ];
    }

    /** 生成内部预览链接：运营自查、素材核对用，默认 30 分钟过期 */
    public static function previewUrl(array $slot, ?string $respId = null, int $ttl = 1800): string
    {
        $exp = time() + max(60, min(86400, $ttl));
        $scope = 'pv|' . (string) $slot['site_id'] . '|' . (string) $slot['ref'] . '|' . (string) ($respId ?? '') . '|' . $exp;
        $sig = substr(hash_hmac('sha256', $scope, self::secret()), 0, 32);
        $q = 'e=' . $exp . '&s=' . $sig;
        if ($respId !== null && $respId !== '') {
            $q .= '&rid=' . rawurlencode($respId);
        }
        return '/rp/' . rawurlencode((string) $slot['ref']) . '?' . $q;
    }

    public static function verifyPreview(string $siteId, string $ref, string $respId, string $exp, string $sig): bool
    {
        if ($exp === '' || $sig === '' || !ctype_digit($exp)) {
            return false;
        }
        if ((int) $exp < time()) {
            return false;
        }
        $scope = 'pv|' . $siteId . '|' . $ref . '|' . $respId . '|' . $exp;
        $want = substr(hash_hmac('sha256', $scope, self::secret()), 0, 32);
        return hash_equals($want, $sig);
    }

    /** /rp/{ref}?e=&s=[&rid=]：内部预览，强制 noindex，不计命中 */
    public static function preview(array $site, string $ref): never
    {
        $siteId = (string) $site['id'];
        $slot = self::slot($siteId, $ref);
        if ($slot === null) {
            self::notFound();
        }
        $exp = (string) (Req::query('e') ?? '');
        $sig = (string) (Req::query('s') ?? '');
        $rid = (string) (Req::query('rid') ?? '');
        if (!self::verifyPreview($siteId, $ref, $rid, $exp, $sig)) {
            throw new HttpError('预览链接无效或已过期，请重新生成', 403);
        }
        $ctx = Context::collect($site);
        $path = Req::path();
        if ($rid !== '') {
            $resp = self::get($siteId, $rid);
            if ($resp === null || (string) $resp['slot_id'] !== (string) $slot['id']) {
                throw new HttpError('预览条目不存在', 404);
            }
            self::respond($site, $slot, $resp, 'preview', $ctx, $path, true);
        }
        // 预览不写粘性绑定，免得内部看一眼就把真实访客的分身钉死
        [$resp, $source] = self::resolve($siteId, (string) $slot['id'], $ctx, false);
        if ($resp === null) {
            self::notFound();
        }
        self::respond($site, $slot, $resp, $source, $ctx, $path, true);
    }

    private static function previewBanner(array $slot, array $resp, string $source): string
    {
        $label = '内部预览 · 槽 ' . Str::h((string) $slot['ref'])
            . ' · 条目 ' . Str::h((string) ($resp['name'] ?? ''))
            . ' · 来源 ' . Str::h($source)
            . ' · 此提示仅内部可见，正式访问不会出现';
        return '<div style="position:sticky;top:0;z-index:2147483647;background:#111;color:#fff;'
            . 'font:13px/1.6 -apple-system,Segoe UI,sans-serif;padding:8px 12px;opacity:.92">' . $label . '</div>';
    }

    private static function secret(): string
    {
        $s = (string) (Env::get('APP_SECRET') ?? '');
        return $s !== '' ? $s : 'anglersites-local-secret';
    }

    /** 提取一条响应"对外可见的内容"，用于一致性对比 */
    public static function textOf(array $resp): string
    {
        $payload = json_decode((string) ($resp['payload_json'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $type = (string) ($resp['type'] ?? '');
        if ($type === 'html') {
            $html = (string) ($payload['html'] ?? '');
            $text = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
            $text = strip_tags($text);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim((string) preg_replace('#\s+#u', ' ', $text));
        }
        if ($type === 'redirect') {
            return trim((string) ($payload['url'] ?? ''));
        }
        if ($type === 'download') {
            return trim((string) ($payload['asset'] ?? '') . ' ' . (string) ($payload['url'] ?? ''));
        }
        if ($type === 'image' || $type === 'video') {
            return trim((string) ($payload['media_id'] ?? '') . ' ' . (string) ($payload['url'] ?? ''));
        }
        return '';
    }

    /** 词袋 Jaccard 相似度 */
    private static function similarity(string $a, string $b): float
    {
        $tok = static function (string $s): array {
            $s = mb_strtolower($s);
            $parts = preg_split('#[^\p{L}\p{N}]+#u', $s) ?: [];
            $out = [];
            foreach ($parts as $w) {
                if ($w === '' || mb_strlen($w) < 2) {
                    continue;
                }
                $out[$w] = true;
            }
            return $out;
        };
        $ta = $tok($a);
        $tb = $tok($b);
        if ($ta === [] || $tb === []) {
            return 0.0;
        }
        $inter = count(array_intersect_key($ta, $tb));
        $union = count($ta + $tb);
        return $union === 0 ? 0.0 : $inter / $union;
    }

    // ------------------------------------------------------------ 工具

    public static function conditions(array $row): array
    {
        $raw = (string) ($row['conditions_json'] ?? '{"all":[]}');
        $c = json_decode($raw, true);
        return is_array($c) ? $c : ['all' => []];
    }

    public static function status(string $s): string
    {
        $s = strtolower(trim($s));
        return in_array($s, self::STATUSES, true) ? $s : 'draft';
    }

    private static function notFound(): never
    {
        Res::header('X-Robots-Tag', 'noindex');
        Res::html('<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>404</title><p>页面不存在。</p>', 404);
    }

    private static function json(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $s === false ? '{}' : $s;
    }

    private static function assertConditions(array $conds): void
    {
        try {
            Conditions::assert($conds);
        } catch (ConditionsException $e) {
            throw new HttpError($e->getMessage(), 422);
        }
    }

    private static function decodeJson(mixed $raw, string $label): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return [];
        }
        $v = json_decode($s, true);
        if (!is_array($v)) {
            throw new HttpError($label . ' 必须是合法 JSON', 422);
        }
        return $v;
    }
}

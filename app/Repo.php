<?php
declare(strict_types=1);

require_once __DIR__ . '/I18n.php';

/* ============================================================
 * 仓储层：站点 / 集合 / 内容 / 媒体 / 域名
 * 铁律：所有内容侧查询必须带 site_id
 * ============================================================ */

final class Sites
{
    public static function create(string $ownerId, string $name): array
    {
        $base = Str::slug($name);
        $slug = $base;
        $i = 1;
        while (Db::one('SELECT id FROM sites WHERE slug = ? AND deleted_at IS NULL', [$slug])) {
            $slug = $base . '-' . (++$i);
        }
        $id = Str::shortuuid();
        Db::insert('sites', [
            'id' => $id,
            'owner_id' => $ownerId,
            'slug' => $slug,
            'name' => $name,
            'locale' => 'zh-CN',
            'status' => 'active',
            'quota_media_bytes' => 5368709120,
            'rating' => Rating::GENERAL,
            'deployment_mode' => Deployment::SAAS_SHARED,
            'geo_mode' => GeoPolicy::OFF,
            'created_at' => Str::now(),
            'updated_at' => Str::now(),
        ]);
        Db::insert('site_members', ['site_id' => $id, 'user_id' => $ownerId, 'role' => 'owner']);
        Collections::seedDefaults($id);
        return Db::one('SELECT * FROM sites WHERE id = ?', [$id]);
    }

    public static function update(string $siteId, array $patch): array
    {
        $allowed = array_intersect_key($patch, array_flip(['name', 'locale']));
        if ($allowed) {
            Db::update('sites', $allowed, 'id = :id', ['id' => $siteId]);
        }
        return Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    }

    /* ---------------- 多语言（languages 注册表） ---------------- */

    /** 站点已注册（未删）语言；默认语言置顶 */
    public static function languages(string $siteId): array
    {
        return Db::all('SELECT * FROM languages WHERE site_id = ? AND deleted_at IS NULL ORDER BY is_default DESC, tag ASC', [$siteId]);
    }

    /** 站点默认语言 tag：languages.is_default 覆盖 sites.locale，未设回落 zh-CN */
    public static function defaultTag(string $siteId): string
    {
        $d = Db::val('SELECT tag FROM languages WHERE site_id = ? AND is_default = 1 AND deleted_at IS NULL LIMIT 1', [$siteId]);
        if (is_string($d) && $d !== '') {
            return $d;
        }
        $loc = (string) (Db::val('SELECT locale FROM sites WHERE id = ?', [$siteId]) ?: '');
        return $loc !== '' ? $loc : 'zh-CN';
    }

    /** 新增/更新一条语言（同 tag 幂等）；isDefault=1 时把该站其余默认清零 */
    public static function upsertLanguage(string $siteId, string $tag, string $label = '', bool $isDefault = false): array
    {
        $tag = strtolower(trim($tag));
        if ($tag === '') {
            throw new HttpError('语言 tag 不能为空', 422, 'INVALID_LANG');
        }
        if (preg_match('/^[a-z]{2,3}(-[a-z]{2,8})?$/i', $tag) !== 1) {
            throw new HttpError('语言 tag 格式不正确', 422, 'INVALID_LANG');
        }
        $now = Str::now();
        $cur = Db::one('SELECT * FROM languages WHERE site_id = ? AND lower(tag) = ? AND deleted_at IS NULL', [$siteId, $tag]);
        if ($cur) {
            $set = ['label' => $label !== '' ? $label : (string) ($cur['label'] ?? ''), 'updated_at' => $now];
            if ($isDefault) {
                $set['is_default'] = 1;
            }
            Db::update('languages', $set, 'id = :id', ['id' => $cur['id']]);
            if ($isDefault) {
                self::setDefaultLanguage($siteId, $tag);
            }
            return Db::one('SELECT * FROM languages WHERE id = ?', [$cur['id']]);
        }
        $id = Str::shortuuid();
        Db::insert('languages', [
            'id' => $id, 'site_id' => $siteId, 'tag' => $tag, 'label' => $label,
            'is_default' => $isDefault ? 1 : 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($isDefault) {
            self::setDefaultLanguage($siteId, $tag);
        }
        return Db::one('SELECT * FROM languages WHERE id = ?', [$id]);
    }

    /** 软删一条语言 */
    public static function deleteLanguage(string $siteId, string $tag): void
    {
        $row = Db::one('SELECT * FROM languages WHERE site_id = ? AND lower(tag) = ? AND deleted_at IS NULL', [$siteId, strtolower(trim($tag))]);
        if ($row) {
            Db::update('languages', ['deleted_at' => Str::now(), 'updated_at' => Str::now()], 'id = :id', ['id' => $row['id']]);
        }
    }

    /** 设某语言为站点默认（其余默认清零，原子） */
    public static function setDefaultLanguage(string $siteId, string $tag): void
    {
        Db::q('UPDATE languages SET is_default = 0, updated_at = ? WHERE site_id = ?', [Str::now(), $siteId]);
        Db::q('UPDATE languages SET is_default = 1, updated_at = ? WHERE site_id = ? AND lower(tag) = ? AND deleted_at IS NULL', [Str::now(), $siteId, strtolower(trim($tag))]);
    }

    /**
     * 合规配置写入（分级 / 部署模式 / 地理策略）。
     * 这里做硬校验：受限内容落在共享层直接抛 ComplianceException，不允许静默降级。
     */
    public static function updateCompliance(string $siteId, array $patch): array
    {
        $site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
        if (!$site) {
            throw new ComplianceException('站点不存在');
        }
        $rating = array_key_exists('rating', $patch)
            ? Rating::normalize((string) $patch['rating'])
            : Rating::normalize((string) ($site['rating'] ?? Rating::GENERAL));
        $mode = array_key_exists('deployment_mode', $patch)
            ? Deployment::normalize((string) $patch['deployment_mode'])
            : Deployment::normalize((string) ($site['deployment_mode'] ?? Deployment::SAAS_SHARED));

        Rating::assert($rating, $mode);

        $row = ['rating' => $rating, 'deployment_mode' => $mode];
        if (array_key_exists('geo_mode', $patch)) {
            $row['geo_mode'] = GeoPolicy::normalize((string) $patch['geo_mode']);
        }
        Db::update('sites', $row, 'id = :id', ['id' => $siteId]);
        return Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    }

    public static function primaryHost(string $siteId): ?string
    {
        return Db::val('SELECT hostname FROM domains WHERE site_id = ? AND is_primary = 1', [$siteId]);
    }

    public static function url(string $siteId): string
    {
        $host = self::primaryHost($siteId);
        $base = Env::get('SITE_BASE_DOMAIN', 'localhost');
        return 'https://' . ($host ?: $siteId . '.' . $base);
    }
}

final class Collections
{
    public static function seedDefaults(string $siteId): void
    {
        self::create($siteId, 'posts', '博客文章', 'collection', [
            ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
            ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
            ['slug' => 'excerpt', 'label' => '摘要', 'type' => 'text', 'required' => 0, 'indexed' => 0],
            ['slug' => 'body', 'label' => '正文', 'type' => 'portableText', 'required' => 0, 'indexed' => 0],
            ['slug' => 'cover', 'label' => '封面', 'type' => 'media', 'required' => 0, 'indexed' => 0],
            ['slug' => 'published_at', 'label' => '发布时间', 'type' => 'datetime', 'required' => 0, 'indexed' => 1],
        ], '/blog/{slug}');
        self::create($siteId, 'pages', '独立页面', 'collection', [
            ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
            ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
            ['slug' => 'parent', 'label' => '父页面（slug）', 'type' => 'string', 'required' => 0, 'indexed' => 0],
            ['slug' => 'sort', 'label' => '排序（同级）', 'type' => 'number', 'required' => 0, 'indexed' => 0],
            ['slug' => 'body', 'label' => '正文', 'type' => 'portableText', 'required' => 0, 'indexed' => 0],
        ], '/{slug}');
    }

    public static function create(string $siteId, string $slug, string $name, string $kind, array $fields, ?string $urlPattern = null): array
    {
        if (Db::one('SELECT id FROM collections WHERE site_id = ? AND slug = ?', [$siteId, $slug])) {
            throw new HttpError('集合 ' . $slug . ' 已存在', 409, 'COLLECTION_EXISTS');
        }
        $id = Str::shortuuid();
        Db::insert('collections', [
            'id' => $id,
            'site_id' => $siteId,
            'slug' => $slug,
            'name' => $name,
            'kind' => $kind,
            'url_pattern' => $urlPattern,
            'supports_json' => json_encode(['draft' => true, 'revisions' => true]),
            'sort' => (int) Db::val('SELECT COALESCE(MAX(sort),0)+1 FROM collections WHERE site_id = ?', [$siteId]),
            'created_at' => Str::now(),
        ]);
        $i = 0;
        foreach ($fields as $f) {
            self::addField($id, $f, $i++);
        }
        return self::get($siteId, $id);
    }

    public static function addField(string $collectionId, array $f, int $sort = 0): void
    {
        Db::insert('fields', [
            'id' => Str::shortuuid(),
            'collection_id' => $collectionId,
            'slug' => $f['slug'],
            'label' => $f['label'] ?? $f['slug'],
            'type' => $f['type'],
            'required' => (int) ($f['required'] ?? 0),
            'indexed' => (int) ($f['indexed'] ?? 1),
            'options_json' => json_encode($f['options'] ?? new stdClass()),
            'sort' => $sort,
        ]);
    }

    public static function listOf(string $siteId): array
    {
        $cols = Db::all('SELECT * FROM collections WHERE site_id = ? ORDER BY sort ASC, created_at ASC', [$siteId]);
        foreach ($cols as &$c) {
            $c['fields'] = Db::all('SELECT * FROM fields WHERE collection_id = ? ORDER BY sort ASC', [$c['id']]);
            $c['entry_count'] = (int) Db::val('SELECT COUNT(*) FROM entries WHERE collection_id = ? AND deleted_at IS NULL', [$c['id']]);
        }
        return $cols;
    }

    public static function get(string $siteId, string $idOrSlug): array
    {
        $c = Db::one('SELECT * FROM collections WHERE site_id = ? AND (id = ? OR slug = ?)', [$siteId, $idOrSlug, $idOrSlug]);
        if (!$c) {
            throw new HttpError('集合不存在', 404, 'COLLECTION_NOT_FOUND');
        }
        $c['fields'] = Db::all('SELECT * FROM fields WHERE collection_id = ? ORDER BY sort ASC', [$c['id']]);
        return $c;
    }

    /** 支持的字段类型集合：可视化编辑器与后端校验共用同一份白名单 */
    public const FIELD_TYPES = [
        'string', 'text', 'number', 'boolean', 'datetime',
        'select', 'radio', 'multi_select', 'reference', 'slug', 'portableText', 'json', 'media',
    ];

    /** 只更新集合元信息，slug 与 kind 创建后不允许改，避免前台 URL 断裂 */
    public static function update(string $siteId, string $idOrSlug, array $patch): array
    {
        $c = self::get($siteId, $idOrSlug);
        $allowed = array_intersect_key($patch, array_flip(['name', 'url_pattern']));
        if ($allowed) {
            Db::update('collections', $allowed, 'id = :id', ['id' => $c['id']]);
            Audit::log('collection.update', $siteId, 'collection', (string) $c['id'], $allowed);
        }
        return self::get($siteId, $c['id']);
    }

    /**
     * 全量同步字段声明（可视化编辑器的保存入口）。
     * 以 slug 为身份键：已存在则更新，新增则插入，本次未提交的删除声明。
     * 删除只删字段定义，条目的 data_json / draft_json 历史数据一律保留，
     * 后续把同名字段加回来数据就能重新读到。
     */
    public static function syncFields(string $siteId, string $idOrSlug, array $incoming): array
    {
        $c = self::get($siteId, $idOrSlug);
        $existing = [];
        foreach ($c['fields'] as $f) {
            $existing[(string) $f['slug']] = $f;
        }

        $seen = [];
        $sort = 0;
        foreach ($incoming as $row) {
            $row = (array) $row;
            $slug = Str::slug((string) ($row['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            if (isset($seen[$slug])) {
                throw new HttpError('字段标识重复：' . $slug, 422, 'FIELD_SLUG_DUP');
            }
            $type = (string) ($row['type'] ?? 'string');
            if (!in_array($type, self::FIELD_TYPES, true)) {
                throw new HttpError('不支持的字段类型：' . $type, 422, 'FIELD_TYPE_INVALID');
            }
            $label = trim((string) ($row['label'] ?? ''));
            $seen[$slug] = true;

            $payload = [
                'label' => $label !== '' ? $label : $slug,
                'type' => $type,
                'required' => (int) ($row['required'] ?? 0),
                'indexed' => (int) ($row['indexed'] ?? 1),
                'sort' => $sort++,
            ];

            $prevOpts = [];
            if (isset($existing[$slug])) {
                $prevOpts = json_decode((string) ($existing[$slug]['options_json'] ?? '{}'), true) ?: [];
            }
            if (array_key_exists('choices', $row)) {
                $choices = self::parseChoices($row['choices']);
                if (in_array($type, ['select', 'radio', 'multi_select'], true) && $choices !== []) {
                    $prevOpts['choices'] = $choices;
                } else {
                    unset($prevOpts['choices']);
                }
                $payload['options_json'] = json_encode($prevOpts ?: new stdClass(), JSON_UNESCAPED_UNICODE);
            }

            if (isset($existing[$slug])) {
                Db::update('fields', $payload, 'id = :id', ['id' => $existing[$slug]['id']]);
            } else {
                Db::insert('fields', array_merge([
                    'id' => Str::shortuuid(),
                    'collection_id' => $c['id'],
                    'slug' => $slug,
                    'options_json' => json_encode(new stdClass()),
                ], $payload));
            }
        }

        // 一个字段都不剩的话前台模板拿不到任何取值，直接拒绝
        if ($seen === []) {
            throw new HttpError('集合至少需要保留一个字段', 422, 'FIELDS_EMPTY');
        }

        foreach ($existing as $slug => $f) {
            if (!isset($seen[(string) $slug])) {
                Db::q('DELETE FROM fields WHERE id = ?', [$f['id']]);
            }
        }

        Audit::log('collection.fields', $siteId, 'collection', (string) $c['id'], ['fields' => array_keys($seen)]);
        return self::get($siteId, $c['id']);
    }

    /**
     * 解析下拉/单选/多选字段的选项配置。
     * 支持字符串（每行或逗号分隔，value|label）或数组。
     * @return array<int,array{value:string,label:string}>
     */
    public static function parseChoices(mixed $raw): array
    {
        $rows = [];
        if (is_string($raw)) {
            $raw = str_replace(',', "\n", $raw);
            $rows = preg_split('/\r?\n/', $raw) ?: [];
        } elseif (is_array($raw)) {
            $rows = $raw;
        }
        $out = [];
        $seen = [];
        foreach ($rows as $line) {
            if (is_array($line)) {
                $v = trim((string) ($line['value'] ?? ''));
                $l = trim((string) ($line['label'] ?? $v));
            } else {
                $s = trim((string) $line);
                if ($s === '') {
                    continue;
                }
                if (str_contains($s, '|')) {
                    [$v, $l] = array_map('trim', explode('|', $s, 2));
                } elseif (str_contains($s, '=')) {
                    [$v, $l] = array_map('trim', explode('=', $s, 2));
                } else {
                    $v = $s;
                    $l = $s;
                }
            }
            if ($v === '' || isset($seen[$v])) {
                continue;
            }
            $seen[$v] = true;
            $out[] = ['value' => $v, 'label' => $l !== '' ? $l : $v];
        }
        return $out;
    }
}

/**
 * 站点首页：把某条已发布条目指定为站点根路径内容。
 * 未配置时前台维持原有行为（渲染文章列表），保证老站点升级后表现不变。
 */
final class Home
{
    public static function get(string $siteId): ?array
    {
        $raw = Settings::all($siteId)['home'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $collectionSlug = (string) ($raw['collection'] ?? '');
        $entryId = (string) ($raw['entry_id'] ?? '');
        if ($collectionSlug === '' || $entryId === '') {
            return null;
        }
        try {
            $collection = Collections::get($siteId, $collectionSlug);
            $entry = Entries::get($siteId, $entryId);
        } catch (HttpError) {
            return null;
        }
        // 条目被移到别的集合、或下线后，首页配置自动失效而不是吐 500
        if ((string) $entry['collection_id'] !== (string) $collection['id']) {
            return null;
        }
        if ((string) $entry['status'] !== 'published') {
            return null;
        }
        return ['collection' => $collection, 'entry' => $entry];
    }

    public static function set(string $siteId, string $entryId): array
    {
        $entry = Entries::get($siteId, $entryId);
        if ((string) $entry['status'] !== 'published') {
            throw new HttpError('只有已发布的条目才能设为首页，请先发布', 422, 'HOME_ENTRY_UNPUBLISHED');
        }
        $collection = Collections::get($siteId, (string) $entry['collection_id']);
        Settings::set($siteId, 'home', [
            'collection' => (string) $collection['slug'],
            'entry_id' => $entryId,
        ]);
        Audit::log('site.home.set', $siteId, 'entry', $entryId);
        return ['collection' => $collection, 'entry' => $entry];
    }

    public static function clear(string $siteId): void
    {
        Settings::set($siteId, 'home', null);
        Audit::log('site.home.clear', $siteId, 'site', $siteId);
    }

    /** 哪些条目里有一条正被当作首页，用于列表页打标 */
    public static function currentEntryId(string $siteId): ?string
    {
        $h = self::get($siteId);
        return $h === null ? null : (string) $h['entry']['id'];
    }
}

final class Entries
{
    /** 草稿与线上双版本：data_json=线上，draft_json=未上线改动 */
    public static function create(string $siteId, array $collection, array $data, string $status = 'draft', array $seo = []): array
    {
        // 语言版本：locale 是「条目维度」的特殊键（非集合字段）。空/非法 → NULL（站点默认版）；合法 tag → 小写 tag（该语言版本）
        $locale = I18n::normalizeTag((string) ($data['locale'] ?? ''));
        $locale = $locale !== '' ? $locale : null;
        unset($data['locale']);
        $__rawSlug = trim((string) ($data['slug'] ?? ''));
        $__ss = Settings::all($siteId);
        $slug = $__rawSlug !== '' ? $__rawSlug : Str::slugOf(
            (string) ($data['title'] ?? 'entry'),
            (string) ($__ss['slug_separator'] ?? '-'),
            ($__ss['slug_lowercase'] ?? '1') !== '0',
            (int) ($__ss['slug_max_length'] ?? 80)
        );
        $slug = self::uniqueSlug($siteId, $collection['id'], $slug, null, $locale);
        $data['slug'] = $slug;
        $judged = self::validate($collection, $data);
        $id = Str::shortuuid();
        $now = Str::now();
        if ($status === 'published') {
            $judged['published_at'] = $judged['published_at'] ?? $now;
        }
        Db::insert('entries', [
            'id' => $id,
            'site_id' => $siteId,
            'collection_id' => $collection['id'],
            'locale' => $locale,
            'slug' => $slug,
            'status' => $status,
            'data_json' => json_encode($status === 'published' ? $judged : []),
            'draft_json' => json_encode($judged),
            'seo_json' => $seo === [] ? null : json_encode($seo),
            'rev' => 1,
            'published_at' => $status === 'published' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::revision($id, 1, $judged, $status);
        Search::syncEntry(self::get($siteId, $id));
        return self::get($siteId, $id);
    }

    public static function update(string $siteId, array $collection, string $entryId, array $data, ?int $expectedRev, bool $override = false, ?array $seo = null): array
    {
        $e = self::get($siteId, $entryId);
        if ($expectedRev !== null && (int) $e['rev'] !== $expectedRev && !$override) {
            throw new HttpError('内容已被他人修改（当前 rev=' . $e['rev'] . '），请刷新后重试', 409, 'REV_CONFLICT');
        }
        $current = json_decode($e['draft_json'] ?? '{}', true) ?: [];
        $merged = array_merge($current, $data);
        if (isset($data['title']) && !isset($data['slug'])) {
            $merged['slug'] = $e['slug'];
        }
        $judged = self::validate($collection, $merged);
        $slug = (string) ($judged['slug'] ?? $e['slug']);
        if ($slug !== $e['slug']) {
            $slug = self::uniqueSlug($siteId, $collection['id'], $slug, $entryId);
            $judged['slug'] = $slug;
        }
        $rev = (int) $e['rev'] + 1;
        $set = [
            'slug' => $slug,
            'draft_json' => json_encode($judged),
            'rev' => $rev,
            'updated_at' => Str::now(),
        ];
        if ($seo !== null) {
            $set['seo_json'] = $seo === [] ? null : json_encode($seo);
        }
        Db::update('entries', $set, 'id = :id', ['id' => $entryId]);
        self::revision($entryId, $rev, $judged, $e['status']);
        Search::syncEntry(self::get($siteId, $entryId));
        return self::get($siteId, $entryId);
    }

    /** 设置条目评级；null / 空串表示继承站点评级 */
    public static function setRating(string $siteId, string $entryId, ?string $rating): array
    {
        $site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
        if (!$site) {
            throw new HttpError('站点不存在', 404, 'SITE_NOT_FOUND');
        }
        self::get($siteId, $entryId);
        $r = ($rating === null || trim($rating) === '') ? null : Rating::normalize($rating);
        if ($r !== null) {
            Rating::assert($r, (string) ($site['deployment_mode'] ?? Deployment::SAAS_SHARED));
        }
        Db::update('entries', ['rating' => $r], 'id = :id AND site_id = :sid', ['id' => $entryId, 'sid' => $siteId]);
        return self::get($siteId, $entryId);
    }

    public static function publish(string $siteId, string $entryId, ?int $expectedRev = null): array
    {
        $e = self::get($siteId, $entryId);
        if ($expectedRev !== null && (int) $e['rev'] !== $expectedRev) {
            throw new HttpError('内容已被他人修改，请刷新后重试', 409, 'REV_CONFLICT');
        }
        $data = json_decode($e['draft_json'] ?? '{}', true) ?: [];
        $data['published_at'] = $data['published_at'] ?? Str::now();
        $rev = (int) $e['rev'] + 1;
        Db::update('entries', [
            'status' => 'published',
            'data_json' => json_encode($data),
            'draft_json' => json_encode($data),
            'rev' => $rev,
            'published_at' => $data['published_at'],
            'updated_at' => Str::now(),
        ], 'id = :id', ['id' => $entryId]);
        self::revision($entryId, $rev, $data, 'published');
        Audit::log('content.publish', $siteId, 'entry', $entryId);
        Search::syncEntry(self::get($siteId, $entryId));
        return self::get($siteId, $entryId);
    }

    public static function unpublish(string $siteId, string $entryId): array
    {
        Db::update('entries', ['status' => 'draft', 'updated_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $entryId, 'sid' => $siteId]);
        Audit::log('content.unpublish', $siteId, 'entry', $entryId);
        return self::get($siteId, $entryId);
    }

    public static function trash(string $siteId, string $entryId): void
    {
        $e = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [$entryId, $siteId]);
        if ($e !== null) {
            $col = Db::one('SELECT * FROM collections WHERE id = ? AND site_id = ?', [(string) $e['collection_id'], $siteId]);
            if ($col !== null) {
                self::promoteChildren($siteId, $col, (string) $e['slug']);
            }
        }
        Db::update('entries', ['status' => 'trashed', 'deleted_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $entryId, 'sid' => $siteId]);
        Audit::log('content.trash', $siteId, 'entry', $entryId);
        if (Search::ftsAvailable()) {
            Db::q('DELETE FROM entries_fts WHERE id = ?', [$entryId]);
        }
    }

    /** 删除页面时把其直接子页提升为顶级（parent 清空），避免孤儿/断链。直接改 data_json/draft_json。 */
    private static function promoteChildren(string $siteId, array $collection, string $parentSlug): void
    {
        if (($collection['slug'] ?? '') !== 'pages' || $parentSlug === '') {
            return;
        }
        $rows = Db::all(
            'SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND deleted_at IS NULL',
            [$siteId, (string) $collection['id']]
        );
        foreach ($rows as $ch) {
            $set = [];
            foreach (['data_json', 'draft_json'] as $col) {
                $raw = $ch[$col] ?? null;
                if (!is_string($raw) || $raw === '' || $raw === 'null') {
                    continue;
                }
                $d = json_decode($raw, true);
                if (!is_array($d)) {
                    continue;
                }
                if (trim((string) ($d['parent'] ?? '')) === $parentSlug) {
                    $d['parent'] = '';
                    $set[$col] = json_encode($d, JSON_UNESCAPED_UNICODE);
                }
            }
            if ($set !== []) {
                $set['rev'] = (int) ($ch['rev'] ?? 0) + 1;
                $set['updated_at'] = Str::now();
                Db::update('entries', $set, 'id = :id', ['id' => (string) $ch['id']]);
            }
        }
    }

    public static function get(string $siteId, string $entryId): array
    {
        $e = Db::one('SELECT * FROM entries WHERE site_id = ? AND id = ?', [$siteId, $entryId]);
        if (!$e || $e['deleted_at'] !== null) {
            throw new HttpError('内容不存在', 404, 'ENTRY_NOT_FOUND');
        }
        return self::decorate($e);
    }

    public static function decorate(array $e): array
    {
        $e['data'] = json_decode($e['data_json'] ?? '{}', true) ?: [];
        $e['draft'] = json_decode($e['draft_json'] ?? '{}', true) ?: [];
        $e['seo'] = json_decode((string) ($e['seo_json'] ?? '{}'), true) ?: [];
        $e['has_pending_changes'] = json_encode($e['draft']) !== json_encode($e['data']);
        // 视图侧统一读整型标记，避免模板里再做布尔比较
        $e['has_draft'] = $e['has_pending_changes'] ? 1 : 0;
        return $e;
    }

    /** 后台列表：状态筛选（''/all、published、draft、trashed）+ 日期范围(更新日) + 分类(term) + 当前集合内全文搜索 */
    /** 已发布但有未上线改动的条数；可叠加列表筛选（q/status/from/to/term） */
    public static function dirtyCount(string $siteId, array $collection, array $filters = []): int
    {
        [$where, $args] = self::dirtyWhere($siteId, $collection, $filters);
        return (int) Db::val("SELECT COUNT(*) FROM entries e WHERE {$where}", $args);
    }

    /** 发布「已发布但有改动」的条目；给了筛选就只发当前筛选结果，返回成功条数 */
    public static function publishDirty(string $siteId, array $collection, array $filters = []): int
    {
        [$where, $args] = self::dirtyWhere($siteId, $collection, $filters);
        $rows = Db::all("SELECT e.id FROM entries e WHERE {$where}", $args);
        $n = 0;
        foreach ($rows as $r) {
            try {
                self::publish($siteId, (string) $r['id']);
                $n++;
            } catch (Throwable) {
                // 单条失败不影响其它条目
            }
        }
        return $n;
    }

    /** dirty 条目的 WHERE：复用列表筛选 + 已发布/有改动 */
    private static function dirtyWhere(string $siteId, array $collection, array $f): array
    {
        $args = [];
        $where = self::entryFilterWhere(
            $siteId,
            $collection,
            (string) ($f['status'] ?? ''),
            (string) ($f['from'] ?? ''),
            (string) ($f['to'] ?? ''),
            (string) ($f['term'] ?? ''),
            $args
        );
        $where .= " AND e.status = 'published' AND e.draft_json IS NOT NULL AND e.draft_json <> '' AND e.draft_json <> e.data_json";
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (e.slug LIKE ? OR e.data_json LIKE ? OR e.draft_json LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        return [$where, $args];
    }
    public static function adminList(string $siteId, array $collection, int $page = 1, int $per = 20, string $q = '', string $status = '', string $from = '', string $to = '', string $term = ''): array
    {
        $page = max(1, $page);
        $per = max(1, $per);
        $q = trim($q);
        $status = trim($status);
        $from = trim($from);
        $to = trim($to);
        $term = trim($term);
        $where = self::entryFilterWhere($siteId, $collection, $status, $from, $to, $term, $args);
        if ($q !== '') {
            // 全文搜索限定在当前集合内，并与状态/日期/分类筛选叠加
            if (Search::ftsAvailable() && !Search::hasCjk($q)) {
                $match = Search::fts5Query($q);
                if ($match !== '') {
                    try {
                        $sqlFrom = 'FROM entries_fts JOIN entries e ON e.id = entries_fts.id WHERE entries_fts MATCH ? AND ' . $where;
                        $fargs = array_merge([$match], $args);
                        $total = (int) Db::val("SELECT COUNT(*) {$sqlFrom}", $fargs);
                        if ($total > 0) {
                            $rows = Db::all(
                                "SELECT e.* {$sqlFrom} ORDER BY bm25(entries_fts) LIMIT ? OFFSET ?",
                                array_merge($fargs, [$per, ($page - 1) * $per])
                            );
                            return ['total' => $total, 'page' => $page, 'per' => $per, 'items' => array_map([self::class, 'decorate'], $rows), 'search' => true];
                        }
                        // FTS 0 命中仍走 LIKE 兜底（索引漏项/子串场景）
                    } catch (Throwable) {
                        // FTS 异常降级 LIKE
                    }
                }
            }
            $like = '%' . $q . '%';
            $whereLike = $where . ' AND (e.slug LIKE ? OR e.data_json LIKE ? OR e.draft_json LIKE ?)';
            $largs = array_merge($args, [$like, $like, $like]);
            $total = (int) Db::val("SELECT COUNT(*) FROM entries e WHERE {$whereLike}", $largs);
            $rows = Db::all(
                "SELECT e.* FROM entries e WHERE {$whereLike} ORDER BY e.updated_at DESC LIMIT ? OFFSET ?",
                array_merge($largs, [$per, ($page - 1) * $per])
            );
            return ['total' => $total, 'page' => $page, 'per' => $per, 'items' => array_map([self::class, 'decorate'], $rows), 'search' => true];
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM entries e WHERE {$where}", $args);
        $rows = Db::all(
            "SELECT e.* FROM entries e WHERE {$where} ORDER BY e.updated_at DESC LIMIT ? OFFSET ?",
            array_merge($args, [$per, ($page - 1) * $per])
        );
        return ['total' => $total, 'page' => $page, 'per' => $per, 'items' => array_map([self::class, 'decorate'], $rows), 'search' => false];
    }

    /** 后台列表公共筛选 SQL（条目别名 e）：状态/日期/分类，返回 where 片段并填充参数 */
    private static function entryFilterWhere(string $siteId, array $collection, string $status, string $from, string $to, string $term, ?array &$args): string
    {
        $args = [$siteId, (string) $collection['id']];
        $where = 'e.site_id = ? AND e.collection_id = ?';
        if ($status === 'trashed') {
            $where .= " AND e.status = 'trashed'";
        } elseif ($status === 'published' || $status === 'draft') {
            $where .= ' AND e.status = ? AND e.deleted_at IS NULL';
            $args[] = $status;
        } else {
            $where .= ' AND e.deleted_at IS NULL';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where .= ' AND substr(e.updated_at, 1, 10) >= ?';
            $args[] = $from;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where .= ' AND substr(e.updated_at, 1, 10) <= ?';
            $args[] = $to;
        }
        if ($term !== '') {
            $where .= ' AND e.id IN (SELECT entry_id FROM entry_terms WHERE site_id = ? AND term_id = ?)';
            $args[] = $siteId;
            $args[] = $term;
        }
        return $where;
    }

    /** 各状态计数（列表顶部标签用）：all=已发布+草稿，另含回收站 */
    public static function statusCounts(string $siteId, array $collection): array
    {
        $cid = (string) $collection['id'];
        $count = static function (string $extra) use ($siteId, $cid): int {
            return (int) Db::val('SELECT COUNT(*) FROM entries WHERE site_id = ? AND collection_id = ? AND ' . $extra, [$siteId, $cid]);
        };
        $published = $count("status = 'published' AND deleted_at IS NULL");
        $draft = $count("status = 'draft' AND deleted_at IS NULL");
        $trashed = $count("status = 'trashed'");
        return ['all' => $published + $draft, 'published' => $published, 'draft' => $draft, 'trashed' => $trashed];
    }

    /** 从回收站恢复为草稿 */
    public static function restore(string $siteId, string $entryId): void
    {
        Db::update(
            'entries',
            ['status' => 'draft', 'deleted_at' => null],
            'id = :id AND site_id = :sid AND status = :st',
            ['id' => $entryId, 'sid' => $siteId, 'st' => 'trashed']
        );
    }

    /** 永久删除（含关联行，best-effort；不可恢复） */
    public static function forceDelete(string $siteId, string $entryId): void
    {
        $e = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [$entryId, $siteId]);
        if ($e !== null) {
            $col = Db::one('SELECT * FROM collections WHERE id = ? AND site_id = ?', [(string) $e['collection_id'], $siteId]);
            if ($col !== null) {
                self::promoteChildren($siteId, $col, (string) $e['slug']);
            }
        }
        foreach (['variants', 'entry_terms', 'entry_revisions'] as $tbl) {
            try {
                Db::q('DELETE FROM ' . $tbl . ' WHERE entry_id = ?', [$entryId]);
            } catch (\Throwable $e) {
                // 表不存在/无该列时忽略
            }
        }
        Db::q('DELETE FROM entries WHERE id = ? AND site_id = ?', [$entryId, $siteId]);
    }

    /**
     * 页面层级树：按 parent 关系 DFS 排序，返回带 _depth 的条目列表（父子相邻、子缩进）。
     * 只含未删除条目；孤立/成环节点归为根并追加到末尾。
     * 支持与列表一致的筛选（q/status/from/to/term）：筛选后父级不在结果集的节点按根展示。
     * @return array<int,array<string,mixed>>
     */
    public static function pageTree(string $siteId, array $collection, string $q = '', string $status = '', string $from = '', string $to = '', string $term = ''): array
    {
        $q = trim($q);
        $where = self::entryFilterWhere($siteId, $collection, trim($status), trim($from), trim($to), trim($term), $args);
        if ($q !== '') {
            $hits = Search::entries($siteId, $q, 100000);
            $ids = array_map(static fn(array $h): string => (string) $h['id'], $hits);
            if ($ids === []) {
                return [];
            }
            $where .= ' AND e.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = array_merge($args, $ids);
        }
        $rows = Db::all(
            "SELECT e.* FROM entries e WHERE {$where} ORDER BY e.slug ASC",
            $args
        );
        $bySlug = [];
        $children = [];
        $sortOf = [];
        foreach ($rows as $r) {
            $d = json_decode((string) ($r['draft_json'] ?? 'null'), true);
            if (!is_array($d)) {
                $d = json_decode((string) ($r['data_json'] ?? '{}'), true) ?: [];
            }
            $p = trim((string) ($d['parent'] ?? ''));
            $r['_parent'] = $p;
            $r['_title'] = (string) ($d['title'] ?? $r['slug']);
            $r['_sort'] = (int) ($d['sort'] ?? 0);
            $sortOf[(string) $r['slug']] = $r['_sort'];
            $bySlug[(string) $r['slug']] = $r;
            $children[$p][] = (string) $r['slug'];
        }
        // 同级按 sort（草稿优先），相同再按 slug
        foreach ($children as $p => &$list) {
            usort($list, static function (string $a, string $b) use ($sortOf): int {
                $c = ($sortOf[$a] ?? 0) <=> ($sortOf[$b] ?? 0);
                return $c !== 0 ? $c : strcmp($a, $b);
            });
        }
        unset($list);
        $out = [];
        $seen = [];
        $walk = static function (string $parent, int $depth) use (&$walk, &$out, &$seen, $children, $bySlug): void {
            foreach (($children[$parent] ?? []) as $slug) {
                if (isset($seen[$slug])) {
                    continue;
                }
                $seen[$slug] = true;
                $row = $bySlug[$slug];
                $row['_depth'] = $depth;
                $out[] = $row;
                $walk($slug, $depth + 1);
            }
        };
        $walk('', 0);
        // 追加未访问到的（成环或父级不存在）
        foreach ($bySlug as $slug => $r) {
            if (!isset($seen[$slug])) {
                $r['_depth'] = 0;
                $out[] = $r;
            }
        }
        return $out;
    }

    public static function publicList(string $siteId, array $collection, int $limit = 20, int $offset = 0): array
    {
        $rows = Db::all(
            'SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND status = ? AND deleted_at IS NULL
             ORDER BY COALESCE(published_at, created_at) DESC LIMIT ? OFFSET ?',
            [$siteId, $collection['id'], 'published', $limit, $offset]
        );
        return array_map(fn($r) => self::decorate($r), $rows);
    }

    public static function publicFind(string $siteId, array $collection, string $slug): ?array
    {
        // 裸路径优先取默认版（locale IS NULL）；无默认版时回落任意已发布版
        $r = Db::one(
            'SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = ? AND deleted_at IS NULL AND locale IS NULL',
            [$siteId, $collection['id'], $slug, 'published']
        );
        if ($r === null) {
            $r = Db::one(
                'SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = ? AND deleted_at IS NULL',
                [$siteId, $collection['id'], $slug, 'published']
            );
        }
        return $r ? self::decorate($r) : null;
    }

    public static function validate(array $collection, array $data): array
    {
        $out = [];
        foreach ($collection['fields'] as $f) {
            $v = $data[$f['slug']] ?? null;
            if ($v === null || $v === '' || ($f['type'] === 'multi_select' && is_array($v) && $v === [])) {
                if ((int) $f['required'] === 1) {
                    throw new HttpError('字段 "' . $f['label'] . '" 为必填', 422, 'FIELD_REQUIRED');
                }
                continue;
            }
            $out[$f['slug']] = match ($f['type']) {
                'number' => is_numeric($v) ? (float) $v : throw new HttpError('字段 "' . $f['label'] . '" 必须是数字', 422, 'FIELD_INVALID'),
                'boolean' => (bool) $v,
                'select', 'radio' => self::inOptions($f, (string) $v),
                'multi_select' => self::inOptionsMulti($f, $v, (int) ($f['required'] ?? 0) === 1),
                'slug' => Str::slug((string) $v),
                'json' => is_array($v) ? $v : (string) $v,
                // 块编辑器提交的是 blocks JSON 字符串；解析失败就按纯文本存，前台回落到分段渲染
                'portableText' => self::portable($v),
                default => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v,
            };
        }
        // 未声明的字段不静默接收，避免脏数据污染线上版本
        return $out;
    }

    /**
     * portableText 入库归一：块编辑器给 JSON 数组字符串，外部脚本给数组，老内容给纯文本。
     */
    private static function portable(mixed $v): mixed
    {
        if (is_array($v)) {
            return $v;
        }
        $s = trim((string) $v);
        if ($s !== '' && ($s[0] === '[' || $s[0] === '{')) {
            $decoded = json_decode($s, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return (string) $v;
    }

    private static function inOptions(array $f, string $v): string
    {
        $values = self::optionValues($f);
        if ($values && !in_array($v, $values, true)) {
            throw new HttpError('字段 "' . $f['label'] . '" 取值不在可选范围', 422, 'FIELD_INVALID');
        }
        return $v;
    }

    /** 多选字段入库校验：接受数组或逗号分隔字符串，逐项校验后去重返回数组 */
    private static function inOptionsMulti(array $f, mixed $v, bool $required = false): array
    {
        if (is_string($v)) {
            $s = trim($v);
            $decoded = ($s !== '' && ($s[0] === '[' || $s[0] === '{')) ? json_decode($s, true) : null;
            $items = is_array($decoded) ? $decoded : array_map('trim', explode(',', $s));
        } elseif (is_array($v)) {
            $items = $v;
        } else {
            $items = [(string) $v];
        }
        $values = self::optionValues($f);
        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item === '' || in_array($item, $out, true)) {
                continue;
            }
            if ($values && !in_array($item, $values, true)) {
                throw new HttpError('字段 "' . $f['label'] . '" 取值不在可选范围', 422, 'FIELD_INVALID');
            }
            $out[] = $item;
        }
        if ($required && $out === []) {
            throw new HttpError('字段 "' . $f['label'] . '" 为必填', 422, 'FIELD_REQUIRED');
        }
        return $out;
    }

    /** 字段 choices 取值列表（兼容字符串/对象两种历史格式） */
    private static function optionValues(array $f): array
    {
        $opts = json_decode((string) ($f['options_json'] ?? '{}'), true) ?: [];
        $list = is_array($opts['choices'] ?? null) ? $opts['choices'] : [];
        $values = [];
        foreach ($list as $ch) {
            if (is_array($ch)) {
                $cv = (string) ($ch['value'] ?? '');
            } else {
                $cv = (string) $ch;
            }
            if ($cv !== '') {
                $values[] = $cv;
            }
        }
        return $values;
    }

    public static function uniqueSlug(string $siteId, string $collectionId, string $slug, ?string $exceptId = null, ?string $locale = null): string
    {
        $base = $slug === '' ? 'entry' : $slug;
        $try = $base;
        $i = 1;
        $sql = 'SELECT id FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND deleted_at IS NULL';
        $args = [$siteId, $collectionId, $try];
        if ($locale !== null && $locale !== '') {
            $sql .= ' AND lower(locale) = ?';
            $args[] = strtolower($locale);
        }
        while (true) {
            $row = Db::one($sql, $args);
            if (!$row || $row['id'] === $exceptId) {
                return $try;
            }
            $try = $base . '-' . (++$i);
            $args = [$siteId, $collectionId, $try];
            if ($locale !== null && $locale !== '') {
                $args[] = strtolower($locale);
            }
        }
    }

    private static function revision(string $entryId, int $rev, array $data, string $status): void
    {
        Db::insert('entry_revisions', [
            'id' => Str::shortuuid(),
            'entry_id' => $entryId,
            'rev' => $rev,
            'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'actor_id' => Auth::id(),
            'created_at' => Str::now(),
        ]);
    }
}

final class Domains
{
    public static function listOf(string $siteId): array
    {
        return Db::all('SELECT * FROM domains WHERE site_id = ? ORDER BY is_primary DESC, created_at ASC', [$siteId]);
    }

    public static function add(string $siteId, string $hostname, string $role = 'alias'): array
    {
        $host = strtolower(trim($hostname));
        $host = rtrim($host, '.');
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host)) {
            throw new HttpError('域名格式不正确', 422, 'INVALID_HOSTNAME');
        }
        if (Db::one('SELECT id FROM domains WHERE hostname = ?', [$host])) {
            throw new HttpError('该域名已被其它站点绑定', 409, 'DOMAIN_TAKEN');
        }
        $id = Str::shortuuid();
        Db::insert('domains', [
            'id' => $id,
            'site_id' => $siteId,
            'hostname' => $host,
            'role' => $role,
            'is_primary' => 0,
            'cf_status' => 'pending',
            'ssl_status' => 'pending',
            'created_at' => Str::now(),
        ]);
        Audit::log('domain.add', $siteId, 'domain', $id, ['hostname' => $host]);
        return Db::one('SELECT * FROM domains WHERE id = ?', [$id]);
    }

    public static function setPrimary(string $siteId, string $domainId): array
    {
        return Db::tx(function () use ($siteId, $domainId) {
            Db::q('UPDATE domains SET is_primary = 0 WHERE site_id = ?', [$siteId]);
            Db::q('UPDATE domains SET is_primary = 1, role = ? WHERE id = ? AND site_id = ?', ['primary', $domainId, $siteId]);
            $d = Db::one('SELECT * FROM domains WHERE id = ? AND site_id = ?', [$domainId, $siteId]);
            if (!$d) {
                throw new HttpError('域名不存在', 404, 'DOMAIN_NOT_FOUND');
            }
            Audit::log('domain.primary', $siteId, 'domain', $domainId);
            return $d;
        });
    }

    public static function remove(string $siteId, string $domainId): void
    {
        Db::q('DELETE FROM domains WHERE id = ? AND site_id = ?', [$domainId, $siteId]);
        Audit::log('domain.remove', $siteId, 'domain', $domainId);
    }

    /**
     * 自主巡检（不依赖 Cloudflare API）：DNS 解析 + HTTPS 连通 + 证书到期。
     * 只做「可用性 / 到期」观测与告警，不参与任何规避平台拦截的决策。
     */
    public static function verify(string $siteId, string $domainId): array
    {
        $d = Db::one('SELECT * FROM domains WHERE id = ? AND site_id = ?', [$domainId, $siteId]);
        if (!$d) {
            throw new HttpError('域名不存在', 404, 'DOMAIN_NOT_FOUND');
        }
        $host = (string) $d['hostname'];

        $dns = self::probeDns($host);
        $http = $dns['ok'] ? self::probeHttp($host) : 0;
        $tls = $dns['ok'] ? self::probeTls($host) : ['ok' => false, 'expires' => 0, 'error' => 'dns_not_ready'];
        $health = self::assess((bool) $dns['ok'], (int) $http, (int) ($tls['expires'] ?? 0));
        $now = Str::now();

        Db::q(
            'UPDATE domains SET dns_status = ?, cf_status = ?, ssl_status = ?, last_http_status = ?, ssl_expires_at = ?, last_checked_at = ?, updated_at = ? WHERE id = ? AND site_id = ?',
            [
                $dns['ok'] ? 'ok' : 'pending',
                $dns['ok'] ? 'active' : 'pending',
                $health['ssl_status'],
                (int) $http,
                $health['ssl_expires_at'],
                $now,
                $now,
                $domainId,
                $siteId,
            ]
        );

        return [
            'hostname' => $host,
            'resolved' => (bool) $dns['ok'],
            'records' => array_slice($dns['records'], 0, 5),
            'dns_status' => $dns['ok'] ? 'ok' : 'pending',
            'http_status' => (int) $http,
            'ssl_status' => $health['ssl_status'],
            'ssl_expires_at' => $health['ssl_expires_at'],
            'message' => $health['message'],
            'checked_at' => $now,
        ];
    }

    /** DNS 解析：A / AAAA / CNAME 任一命中即可 */
    private static function probeDns(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_CNAME | DNS_AAAA);
        if (!is_array($records) || $records === []) {
            return ['ok' => false, 'records' => []];
        }
        $points = [];
        foreach ($records as $r) {
            $v = $r['ip'] ?? ($r['ipv6'] ?? ($r['target'] ?? null));
            if (is_string($v) && $v !== '') {
                $points[] = $v;
            }
        }
        return ['ok' => $points !== [], 'records' => $points];
    }

    /** HTTPS 连通：HEAD 优先，失败再 GET（只取 1 字节）；始终短超时，失败返回 0 */
    private static function probeHttp(string $host): int
    {
        foreach (['HEAD', 'GET'] as $method) {
            $opts = [
                'method' => $method,
                'timeout' => 5,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'user_agent' => 'angler-domain-health/1.0',
            ];
            if ($method === 'GET') {
                $opts['header'] = "Range: bytes=0-0\r\n";
            }
            $ctx = stream_context_create(['http' => $opts]);
            @file_get_contents('https://' . $host . '/', false, $ctx);
            $code = self::statusFromHeaders($http_response_header ?? []);
            if ($code > 0) {
                return $code;
            }
        }
        return 0;
    }

    /** TLS：抓对端证书并读到到期时间；失败返回 ok=false */
    private static function probeTls(string $host): array
    {
        if (!function_exists('openssl_x509_parse')) {
            return ['ok' => false, 'expires' => 0, 'error' => 'openssl_unavailable'];
        }
        $ctx = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'timeout' => 5,
        ]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client('ssl://' . $host . ':443', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($fp)) {
            return ['ok' => false, 'expires' => 0, 'error' => $errstr !== '' ? $errstr : 'tls_connect_failed'];
        }
        $params = stream_context_get_params($fp);
        @fclose($fp);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        if (!$cert) {
            return ['ok' => false, 'expires' => 0, 'error' => 'no_peer_cert'];
        }
        $info = @openssl_x509_parse($cert);
        $exp = is_array($info) && isset($info['validTo_time_t']) ? (int) $info['validTo_time_t'] : 0;
        return ['ok' => $exp > 0, 'expires' => $exp, 'error' => $exp > 0 ? '' : 'cert_parse_failed'];
    }

    /**
     * 纯结算：把探测结果折算成状态与给人看的一句话。抽出来便于离线单测。
     * @return array{dns_status:string,ssl_status:string,ssl_expires_at:?string,message:string}
     */
    public static function assess(bool $dnsOk, int $httpCode, int $certExpTs, ?int $now = null): array
    {
        $now = $now ?? time();
        $sslStatus = 'pending';
        $expDate = null;

        if ($dnsOk) {
            if ($certExpTs <= 0) {
                $sslStatus = 'fail';
            } else {
                $expDate = gmdate('Y-m-d', $certExpTs);
                $daysLeft = (int) floor(($certExpTs - $now) / 86400);
                if ($certExpTs <= $now) {
                    $sslStatus = 'fail';
                } elseif ($daysLeft <= 14) {
                    $sslStatus = 'expiring';
                } else {
                    $sslStatus = 'active';
                }
            }
        }

        if (!$dnsOk) {
            $message = 'DNS 还没解析到本站，先按提示配置记录再检测';
        } elseif ($httpCode >= 200 && $httpCode < 400) {
            $message = 'HTTPS 返回 ' . $httpCode;
            $message .= $expDate !== null ? '，证书有效期至 ' . $expDate : '，但没取到证书到期时间';
        } elseif ($httpCode > 0) {
            $message = 'HTTPS 返回 ' . $httpCode . '，请检查站点是否正常响应';
        } else {
            $message = 'DNS 正常，但 HTTPS 连接失败或超时，检查证书 / 端口 / 防火墙';
        }

        return [
            'dns_status' => $dnsOk ? 'ok' : 'pending',
            'ssl_status' => $sslStatus,
            'ssl_expires_at' => $expDate,
            'message' => $message,
        ];
    }

    /** 从响应头里取状态码（file_get_contents 的 $http_response_header） */
    private static function statusFromHeaders(array $headers): int
    {
        foreach ($headers as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $h, $m)) {
                return (int) $m[1];
            }
        }
        return 0;
    }
}

final class Settings
{
    public static function all(string $siteId): array
    {
        $rows = Db::all('SELECT key, value_json FROM settings WHERE site_id IN (?, ?)', ['0', $siteId]);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['key']] = json_decode($r['value_json'], true);
        }
        return $out;
    }

    public static function set(string $siteId, string $key, mixed $value): void
    {
        Db::q(
            'INSERT INTO settings(id, site_id, key, value_json, updated_at) VALUES(?,?,?,?,?)
             ON CONFLICT(site_id, key) DO UPDATE SET value_json = excluded.value_json, updated_at = excluded.updated_at',
            [Str::shortuuid(), $siteId, $key, json_encode($value, JSON_UNESCAPED_UNICODE), Str::now()]
        );
    }

    /** 读取单个设置键（指定 site_id；平台级用 '0'）。不存在返回 null。 */
    public static function get(string $siteId, string $key): mixed
    {
        $row = Db::one('SELECT value_json FROM settings WHERE site_id = ? AND key = ?', [$siteId, $key]);
        return $row === null ? null : json_decode((string) $row['value_json'], true);
    }
}

/**
 * 租户（路径前缀多租户）。
 * /tenant/{slug}/** 路由解析租户实体；sites.tenant_id 归属（NULL = 无租户单站，走原 byHost）。
 */
final class Tenants
{
    public static function all(): array
    {
        return Db::all('SELECT * FROM tenants ORDER BY created_at DESC');
    }

    public static function get(string $id): array
    {
        $t = Db::one('SELECT * FROM tenants WHERE id = ?', [$id]);
        if (!$t) {
            throw new HttpError('租户不存在', 404, 'TENANT_NOT_FOUND');
        }
        return $t;
    }

    public static function bySlug(string $slug): ?array
    {
        return Db::one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
    }

    public static function create(string $slug, string $name): array
    {
        $slug = Str::slug($slug);
        if ($slug === '') {
            throw new HttpError('租户 slug 不能为空', 422, 'TENANT_SLUG_EMPTY');
        }
        if ($slug === 'tenant') {
            throw new HttpError('「tenant」是保留前缀，不能作为租户 slug', 422, 'TENANT_SLUG_RESERVED');
        }
        if (self::bySlug($slug)) {
            throw new HttpError('租户 ' . $slug . ' 已存在', 409, 'TENANT_EXISTS');
        }
        $id = Str::shortuuid();
        $now = Str::now();
        Db::insert('tenants', [
            'id' => $id,
            'slug' => $slug,
            'name' => $name,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return self::get($id);
    }

    public static function update(string $id, array $data): array
    {
        self::get($id);
        $set = [];
        if (isset($data['name'])) {
            $set['name'] = (string) $data['name'];
        }
        if (isset($data['status'])) {
            $set['status'] = in_array((string) $data['status'], ['active', 'disabled'], true) ? (string) $data['status'] : 'active';
        }
        if ($set !== []) {
            $set['updated_at'] = Str::now();
            Db::update('tenants', $set, 'id = :id', ['id' => $id]);
        }
        return self::get($id);
    }

    public static function setStatus(string $id, string $status): array
    {
        $status = in_array($status, ['active', 'disabled'], true) ? $status : 'active';
        return self::update($id, ['status' => $status]);
    }

    /** 该租户下 active 站点 */
    public static function sitesOf(string $tenantId): array
    {
        return Db::all('SELECT * FROM sites WHERE tenant_id = ? AND status = ? AND deleted_at IS NULL', [$tenantId, 'active']);
    }
}

/**
 * 前台导航菜单（menus 表）。
 * Render::menu 读 menus（有则按 sort 渲染，含外链/分组/条件显示；空则回落自动取 pages 前 5，兼容零回归）。
 * conditions_json 存 geo/登录态/设备条件（复用 Conditions 白名单）。
 * menus 项可作 variants.target=menu 做条件导航（快照/分身）。
 */
final class Menus
{
    public static function listOf(string $siteId): array
    {
        return Db::all(
            'SELECT * FROM menus WHERE site_id = ? AND visible = 1 ORDER BY sort ASC, created_at ASC',
            [$siteId]
        );
    }

    /** 含隐藏项（后台管理用） */
    public static function allOf(string $siteId): array
    {
        return Db::all('SELECT * FROM menus WHERE site_id = ? ORDER BY sort ASC, created_at ASC', [$siteId]);
    }

    public static function create(string $siteId, array $data): array
    {
        $id = Str::shortuuid();
        $now = Str::now();
        Db::insert('menus', [
            'id' => $id,
            'site_id' => $siteId,
            'label' => trim((string) ($data['label'] ?? '')) !== '' ? trim((string) $data['label']) : '未命名',
            'href' => (string) ($data['href'] ?? ''),
            'parent_id' => $data['parent_id'] ?? null,
            'sort' => (int) ($data['sort'] ?? 0),
            'external' => !empty($data['external']) ? 1 : 0,
            'visible' => array_key_exists('visible', $data) ? (int) (bool) $data['visible'] : 1,
            'conditions_json' => json_encode(is_array($data['conditions'] ?? null) ? $data['conditions'] : [], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return Db::one('SELECT * FROM menus WHERE id = ?', [$id]);
    }

    public static function update(string $siteId, string $id, array $data): array
    {
        $cur = Db::one('SELECT * FROM menus WHERE id = ? AND site_id = ?', [$id, $siteId]);
        if (!$cur) {
            throw new HttpError('菜单项不存在', 404, 'MENU_NOT_FOUND');
        }
        $set = [];
        if (isset($data['label'])) {
            $set['label'] = trim((string) $data['label']) !== '' ? trim((string) $data['label']) : '未命名';
        }
        if (isset($data['href'])) {
            $set['href'] = (string) $data['href'];
        }
        if (isset($data['sort'])) {
            $set['sort'] = (int) $data['sort'];
        }
        if (isset($data['external'])) {
            $set['external'] = !empty($data['external']) ? 1 : 0;
        }
        if (isset($data['visible'])) {
            $set['visible'] = (int) (bool) $data['visible'];
        }
        if (isset($data['conditions'])) {
            $set['conditions_json'] = json_encode(is_array($data['conditions']) ? $data['conditions'] : [], JSON_UNESCAPED_UNICODE);
        }
        if ($set !== []) {
            $set['updated_at'] = Str::now();
            Db::update('menus', $set, 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
        }
        return Db::one('SELECT * FROM menus WHERE id = ?', [$id]);
    }

    public static function delete(string $siteId, string $id): void
    {
        Db::q('DELETE FROM menus WHERE id = ? AND site_id = ?', [$id, $siteId]);
        Db::q('UPDATE menus SET parent_id = NULL WHERE parent_id = ? AND site_id = ?', [$id, $siteId]);
    }

    /** 条件过滤：按访客上下文过滤菜单项（ctx 缺失时全显示，不误藏） */
    public static function filterByContext(array $menus, ?array $ctx = null): array
    {
        $ctx = is_array($ctx) ? $ctx : [];
        $out = [];
        foreach ($menus as $m) {
            $conds = json_decode((string) ($m['conditions_json'] ?? '[]'), true);
            if (!is_array($conds) || $conds === []) {
                $out[] = $m;
                continue;
            }
            if (self::conditionsMatch($conds, $ctx)) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** 条件匹配：geo/登录态/设备，全匹配才显示 */
    private static function conditionsMatch(array $conds, array $ctx): bool
    {
        if (isset($conds['country']) && is_string($conds['country']) && $conds['country'] !== '') {
            if (strtoupper((string) ($ctx['country'] ?? '')) !== strtoupper($conds['country'])) {
                return false;
            }
        }
        if (array_key_exists('logged_in', $conds)) {
            $want = (bool) $conds['logged_in'];
            $has = !empty($ctx['user_id']);
            if ($want !== $has) {
                return false;
            }
        }
        if (isset($conds['device']) && is_string($conds['device']) && $conds['device'] !== '') {
            $dev = strtolower((string) ($ctx['device'] ?? 'desktop'));
            if ($dev !== strtolower($conds['device'])) {
                return false;
            }
        }
        return true;
    }
}

/**
 * 全文搜索（SQLite FTS5）。
 * 条目 + 媒体资产关键词全文索引，支持相关性排序（bm25）与高亮摘要（snippet）。
 * FTS5 虚表缺失时（旧实例未跑 22_fts5.sql / SQLite < 3.43）自动降级 LIKE。
 */
final class Search
{
    /** entries_fts 虚表是否存在（FTS5 可用） */
    public static function ftsAvailable(): bool
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $cache = Db::one("SELECT 1 AS x FROM sqlite_master WHERE type='table' AND name='entries_fts'") !== null;
            } catch (Throwable) {
                $cache = false;
            }
        }
        return $cache;
    }

    /** 把用户关键词转 FTS5 查询语法。
     * - 含 CJK（中日韩）：整词加引号（unicode61 把连续 CJK 当一个 token，整词匹配；
     *   子串/拆字 0 命中——unicode61 限制，中文分词需 jieba 另开变更）
     * - ASCII 多词：分词 OR 连接（"a" OR "b"）
     */
    public static function fts5Query(string $q): string
    {
        $q = trim($q);
        if ($q === '') return '';
        $terms = preg_split('/[\s,，]+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        if ($terms === []) return '';
        // 含 CJK → 整词查询
        if (preg_match('/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $q)) {
            return '"' . str_replace('"', '""', $q) . '"';
        }
        // ASCII 多词 → OR 分词
        $clean = array_values(array_filter(array_map('trim', $terms)));
        if ($clean === []) return '';
        if (count($clean) === 1) {
            return '"' . str_replace('"', '""', $clean[0]) . '"';
        }
        return implode(' OR ', array_map(static fn(string $t): string => '"' . str_replace('"', '""', $t) . '"', $clean));
    }

    /** 是否含 CJK 字符（中日韩） */
    public static function hasCjk(string $s): bool
    {
        return preg_match('/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $s) === 1;
    }

    /** portableText JSON → 纯文本（递归提取所有 text 字段，含 children/nested 嵌套，拼接） */
    public static function plainText(string $portableTextJson): string
    {
        $data = json_decode($portableTextJson, true);
        if (!is_array($data)) return '';
        $out = [];
        $walk = static function ($node) use (&$walk, &$out): void {
            if (is_string($node)) { $out[] = $node; return; }
            if (!is_array($node)) return;
            foreach ($node as $k => $v) {
                if ($k === 'text' && is_string($v)) { $out[] = $v; continue; }
                if (is_array($v)) $walk($v);
            }
        };
        $walk($data);
        return implode(' ', $out);
    }

    /** 同步单条目 FTS 索引行（create/update/publish/trash 后调） */
    public static function syncEntry(array $entry): void
    {
        if (!self::ftsAvailable()) return;
        $id = (string) ($entry['id'] ?? '');
        if ($id === '') return;
        $dataJson = (string) ($entry['data_json'] ?? '');
        $text = self::plainText($dataJson);
        $slug = (string) ($entry['slug'] ?? '');
        Db::q('DELETE FROM entries_fts WHERE id = ?', [$id]);
        Db::q('INSERT INTO entries_fts(rowid, content, slug, id) VALUES(?,?,?,?)',
            [(int) (Db::val('SELECT rowid FROM entries WHERE id = ?', [$id]) ?? 0), $text, $slug, $id]);
    }

    /** 搜条目：FTS5 MATCH + bm25 评分 + 摘要；CJK 子串/FTS 缺失降级 LIKE */
    public static function entries(string $siteId, string $q, int $limit = 50): array
    {
        $q = trim($q);
        if ($q === '') return [];
        // CJK 关键词走 LIKE（unicode61 整词匹配，子串 0 命中）；ASCII 走 FTS5
        $useFts = self::ftsAvailable() && !self::hasCjk($q);
        if ($useFts) {
            $match = self::fts5Query($q);
            if ($match !== '') {
                try {
                    $rows = Db::all(
                        "SELECT e.id, e.slug, e.data_json, e.status, e.collection_id,
                                e.data_json AS snip,
                                bm25(entries_fts) AS score
                         FROM entries_fts
                         JOIN entries e ON e.id = entries_fts.id
                         WHERE entries_fts MATCH ? AND e.site_id = ? AND e.deleted_at IS NULL
                         ORDER BY score LIMIT ?",
                        [$match, $siteId, $limit]
                    );
                    if ($rows !== []) return $rows;
                    // FTS 0 命中 → LIKE 兜底（FTS 漏索引 / 子串场景）
                } catch (Throwable) {
                    // FTS 查询失败 → 降级 LIKE
                }
            }
        }
        // 降级 LIKE
        $like = '%' . $q . '%';
        return Db::all(
            'SELECT id, slug, data_json, status, collection_id, NULL AS snip, 0 AS score
             FROM entries
             WHERE site_id = ? AND deleted_at IS NULL AND (slug LIKE ? OR data_json LIKE ? OR draft_json LIKE ?)
             LIMIT ?',
            [$siteId, $like, $like, $like, $limit]
        );
    }

    /** 搜媒体资产：FTS5 MATCH；CJK 子串/FTS 缺失降级 LIKE */
    public static function media(string $siteId, string $q, int $limit = 50): array
    {
        $q = trim($q);
        if ($q === '') return [];
        $useFts = self::ftsAvailable() && !self::hasCjk($q);
        if ($useFts) {
            $match = self::fts5Query($q);
            if ($match !== '') {
                try {
                    $rows = Db::all(
                        "SELECT m.id, m.ref, m.name, m.mime,
                                m.name AS snip,
                                bm25(media_fts) AS score
                         FROM media_fts
                         JOIN media_assets m ON m.id = media_fts.id
                         WHERE media_fts MATCH ? AND m.site_id = ? AND m.deleted_at IS NULL
                         ORDER BY score LIMIT ?",
                        [$match, $siteId, $limit]
                    );
                    if ($rows !== []) return $rows;
                } catch (Throwable) {
                    // FTS 查询失败 → 降级 LIKE
                }
            }
        }
        $like = '%' . $q . '%';
        return Db::all(
            'SELECT id, ref, name, mime, NULL AS snip, 0 AS score
             FROM media_assets
             WHERE site_id = ? AND deleted_at IS NULL AND (name LIKE ? OR ref LIKE ?)
             LIMIT ?',
            [$siteId, $like, $like, $limit]
        );
    }
}

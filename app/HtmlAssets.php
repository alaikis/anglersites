<?php
declare(strict_types=1);

/* ============================================================
 * HTML 资源分析 / 替换 / 自动修正
 *
 * 扫描原始 HTML（图、视频、音频、内联背景）中的媒体地址，
 * 供编辑器「HTML 资源」面板选择替换目标与一键修正。
 * 纯字符串处理，不依赖 DOM 扩展，便于 CLI 测试。
 * ============================================================ */

final class HtmlAssets
{
    private const ATTR_RE = '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/';

    /**
     * @return array{assets:array<int,array>,total:int,unique:int}
     */
    public static function scan(string $html): array
    {
        $assets = [];
        if ($html === '') {
            return ['assets' => [], 'total' => 0, 'unique' => 0];
        }
        $total = 0;
        $add = static function (string $kind, string $url, string $role = '') use (&$assets, &$total): void {
            $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($url === '' || self::isIgnoredUrl($url)) {
                return;
            }
            $total++;
            $key = $kind . '|' . $url;
            if (!isset($assets[$key])) {
                $mid = self::mediaId($url);
                $assets[$key] = [
                    'kind' => $kind,
                    'url' => $url,
                    'role' => $role,
                    'count' => 0,
                    'media_id' => $mid,
                    'external' => preg_match('#^https?://#i', $url) === 1,
                    'protocol_relative' => str_starts_with($url, '//'),
                    'ext' => self::ext($url),
                ];
            }
            if ($role !== '' && $assets[$key]['role'] === '') {
                $assets[$key]['role'] = $role;
            }
            $assets[$key]['count']++;
        };

        if (preg_match_all('/<([a-zA-Z][a-zA-Z0-9:-]*)\b([^>]*)>/s', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $tagMatch) {
                $tag = strtolower($tagMatch[1]);
                $attrs = self::parseAttrs($tagMatch[2]);
                if ($tag === 'img') {
                    if (isset($attrs['src'])) {
                        $add('image', $attrs['src'], 'img');
                    }
                    if (isset($attrs['data-src'])) {
                        $add('image', $attrs['data-src'], 'lazy');
                    }
                    if (isset($attrs['srcset'])) {
                        foreach (explode(',', $attrs['srcset']) as $part) {
                            $u = trim(explode(' ', trim($part))[0]);
                            if ($u !== '') {
                                $add('image', $u, 'srcset');
                            }
                        }
                    }
                } elseif ($tag === 'video') {
                    if (isset($attrs['src'])) {
                        $add('video', $attrs['src'], 'video');
                    }
                    if (isset($attrs['poster'])) {
                        $add('image', $attrs['poster'], 'poster');
                    }
                } elseif ($tag === 'source') {
                    if (isset($attrs['src'])) {
                        $type = strtolower((string) ($attrs['type'] ?? ''));
                        $ext = self::ext($attrs['src']);
                        $kind = str_starts_with($type, 'video/') ? 'video'
                            : (str_starts_with($type, 'audio/') ? 'audio'
                                : (in_array($ext, ['mp4', 'webm', 'mov', 'm3u8', 'ogv'], true) ? 'video' : 'image'));
                        $add($kind, $attrs['src'], 'source');
                    }
                } elseif ($tag === 'audio') {
                    if (isset($attrs['src'])) {
                        $add('audio', $attrs['src'], 'audio');
                    }
                }
                if (isset($attrs['background'])) {
                    $add('background', $attrs['background'], 'background');
                }
                if (isset($attrs['style'])) {
                    self::collectStyleUrls($attrs['style'], $add);
                }
            }
        }

        $list = array_values($assets);
        usort($list, static fn(array $a, array $b): int => ($a['kind'] === $b['kind']) ? strcmp($a['url'], $b['url']) : strcmp($a['kind'], $b['kind']));
        return ['assets' => $list, 'total' => $total, 'unique' => count($list)];
    }

    /**
     * 按 URL 映射批量替换并返回新 HTML。
     * @param array<int|string,string> $map oldUrl => newUrl
     * @return array{html:string,replaced:int}
     */
    public static function replace(string $html, array $map): array
    {
        $replaced = 0;
        foreach ($map as $old => $new) {
            $old = trim((string) $old);
            $new = self::cleanUrl((string) $new);
            if ($old === '' || $new === '' || $old === $new || self::isIgnoredUrl($old)) {
                continue;
            }
            $variants = array_unique([
                $old,
                htmlspecialchars($old, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                htmlspecialchars($old, ENT_COMPAT, 'UTF-8'),
                str_replace('&', '&amp;', $old),
            ]);
            foreach ($variants as $v) {
                if ($v === '') {
                    continue;
                }
                $html = str_replace($v, $new, $html, $count);
                $replaced += (int) $count;
            }
        }
        return ['html' => $html, 'replaced' => $replaced];
    }

    /**
     * 自动修正 HTML 中常见的媒体写法问题。
     * @return array{html:string,changes:array<int,string>,issues:array<int,string>}
     */
    public static function fix(string $html): array
    {
        $changes = [];
        $issues = [];
        $counts = ['img_alt' => 0, 'img_lazy' => 0, 'video_preload' => 0, 'proto' => 0, 'style_proto' => 0];

        $html = (string) (preg_replace_callback('/<img\b[^>]*>/i', static function (array $m) use (&$counts, &$issues): string {
            $tag = $m[0];
            if (!preg_match('/\balt\s*=/i', $tag)) {
                $tag = preg_replace('/<img\b/i', '<img alt=""', $tag, 1) ?? $tag;
                $counts['img_alt']++;
            }
            if (!preg_match('/\bloading\s*=/i', $tag)) {
                $tag = preg_replace('/<img\b/i', '<img loading="lazy" decoding="async"', $tag, 1) ?? $tag;
                $counts['img_lazy']++;
            }
            $fixed = preg_replace('/(\b(?:src|data-src)\s*=\s*["\'])\/\//i', '$1https://', $tag, 1, $c);
            if ($c > 0) {
                $counts['proto'] += $c;
                $tag = (string) $fixed;
            }
            if (preg_match('/\bsrc\s*=\s*["\']\s*["\']/i', $tag)) {
                $issues[] = '存在 src 为空的图片标签';
            }
            return $tag;
        }, $html) ?? $html);

        $html = (string) (preg_replace_callback('/<video\b[^>]*>/i', static function (array $m) use (&$counts): string {
            $tag = $m[0];
            if (!preg_match('/\bpreload\s*=/i', $tag)) {
                $tag = preg_replace('/<video\b/i', '<video preload="metadata"', $tag, 1) ?? $tag;
                $counts['video_preload']++;
            }
            if (!preg_match('/\bplaysinline\b/i', $tag)) {
                $tag = preg_replace('/<video\b/i', '<video playsinline', $tag, 1) ?? $tag;
            }
            $fixed = preg_replace('/(\b(?:src|poster)\s*=\s*["\'])\/\//i', '$1https://', $tag, 1, $c);
            if ($c > 0) {
                $counts['proto'] += $c;
                $tag = (string) $fixed;
            }
            return $tag;
        }, $html) ?? $html);

        $html = (string) (preg_replace_callback('/<(?:source|audio|iframe)\b[^>]*>/i', static function (array $m) use (&$counts): string {
            $fixed = preg_replace('/(\bsrc\s*=\s*["\'])\/\//i', '$1https://', $m[0], 1, $c);
            if ($c > 0) {
                $counts['proto'] += $c;
                return (string) $fixed;
            }
            return $m[0];
        }, $html) ?? $html);

        $html = (string) (preg_replace_callback('/\bstyle\s*=\s*("[^"]*"|\'[^\']*\')/i', static function (array $m) use (&$counts): string {
            $fixed = preg_replace('/url\(\s*([\'"]?)\/\/\s*/i', 'url($1https://', $m[0], -1, $c);
            if ($c > 0) {
                $counts['style_proto'] += $c;
                return (string) $fixed;
            }
            return $m[0];
        }, $html) ?? $html);

        if ($counts['img_alt'] > 0) {
            $changes[] = '为 ' . $counts['img_alt'] . ' 张图片补充 alt 属性';
        }
        if ($counts['img_lazy'] > 0) {
            $changes[] = '为 ' . $counts['img_lazy'] . ' 张图片添加 loading="lazy" / decoding="async"';
        }
        if ($counts['video_preload'] > 0) {
            $changes[] = '为 ' . $counts['video_preload'] . ' 个视频添加 preload="metadata" 与 playsinline';
        }
        if ($counts['proto'] > 0) {
            $changes[] = '把 ' . $counts['proto'] . ' 处协议相对地址（//）补成 https://';
        }
        if ($counts['style_proto'] > 0) {
            $changes[] = '修正 ' . $counts['style_proto'] . ' 处内联背景图的协议相对地址';
        }
        $scan = self::scan($html);
        foreach ($scan['assets'] as $a) {
            if (!empty($a['protocol_relative'])) {
                $issues[] = '仍有协议相对地址：' . $a['url'];
            }
        }
        return ['html' => $html, 'changes' => $changes, 'issues' => array_values(array_unique($issues))];
    }

    private static function collectStyleUrls(string $style, callable $add): void
    {
        if (stripos($style, 'url(') === false) {
            return;
        }
        if (preg_match_all('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', $style, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $url = trim((string) $hit[2]);
                if ($url !== '') {
                    $add('background', $url, 'style');
                }
            }
        }
    }

    /** 解析 HTML 开标签的属性串为 [name => value]；供 HtmlSlots 等复用 */
    public static function parseAttrs(string $attrStr): array
    {
        $out = [];
        if (preg_match_all(self::ATTR_RE, $attrStr, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $name = strtolower((string) $hit[1]);
                $val = ($hit[2] ?? '') !== '' ? (string) $hit[2] : (($hit[3] ?? '') !== '' ? (string) $hit[3] : (string) ($hit[4] ?? ''));
                if (!isset($out[$name])) {
                    $out[$name] = $val;
                }
            }
        }
        return $out;
    }

    private static function isIgnoredUrl(string $url): bool
    {
        $low = strtolower(trim($url));
        if ($low === '' || str_starts_with($low, '#') || str_starts_with($low, 'data:') || str_starts_with($low, 'javascript:')) {
            return true;
        }
        return str_contains($low, '{{') || str_contains($low, '[[');
    }

    private static function mediaId(string $url): ?string
    {
        if (preg_match('#^/media/([A-Za-z0-9]{4,40})(?:/file)?$#', $url, $m)) {
            return $m[1];
        }
        if (preg_match('#^https?://[^/]+/media/([A-Za-z0-9]{4,40})(?:/file)?$#', $url, $m)) {
            return $m[1];
        }
        return null;
    }

    private static function ext(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        $url = str_replace(['"', "'", '<', '>', "\r", "\n", "\t", ' '], '', $url);
        if ($url === '' || strlen($url) > 2000) {
            return '';
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        return '';
    }
}

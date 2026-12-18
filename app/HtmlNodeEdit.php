<?php
declare(strict_types=1);

/* ============================================================
 * 画布直接编辑：解析 HTML 片段并按「DOM 节点路径」精准改写单个节点。
 *
 * 路径 = 从根开始逐层 childNodes 下标（元素与文本节点都计）。
 * 前端在画布 .blk-html 容器上按同一规则算出路径，服务端只改目标节点的
 * 文本或媒体地址，其余字节保持不变（DOMDocument 往返保留格式）。
 * ============================================================ */

final class HtmlNodeEdit
{
    /**
     * 改写文本节点。
     * @param array<int,int|string> $path
     * @return array{ok:true,html:string}|array{ok:false,error:string,code:string}
     */
    public static function setTextAtPath(string $html, array $path, string $value): array
    {
        [$dom, $root] = self::load($html);
        if ($dom === null || $root === null) {
            return ['ok' => false, 'error' => 'HTML 解析失败', 'code' => 'HTML_INVALID'];
        }
        $node = self::navigate($root, $path);
        if ($node === null) {
            return ['ok' => false, 'error' => '未找到目标节点', 'code' => 'NODE_NOT_FOUND'];
        }
        if ($node->nodeType === XML_TEXT_NODE) {
            $node->nodeValue = $value;
        } elseif ($node->nodeType === XML_ELEMENT_NODE) {
            // 目标若直接是元素：替换其第一个文本子节点，否则补一个文本节点（保留元素本身与属性）
            $textNode = null;
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    $textNode = $child;
                    break;
                }
            }
            if ($textNode !== null) {
                $textNode->nodeValue = $value;
            } else {
                $node->appendChild($dom->createTextNode($value));
            }
        } else {
            return ['ok' => false, 'error' => '目标节点不是可编辑文本', 'code' => 'NODE_NOT_TEXT'];
        }
        return ['ok' => true, 'html' => self::serialize($dom, $root)];
    }

    /**
     * 替换媒体地址：img/video/source/audio 的 src，或元素内联背景 background-image url(...)。
     * @param array<int,int|string> $path
     * @return array{ok:true,html:string,url:string}|array{ok:false,error:string,code:string}
     */
    public static function setMediaAtPath(string $html, array $path, string $url): array
    {
        $url = HtmlAssets::cleanUrl($url);
        if ($url === '') {
            return ['ok' => false, 'error' => '媒体地址无效（仅支持 / 相对路径或 https:// 地址）', 'code' => 'MEDIA_URL_INVALID'];
        }
        [$dom, $root] = self::load($html);
        if ($dom === null || $root === null) {
            return ['ok' => false, 'error' => 'HTML 解析失败', 'code' => 'HTML_INVALID'];
        }
        $node = self::navigate($root, $path);
        if ($node === null || $node->nodeType !== XML_ELEMENT_NODE) {
            return ['ok' => false, 'error' => '未找到媒体元素', 'code' => 'NODE_NOT_FOUND'];
        }
        /** @var DOMElement $node */
        $tag = strtolower($node->nodeName);
        if (in_array($tag, ['img', 'video', 'source', 'audio'], true)) {
            $node->setAttribute('src', $url);
            if ($tag === 'img') {
                $node->removeAttribute('srcset');
            }
            return ['ok' => true, 'html' => self::serialize($dom, $root), 'url' => $url];
        }
        $style = (string) $node->getAttribute('style');
        if ($style !== '' && preg_match('/url\(\s*[\'"]?[^)\'"]*[\'"]?\s*\)/i', $style)) {
            $newStyle = (string) preg_replace_callback(
                '/url\(\s*[\'"]?[^)\'"]*[\'"]?\s*\)/i',
                static fn(): string => 'url("' . $url . '")',
                $style,
                1
            );
            $node->setAttribute('style', $newStyle);
            return ['ok' => true, 'html' => self::serialize($dom, $root), 'url' => $url];
        }
        return ['ok' => false, 'error' => '该元素不含可替换的媒体地址', 'code' => 'MEDIA_TARGET_INVALID'];
    }

    /* ---------------- 内部 ---------------- */

    /** @return array{0:?DOMDocument,1:?DOMElement} */
    private static function load(string $html): array
    {
        if (!class_exists('DOMDocument')) {
            return [null, null];
        }
        if ($html === '') {
            $html = '';
        }
        libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $ok = $dom->loadHTML('<?xml encoding="UTF-8"><div id="__html_node_root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        if (!$ok) {
            return [null, null];
        }
        $root = $dom->getElementById('__html_node_root');
        if ($root === null) {
            $xp = new DOMXPath($dom);
            $found = $xp->query('//*[@id="__html_node_root"]');
            if ($found !== false && $found->length > 0) {
                $root = $found->item(0);
            }
        }
        if ($root === null) {
            return [null, null];
        }
        return [$dom, $root];
    }

    /** @param array<int,int|string> $path */
    private static function navigate(DOMElement $root, array $path): ?DOMNode
    {
        $node = $root;
        foreach ($path as $idx) {
            if (!is_int($idx) && !(is_string($idx) && ctype_digit($idx))) {
                return null;
            }
            $i = (int) $idx;
            if ($i < 0) {
                return null;
            }
            $child = $node->childNodes->item($i);
            if ($child === null) {
                return null;
            }
            $node = $child;
        }
        return $node;
    }

    private static function serialize(DOMDocument $dom, DOMElement $root): string
    {
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= (string) $dom->saveHTML($child);
        }
        return $out;
    }
}

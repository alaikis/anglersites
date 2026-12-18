<?php
declare(strict_types=1);

/* ============================================================
 * 把整站 CSS（含 html/body/:root 规则、@media、@keyframes 等）限定到
 * 指定容器选择器内，避免预览/编辑器画布注入时污染后台页面。
 * 纯字符串处理，不依赖第三方库，便于 CLI 测试。
 * ============================================================ */

final class CssScope
{
    public static function scope(string $css, string $scope): string
    {
        $scope = trim($scope);
        if ($css === '' || $scope === '') {
            return '';
        }
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        return trim(self::process($css, $scope));
    }

    private static function process(string $css, string $scope): string
    {
        $out = '';
        $i = 0;
        $len = strlen($css);
        while ($i < $len) {
            while ($i < $len && ctype_space($css[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $start = $i;
            $brace = self::findTopLevel($css, '{', $i);
            $semi = self::findTopLevel($css, ';', $i);
            // 顶层 at 语句（@import / @charset / @namespace）以 ; 结束
            if ($brace === -1 || ($semi !== -1 && $semi < $brace)) {
                $stmt = trim(substr($css, $start, ($semi === -1 ? $len : $semi + 1) - $start));
                if ($stmt !== '') {
                    $out .= $stmt;
                }
                $i = $semi === -1 ? $len : $semi + 1;
                continue;
            }
            $prelude = trim(substr($css, $start, $brace - $start));
            $end = self::findMatchingBrace($css, $brace);
            if ($end === -1) {
                $out .= substr($css, $start);
                break;
            }
            $inner = substr($css, $brace + 1, $end - $brace - 1);
            $i = $end + 1;
            if ($prelude === '') {
                continue;
            }
            if ($prelude[0] === '@') {
                if (preg_match('/^@(media|supports|layer|container|document|scope)\b/i', $prelude)) {
                    $out .= $prelude . '{' . self::process($inner, $scope) . '}';
                } else {
                    // @keyframes / @font-face / @page 等保持原样
                    $out .= $prelude . '{' . $inner . '}';
                }
                continue;
            }
            $out .= self::scopeSelectors($prelude, $scope) . '{' . $inner . '}';
        }
        return $out;
    }

    private static function scopeSelectors(string $prelude, string $scope): string
    {
        $parts = self::splitTopLevel($prelude, ',');
        $out = [];
        foreach ($parts as $part) {
            $sel = trim($part);
            if ($sel === '') {
                continue;
            }
            $mapped = self::scopeSingle($sel, $scope);
            if (!in_array($mapped, $out, true)) {
                $out[] = $mapped;
            }
        }
        return implode(',', $out);
    }

    private static function scopeSingle(string $sel, string $scope): string
    {
        if (str_starts_with($sel, $scope)) {
            return $sel;
        }
        // html / body / :root 自身（含 html,body 被拆分后的单条）
        if (preg_match('/^(?::root|html|body)$/i', $sel)) {
            return $scope;
        }
        // body.home / html.foo → 作用域上附加类/伪类
        if (preg_match('/^(?::root|html|body)([.:#\[].*)$/i', $sel, $m)) {
            return $scope . $m[1];
        }
        // html/body 后代选择器 → 直接挂到作用域下
        if (preg_match('/^(?::root|html|body)\s+(.+)$/i', $sel, $m)) {
            return $scope . ' ' . trim($m[1]);
        }
        if ($sel === '*') {
            return $scope . ' *';
        }
        return $scope . ' ' . $sel;
    }

    /** 从 $offset 起找不在引号/括号内的字符 */
    private static function findTopLevel(string $css, string $needle, int $offset): int
    {
        $len = strlen($css);
        $quote = '';
        $depth = 0;
        for ($i = $offset; $i < $len; $i++) {
            $ch = $css[$i];
            if ($quote !== '') {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[') {
                $depth++;
                continue;
            }
            if ($ch === ')' || $ch === ']') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth === 0 && $ch === $needle) {
                return $i;
            }
        }
        return -1;
    }

    /** 找与 $open 处 '{' 配对的 '}' */
    private static function findMatchingBrace(string $css, int $open): int
    {
        $len = strlen($css);
        $depth = 0;
        $quote = '';
        for ($i = $open; $i < $len; $i++) {
            $ch = $css[$i];
            if ($quote !== '') {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return -1;
    }

    private static function splitTopLevel(string $s, string $sep): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $quote = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== '') {
                $buf .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $buf .= $s[++$i];
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $buf .= $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                if ($depth > 0) {
                    $depth--;
                }
            }
            if ($depth === 0 && $ch === $sep) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        $out[] = $buf;
        return $out;
    }
}

<?php
declare(strict_types=1);

/**
 * 钩子 / 过滤器：第三方扩展的唯一接入点。
 *
 * 约定：
 *   Hooks::on('事件', callable, 优先级)   注册；优先级小的先跑（默认 10）
 *   Hooks::filter('事件', $value, $payload)  改值：回调返回非 null 就替换当前值
 *   Hooks::emit('事件', $payload)            通知：回调返回值忽略
 *
 * 回调异常不会打断主流程：写日志后继续下一个回调（扩展不能把站点打挂）。
 */
final class Hooks
{
    /** @var array<string,array<int,array<int,callable>>> event => priority => callbacks */
    private static array $listeners = [];

    public static function on(string $event, callable $fn, int $priority = 10): void
    {
        $event = trim($event);
        if ($event === '') {
            return;
        }
        self::$listeners[$event][$priority][] = $fn;
        ksort(self::$listeners[$event]);
    }

    public static function emit(string $event, array $payload = []): void
    {
        foreach (self::callbacks($event) as $fn) {
            try {
                $fn($payload);
            } catch (Throwable $e) {
                self::fail($event, $e);
            }
        }
    }

    public static function filter(string $event, mixed $value, array $payload = []): mixed
    {
        foreach (self::callbacks($event) as $fn) {
            try {
                $out = $fn($value, $payload);
                if ($out !== null) {
                    $value = $out;
                }
            } catch (Throwable $e) {
                self::fail($event, $e);
            }
        }
        return $value;
    }

    public static function has(string $event): bool
    {
        return !empty(self::$listeners[$event]);
    }

    /** @return list<string> */
    public static function events(): array
    {
        return array_keys(self::$listeners);
    }

    /** 测试用：清空全部监听 */
    public static function reset(): void
    {
        self::$listeners = [];
    }

    private static function callbacks(string $event): array
    {
        $out = [];
        foreach (self::$listeners[$event] ?? [] as $fns) {
            foreach ($fns as $fn) {
                $out[] = $fn;
            }
        }
        return $out;
    }

    private static function fail(string $event, Throwable $e): void
    {
        if (class_exists('Log', false)) {
            Log::warn('plugin_hook_failed', ['event' => $event, 'msg' => $e->getMessage()]);
        }
    }
}

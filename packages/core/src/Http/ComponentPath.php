<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

/**
 * Recognises a component call by its path: any path segment equal to '--component'
 * ('/--component/x', '/de/--component/x', '/t/acme/--component/x'). Whatever stands before that
 * segment is the prefix (a locale or an app path scope); the rest is the endpoint's own path.
 *
 * @since 0.104.0
 */
final class ComponentPath
{
    public const string SEGMENT = '--component';

    /** True when a segment of $path is '--component'. @since 0.104.0 */
    public static function isComponentCall(string $path): bool
    {
        return self::split($path) !== null;
    }

    /**
     * [prefix, rest] at the first '--component' segment: '/t/acme/--component/a' gives
     * ['/t/acme', '/--component/a'], '/--component/a' gives ['', '/--component/a']. Null when
     * $path is not a component call.
     *
     * @return array{0: string, 1: string}|null
     * @since 0.104.0
     */
    public static function split(string $path): ?array
    {
        $offset = 0;
        while (($at = strpos($path, '/' . self::SEGMENT, $offset)) !== false) {
            $end = $at + 1 + strlen(self::SEGMENT);
            if ($end === strlen($path) || $path[$end] === '/') {
                return [substr($path, 0, $at), substr($path, $at)];
            }
            $offset = $at + 1;
        }

        return null;
    }
}

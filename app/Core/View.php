<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Plain-PHP templates. Templates must escape output with e(); layouts receive
 * the rendered page as $content.
 */
final class View
{
    /** @var array<string,mixed> data shared with every template */
    private static array $shared = [];
    private static string $basePath = '';

    public static function init(string $basePath): void
    {
        self::$basePath = rtrim($basePath, '/');
    }

    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
    }

    public static function shared(string $key, mixed $default = null): mixed
    {
        return self::$shared[$key] ?? $default;
    }

    /** @param array<string,mixed> $data */
    public static function render(string $template, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = self::renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }
        return self::renderFile($layout, array_merge($data, ['content' => $content]));
    }

    /** @param array<string,mixed> $data */
    public static function partial(string $template, array $data = []): string
    {
        return self::renderFile($template, $data);
    }

    /** @param array<string,mixed> $__data */
    private static function renderFile(string $__template, array $__data): string
    {
        if (!preg_match('#^[a-z0-9_/\-]+$#i', $__template)) {
            throw new RuntimeException('Invalid template name.');
        }
        $__file = self::$basePath . '/' . $__template . '.php';
        if (!is_file($__file)) {
            throw new RuntimeException("View [$__template] not found.");
        }
        extract(array_merge(self::$shared, $__data), EXTR_SKIP);
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}

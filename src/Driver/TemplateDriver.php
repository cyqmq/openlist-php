<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;

/**
 * Port of drivers/template: skeleton driver whose operations report
 * "not implement", useful as a starting point for new drivers.
 */
final class TemplateDriver extends AbstractDriver
{
    public static function info(): array
    {
        return self::metaInfo('Template');
    }

    public function list(string $dir): array
    {
        throw new \RuntimeException('not implement');
    }

    public function get(string $path): Obj
    {
        throw new \RuntimeException('not implement');
    }

    public function exists(string $path): bool
    {
        return false;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        throw new \RuntimeException('not implement');
    }
}

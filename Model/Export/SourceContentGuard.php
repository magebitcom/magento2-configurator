<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Model\Export;

/**
 * Rules for writing CMS content from the database into `source:` files.
 *
 * `configurator:run` includes `source:` files as PHP templates, so content taken
 * from the database must never carry PHP into them, and a database identifier
 * must never steer the file outside the export folder.
 */
class SourceContentGuard
{
    /**
     * Whether the text holds a PHP open tag (`<?php`, `<?=` or a short `<?`).
     *
     * @param string $content
     * @return bool
     */
    public static function containsPhp(string $content): bool
    {
        return str_contains($content, '<?');
    }

    /**
     * Whether a relative path stays inside the folder it is joined to: every
     * "/"-separated part is a plain name, with no empty, "." or ".." parts,
     * backslashes or null bytes.
     *
     * @param string $path
     * @return bool
     */
    public static function isContainedRelativePath(string $path): bool
    {
        if ($path === '' || strpbrk($path, "\\\0") !== false) {
            return false;
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $path, with symlinks in its existing folders resolved, stays inside $directory.
     *
     * @param string $path
     * @param string $directory
     * @return bool
     */
    public static function isInsideDirectory(string $path, string $directory): bool
    {
        $resolvedDirectory = self::resolveExistingPart($directory);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $resolvedParent = self::resolveExistingPart(dirname($path));

        return $resolvedParent === $resolvedDirectory
            || str_starts_with($resolvedParent . '/', rtrim($resolvedDirectory, '/') . '/');
    }

    /**
     * Resolve symlinks in the longest existing leading part of a path, keeping the rest as written.
     *
     * @param string $path
     * @return string
     */
    private static function resolveExistingPart(string $path): string
    {
        $rest = [];
        $current = rtrim($path, '/');
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        while ($current !== '' && $current !== '.' && realpath($current) === false) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            array_unshift($rest, basename($current));
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $current = dirname($current);
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $resolved = $current === '' ? '' : (string) realpath($current);

        return rtrim(rtrim($resolved, '/') . '/' . implode('/', $rest), '/');
    }
}

<?php
/**
 * Copyright (c) 2016 CTI Digital
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Model\Export;

use Magebit\Configurator\Api\ComponentListInterface;
use Magebit\Configurator\Api\ExportableComponentInterface;
use Magebit\Configurator\Api\LoggerInterface;
use Magebit\Configurator\Exception\ComponentException;
use Magento\Framework\App\Filesystem\DirectoryList;
use Symfony\Component\Yaml\Yaml;

/**
 * Reverses configurator components: reads the current DB state via each
 * exportable component and writes it back into that component's source files,
 * so admin-made changes can be captured into version control.
 *
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 */
class Exporter
{
    private const MASTER_PATH = 'app/etc/master.yaml';
    private const YAML_INLINE_DEPTH = 6;
    private const YAML_INDENT = 2;

    /** Aliases whose source files are CSV, used when deriving a default target path. */
    private const CSV_ALIASES = ['rewrites', 'taxrates', 'taxrules', 'customers', 'products', 'tiered_prices'];

    public function __construct(
        private readonly ComponentListInterface $componentList,
        private readonly LoggerInterface $log,
        private readonly DirectoryList $directoryList
    ) {
    }

    /**
     * @param string[] $aliases Component aliases to export; empty = all exportable in master.yaml.
     * @return array{written: string[], skipped: string[], errors: string[]} Files written, aliases skipped, errors.
     */
    public function export(array $aliases, bool $full, ?string $filter, ?string $output, bool $dryRun): array
    {
        $master = $this->readMaster();

        if ($aliases !== []) {
            $targets = $aliases;
        } elseif ($full) {
            // Full export with no explicit components: every exportable component,
            // independent of master.yaml wiring (the point of --all is "dump the DB").
            $targets = array_keys($this->exportableComponents());
        } else {
            // Refresh with no explicit components: only what master.yaml already tracks.
            $targets = array_keys($master);
        }

        $written = [];
        $skipped = [];
        $errors = [];

        foreach ($targets as $alias) {
            $component = $this->componentList->getComponent($alias);
            if (!$component instanceof ExportableComponentInterface) {
                $this->log->logComment(sprintf("Component '%s' is not exportable; skipping.", $alias));
                $skipped[] = $alias;
                continue;
            }

            $sources = isset($master[$alias]['sources']) ? (array) $master[$alias]['sources'] : [];

            // Refresh needs existing source files to rewrite; a full export can always
            // produce output (an explicit --output, the first master source, or a
            // conventional default path), so it is never skipped for lack of sources.
            if (!$full && $sources === []) {
                $this->log->logError(sprintf("No sources defined for '%s' in master.yaml; skipping.", $alias));
                $skipped[] = $alias;
                continue;
            }

            // Resilience: a single component failing must not abort the whole run.
            try {
                $exported = $this->exportComponent(
                    $component,
                    $sources,
                    $alias,
                    $full,
                    $filter,
                    $output,
                    $dryRun,
                    $errors
                );
                foreach ($exported as $path) {
                    $written[] = $path;
                }
            } catch (\Throwable $t) {
                $message = sprintf(
                    "[%s] export failed: %s (%s:%d)",
                    $alias,
                    $t->getMessage(),
                    basename($t->getFile()),
                    $t->getLine()
                );
                $this->log->logError($message);
                $errors[] = $message;
            }
        }

        return ['written' => $written, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Export a single component to its source file(s); returns the paths written.
     *
     * Problems a component records on its ExportContext are appended to $errors.
     *
     * @param ExportableComponentInterface $component
     * @param string[] $sources
     * @param string $alias
     * @param bool $full
     * @param string|null $filter
     * @param string|null $output
     * @param bool $dryRun
     * @param string[] $errors
     * @return string[]
     */
    private function exportComponent(
        ExportableComponentInterface $component,
        array $sources,
        string $alias,
        bool $full,
        ?string $filter,
        ?string $output,
        bool $dryRun,
        array &$errors
    ): array {
        if ($full) {
            // One pass to: an explicit --output, else the first master source, else a
            // conventional default path so an unwired component still exports.
            $target = $output
                ?? (isset($sources[0]) ? $this->resolvePath((string) $sources[0]) : $this->defaultTarget($alias));
            $context = new ExportContext([], true, $filter, $dryRun);
            $data = $component->export($context);
            if ($this->collectContextErrors($alias, $context, $target, $errors)) {
                return [];
            }
            $this->writeFile($target, $data, $dryRun);
            return [$target];
        }

        // Refresh mode: rewrite each source file in place with current DB values.
        $written = [];
        foreach ($sources as $source) {
            $path = $this->resolvePath((string) $source);
            $existing = $this->parseFile($path);
            $context = new ExportContext($existing, false, $filter, $dryRun);
            $data = $component->export($context);
            if ($this->collectContextErrors($alias, $context, $path, $errors)) {
                continue;
            }
            $this->writeFile($path, $data, $dryRun);
            $written[] = $path;
        }

        return $written;
    }

    /**
     * Append the problems a component recorded on its context, prefixed with its alias.
     *
     * An export with problems is incomplete, so its target file is left as it is.
     *
     * @param string $alias
     * @param ExportContext $context
     * @param string $target
     * @param string[] $errors
     * @return bool true when there were problems and the target must not be written
     */
    private function collectContextErrors(
        string $alias,
        ExportContext $context,
        string $target,
        array &$errors
    ): bool {
        if ($context->getErrors() === []) {
            return false;
        }

        foreach ($context->getErrors() as $error) {
            $errors[] = sprintf('[%s] %s', $alias, $error);
        }
        $this->log->logError(sprintf(
            '[%s] Not writing %s: the export is incomplete; it is left as it was.',
            $alias,
            $target
        ));

        return true;
    }

    /**
     * @return array<string, mixed>
     * @throws ComponentException
     */
    private function readMaster(): array
    {
        $path = $this->directoryList->getRoot() . '/' . self::MASTER_PATH;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        if (!file_exists($path)) {
            throw new ComponentException(sprintf('Master YAML does not exist at %s', $path));
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $parsed = Yaml::parse((string) file_get_contents($path));

        return is_array($parsed) ? $parsed : [];
    }

    private function resolvePath(string $source): string
    {
        return $this->directoryList->getRoot() . '/' . ltrim($source, '/');
    }

    /**
     * Exportable components keyed by alias.
     *
     * @return array<string, ExportableComponentInterface>
     */
    private function exportableComponents(): array
    {
        return array_filter(
            $this->componentList->getAllComponents(),
            static fn ($component) => $component instanceof ExportableComponentInterface
        );
    }

    /**
     * Conventional source path for a full export of a component that has no source
     * wired in master.yaml: app/etc/configurator/<StudlyFolder>/<alias>.<ext>.
     */
    private function defaultTarget(string $alias): string
    {
        $folder = str_replace(' ', '', ucwords(str_replace('_', ' ', $alias)));
        $ext = in_array($alias, self::CSV_ALIASES, true) ? 'csv' : 'yaml';

        return $this->directoryList->getRoot() . '/app/etc/configurator/' . $folder . '/' . $alias . '.' . $ext;
    }

    /**
     * @return array
     */
    private function parseFile(string $path): array
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        if (!file_exists($path)) {
            return [];
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $parsed = Yaml::parse((string) file_get_contents($path));

        return is_array($parsed) ? $parsed : [];
    }

    private function writeFile(string $path, array $data, bool $dryRun): void
    {
        // CSV-sourced components (e.g. tax rates, rewrites) export a list of rows
        // (header first); everything else is YAML.
        $content = str_ends_with(strtolower($path), '.csv')
            ? $this->toCsv($data)
            : Yaml::dump($data, self::YAML_INLINE_DEPTH, self::YAML_INDENT, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        if ($dryRun) {
            $this->log->logInfo(sprintf('[dry-run] Would write %s (%d bytes)', $path, strlen($content)));
            return;
        }

        $dir = dirname($path);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        if (!is_dir($dir)) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            mkdir($dir, 0755, true);
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        file_put_contents($path, $content);
        $this->log->logInfo(sprintf('Wrote %s', $path));
    }

    /**
     * @param array $rows List of row arrays (the first row is the header).
     */
    private function toCsv(array $rows): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            fputcsv($handle, (array) $row, ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        fclose($handle);

        return $csv;
    }
}

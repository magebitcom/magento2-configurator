<?php
/**
 * Copyright (c) 2016 CTI Digital
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Model;

use Magebit\Configurator\Api\ComponentInterface;
use Magebit\Configurator\Api\ComponentListInterface;
use Magebit\Configurator\Api\ComponentMode;
use Magebit\Configurator\Api\LoggerInterface;
use Magebit\Configurator\Api\VersionManagementInterface;
use Magebit\Configurator\Exception\ComponentException;
use Magebit\Configurator\Model\ComponentContext;
use Magebit\Configurator\Model\ComponentResult;
use Magebit\Configurator\Model\Processor;
use Magento\Framework\App\State;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\FullModuleList;
use Magento\Framework\Module\Manager;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProcessorTest extends TestCase
{
    private ComponentListInterface&MockObject $componentList;
    private State&MockObject $state;
    private LoggerInterface&MockObject $log;
    private FullModuleList&MockObject $fullModuleList;
    private Dir&MockObject $dir;
    private Manager&MockObject $manager;
    private VersionManagementInterface&MockObject $versionManagement;
    private string $root;
    private Processor $processor;

    protected function setUp(): void
    {
        $this->componentList = $this->createMock(ComponentListInterface::class);
        $this->state = $this->createMock(State::class);
        $this->log = $this->createMock(LoggerInterface::class);
        $this->fullModuleList = $this->createMock(FullModuleList::class);
        $this->dir = $this->createMock(Dir::class);
        $this->manager = $this->createMock(Manager::class);
        $this->versionManagement = $this->createMock(VersionManagementInterface::class);
        // Sources resolve against the Magento root; point it at the temp dir.
        $this->root = sys_get_temp_dir();
        $directoryList = $this->createMock(DirectoryList::class);
        $directoryList->method('getRoot')->willReturn($this->root);

        $this->processor = new Processor(
            $this->componentList,
            $this->state,
            $this->log,
            $this->fullModuleList,
            $this->dir,
            $this->manager,
            $this->versionManagement,
            $directoryList
        );

        $this->processor->setEnvironment('test');
    }

    public function testAddComponentIsFluentAndTracked(): void
    {
        $return = $this->processor->addComponent('config');

        $this->assertSame($this->processor, $return);
        $this->assertSame(['config' => 'config'], $this->processor->getComponents());
    }

    public function testSetEnvironmentIsFluentAndStored(): void
    {
        $return = $this->processor->setEnvironment('staging');

        $this->assertSame($this->processor, $return);
        $this->assertSame('staging', $this->processor->getEnvironment());
    }

    public function testDryRunFlagCoercesToBool(): void
    {
        $this->assertFalse($this->processor->isDryRun());

        $this->processor->setDryRun(1);

        $this->assertTrue($this->processor->isDryRun());
    }

    public function testIgnoreMissingFilesFlagRoundTrips(): void
    {
        $this->assertFalse($this->processor->isIgnoreMissingFiles());

        $this->processor->setIgnoreMissingFiles(true);

        $this->assertTrue($this->processor->isIgnoreMissingFiles());
    }

    public function testGetRunResultIsLazilyInitialised(): void
    {
        $result = $this->processor->getRunResult();

        $this->assertInstanceOf(ComponentResult::class, $result);
        $this->assertSame(0, $result->getCreated());
        // Same instance returned on subsequent calls.
        $this->assertSame($result, $this->processor->getRunResult());
    }

    public function testRunComponentResolvesEnvironmentModeAndMergesResult(): void
    {
        $componentResult = new ComponentResult();
        $componentResult->recordCreated(2);

        // The processor must build a context in Maintain mode (from the env node)
        // and fold the component's result into the run total.
        $component = $this->givenComponentExpecting(ComponentMode::Maintain, false, $componentResult);

        $this->processor->runComponent('config', [
            'env' => [
                'test' => [
                    'mode' => 'maintain',
                    'sources' => ['config/test.yaml'],
                ],
            ],
        ]);

        $this->assertSame(2, $this->processor->getRunResult()->getCreated());
        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentDefaultsToCreateModeWhenNoEnvMode(): void
    {
        // Top-level sources with no env node -> default Create mode.
        $component = $this->givenComponentExpecting(ComponentMode::Create, false, new ComponentResult());

        $this->processor->runComponent('config', [
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentThreadsDryRunIntoContext(): void
    {
        $this->processor->setDryRun(true);

        $component = $this->givenComponentExpecting(ComponentMode::Create, true, new ComponentResult());

        $this->processor->runComponent('config', [
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentProcessesBothGlobalAndEnvironmentSources(): void
    {
        $result = new ComponentResult();
        $result->recordUpdated(1);

        $component = $this->createMock(ComponentInterface::class);
        // One global source + one env source = two executions.
        $component->expects($this->exactly(2))->method('execute')->willReturn($result);
        $this->componentList->method('getComponent')->willReturn($component);

        $this->processor->runComponent('config', [
            'sources' => ['config/global.yaml'],
            'env' => [
                'test' => [
                    'sources' => ['config/env.yaml'],
                ],
            ],
        ]);

        // Both source results merged.
        $this->assertSame(2, $this->processor->getRunResult()->getUpdated());
    }

    public function testRunComponentIsolatesComponentFailureAsError(): void
    {
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willThrowException(new \RuntimeException('boom'));
        $this->componentList->method('getComponent')->willReturn($component);

        $this->log->expects($this->atLeastOnce())->method('logError');

        $this->processor->runComponent('config', [
            'sources' => ['config/test.yaml'],
        ]);

        $runResult = $this->processor->getRunResult();
        $this->assertFalse($runResult->isSuccessful());
        $this->assertNotEmpty($runResult->getErrors());
        $this->assertStringContainsString('boom', $runResult->getErrors()[0]);
    }

    public function testRunComponentSkipsWhenSourceVersionIsStale(): void
    {
        // version declared but not new -> whole component skipped, never executed.
        $this->versionManagement->method('isNewVersion')->with('source_config', 5)->willReturn(false);
        $this->versionManagement->expects($this->never())->method('setVersion');

        $component = $this->createMock(ComponentInterface::class);
        $component->expects($this->never())->method('execute');
        $this->componentList->method('getComponent')->willReturn($component);

        $this->processor->runComponent('config', [
            'version' => 5,
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertSame(0, $this->processor->getRunResult()->getCreated());
    }

    public function testRunComponentPersistsSourceVersionAfterCleanRun(): void
    {
        $this->versionManagement->method('isNewVersion')->with('source_config', 5)->willReturn(true);
        // Clean run (no errors) commits the source version.
        $this->versionManagement->expects($this->once())->method('setVersion')->with('source_config', 5);

        $component = $this->givenComponentExpecting(ComponentMode::Create, false, new ComponentResult());

        $this->processor->runComponent('config', [
            'version' => 5,
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentDoesNotPersistVersionWhenComponentErrors(): void
    {
        $this->versionManagement->method('isNewVersion')->willReturn(true);
        // A failing run must NOT commit the version, so it retries next deploy.
        $this->versionManagement->expects($this->never())->method('setVersion');

        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willThrowException(new \RuntimeException('kaboom'));
        $this->componentList->method('getComponent')->willReturn($component);

        $this->processor->runComponent('config', [
            'version' => 5,
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertFalse($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentDoesNotPersistVersionDuringDryRun(): void
    {
        $this->processor->setDryRun(true);
        $this->versionManagement->method('isNewVersion')->willReturn(true);
        // Dry run records intent but never writes the source version.
        $this->versionManagement->expects($this->never())->method('setVersion');

        $component = $this->givenComponentExpecting(ComponentMode::Create, true, new ComponentResult());

        $this->processor->runComponent('config', [
            'version' => 5,
            'sources' => ['config/test.yaml'],
        ]);

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentSkipsMissingFileWhenIgnoreFlagSet(): void
    {
        $this->processor->setIgnoreMissingFiles(true);

        // A ComponentException (e.g. missing file) is swallowed when ignoring missing files;
        // it is logged as info and does not become a run error.
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willThrowException(new ComponentException('missing file'));
        $this->componentList->method('getComponent')->willReturn($component);

        $this->log->expects($this->atLeastOnce())->method('logInfo');

        $this->processor->runComponent('config', [
            'sources' => ['config/missing.yaml'],
        ]);

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunReportsErrorThatStopsAllComponentsRun(): void
    {
        // Whatever master.yaml holds (or if it is missing), a ComponentException ends
        // the run; that must reach the result so the command exits non-zero.
        $this->state->method('emulateAreaCode')
            ->willReturnCallback(static fn ($area, callable $callback, array $args) => $callback(...$args));
        $this->componentList->method('getComponent')
            ->willThrowException(new ComponentException('component failed'));

        $this->processor->run();

        $this->assertFalse($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunReportsErrorThatStopsSelectedComponentsRun(): void
    {
        // An alias no master.yaml defines: the run stops with a ComponentException.
        $this->processor->addComponent('no-such-component-' . uniqid());

        $this->processor->run();

        $this->assertFalse($this->processor->getRunResult()->isSuccessful());
    }

    public function testRunComponentDoesNotPersistVersionWhenSourceSkipped(): void
    {
        $this->processor->setIgnoreMissingFiles(true);
        $this->versionManagement->method('isNewVersion')->willReturn(true);
        // A skipped source was never applied, so the next deploy must try it again.
        $this->versionManagement->expects($this->never())->method('setVersion');

        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willThrowException(new ComponentException('unreachable'));
        $this->componentList->method('getComponent')->willReturn($component);

        $this->processor->runComponent('config', [
            'version' => 5,
            'sources' => ['config/missing.yaml'],
        ]);
    }

    public function testJsonSourceWithTopLevelObjectIsParsedAsArray(): void
    {
        $relative = 'var/configurator-test-' . uniqid() . '.json';
        if (!is_dir($this->root . '/var')) {
            mkdir($this->root . '/var', 0777, true);
        }
        file_put_contents($this->root . '/' . $relative, '{"group": {"name": "VIP"}}');

        $seen = null;
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willReturnCallback(static function (ComponentContext $context) use (&$seen) {
            $seen = $context->getData();
            return new ComponentResult();
        });
        $this->componentList->method('getComponent')->willReturn($component);

        try {
            $this->processor->runComponent('config', ['sources' => [$relative]]);
        } finally {
            unlink($this->root . '/' . $relative);
        }

        $this->assertTrue($this->processor->getRunResult()->isSuccessful());
        $this->assertSame(['group' => ['name' => 'VIP']], $seen);
    }

    public function testCsvSourceParsesWithoutDeprecationAndKeepsBackslashEscape(): void
    {
        $relative = 'var/configurator-test-' . uniqid() . '.csv';
        if (!is_dir($this->root . '/var')) {
            mkdir($this->root . '/var', 0777, true);
        }
        file_put_contents($this->root . '/' . $relative, "name,note\nVIP,\"say \\\"hi\\\"\"\n");

        $seen = null;
        $thrown = null;
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willReturnCallback(
            static function (ComponentContext $context) use (&$seen, &$thrown) {
                try {
                    $seen = $context->getData();
                } catch (\Throwable $e) {
                    $thrown = $e;
                }
                return new ComponentResult();
            }
        );
        $this->componentList->method('getComponent')->willReturn($component);

        // Magento's developer mode turns deprecations into exceptions; do the same here.
        set_error_handler(static function (int $errno, string $message): bool {
            throw new \ErrorException($message, 0, $errno);
        }, E_DEPRECATED);
        try {
            $this->processor->runComponent('config', ['sources' => [$relative]]);
        } finally {
            restore_error_handler();
            unlink($this->root . '/' . $relative);
        }

        $this->assertNull($thrown, $thrown ? $thrown->getMessage() : '');
        $this->assertSame([['name', 'note'], ['VIP', 'say \\"hi\\"']], $seen);
    }

    public function testUnsupportedSourceTypeRaisesComponentException(): void
    {
        $relative = 'var/configurator-test-' . uniqid() . '.xml';
        if (!is_dir($this->root . '/var')) {
            mkdir($this->root . '/var', 0777, true);
        }
        file_put_contents($this->root . '/' . $relative, '<config/>');

        $thrown = null;
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willReturnCallback(static function (ComponentContext $context) use (&$thrown) {
            try {
                $context->getData();
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            return new ComponentResult();
        });
        $this->componentList->method('getComponent')->willReturn($component);

        try {
            // An explicit `type:` the processor cannot parse.
            $this->processor->runComponent('config', ['type' => 'xml', 'sources' => [$relative]]);
        } finally {
            unlink($this->root . '/' . $relative);
        }

        $this->assertInstanceOf(ComponentException::class, $thrown);
    }

    public function testIgnoreMissingFilesDoesNotSkipRefusedRemoteSource(): void
    {
        // The flag is for missing local files; a remote source refused for security
        // reasons must still stop the component instead of passing as "skipped".
        $this->processor->setIgnoreMissingFiles(true);
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willReturnCallback(static function (ComponentContext $context) {
            $context->getData();
            return new ComponentResult();
        });
        $this->componentList->method('getComponent')->willReturn($component);

        $this->expectException(ComponentException::class);
        $this->expectExceptionMessage('must use https://');

        $this->processor->runComponent('config', ['sources' => ['http://example.test/config.yaml']]);
    }

    /**
     * @dataProvider nonHttpsRemoteSources
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonHttpsRemoteSources')]
    public function testRunComponentRejectsRemoteSourceWithoutHttps(string $source): void
    {
        $component = $this->createMock(ComponentInterface::class);
        $component->method('execute')->willReturnCallback(static function (ComponentContext $context) {
            $context->getData();
            return new ComponentResult();
        });
        $this->componentList->method('getComponent')->willReturn($component);

        $this->expectException(ComponentException::class);
        $this->expectExceptionMessage('must use https://');

        $this->processor->runComponent('config', ['sources' => [$source]]);
    }

    public static function nonHttpsRemoteSources(): array
    {
        return [
            'http' => ['http://example.test/config.yaml'],
            'ftp' => ['ftp://example.test/config.yaml'],
            'file' => ['file:///etc/passwd'],
        ];
    }

    /**
     * Stub a component that asserts the context the processor builds (mode +
     * dry-run) and returns the given result.
     */
    private function givenComponentExpecting(
        ComponentMode $expectedMode,
        bool $expectedDryRun,
        ComponentResult $result
    ): ComponentInterface&MockObject {
        $component = $this->createMock(ComponentInterface::class);
        $component->expects($this->once())
            ->method('execute')
            ->with($this->callback(function (ComponentContext $context) use ($expectedMode, $expectedDryRun): bool {
                return $context->getMode() === $expectedMode
                    && $context->isDryRun() === $expectedDryRun
                    && $context->getEnvironment() === 'test';
            }))
            ->willReturn($result);

        $this->componentList->method('getComponent')->willReturn($component);

        return $component;
    }
}

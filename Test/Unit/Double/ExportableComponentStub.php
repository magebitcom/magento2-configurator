<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magebit\Configurator\Api\ComponentInterface;
use Magebit\Configurator\Api\ExportableComponentInterface;

/**
 * A component that is also exportable, so a single mock can stand in for both
 * interfaces in the exporter tests.
 */
interface ExportableComponentStub extends ComponentInterface, ExportableComponentInterface
{
}

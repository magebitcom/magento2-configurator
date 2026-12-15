<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Directory\Model\Region;

/**
 * Test double that declares the magic data accessors of Region as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class RegionStub extends Region
{
    /**
     * @return mixed
     */
    public function getCode()
    {
        return $this->getData('code');
    }
}

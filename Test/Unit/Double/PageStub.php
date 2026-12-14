<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Cms\Model\Page;

/**
 * Test double that declares the magic data accessors of Page as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class PageStub extends Page
{
    /**
     * @param mixed $value
     * @return $this
     */
    public function setStores($value)
    {
        return $this->setData('stores', $value);
    }
}

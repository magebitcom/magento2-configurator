<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Customer\Model\Customer;

/**
 * Test double that declares the magic data accessors of Customer as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class CustomerStub extends Customer
{
    /**
     * @return mixed
     */
    public function getEmail()
    {
        return $this->getData('email');
    }
}

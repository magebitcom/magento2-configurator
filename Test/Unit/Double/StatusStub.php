<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Sales\Model\Order\Status;

/**
 * Test double that declares the magic data accessors of Status as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class StatusStub extends Status
{
    /**
     * @return mixed
     */
    public function getStatus()
    {
        return $this->getData('status');
    }

    /**
     * @return mixed
     */
    public function getLabel()
    {
        return $this->getData('label');
    }

    /**
     * @return mixed
     */
    public function getState()
    {
        return $this->getData('state');
    }
}

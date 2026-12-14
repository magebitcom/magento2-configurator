<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Cms\Model\Block;

/**
 * Test double that declares the magic data accessors of Block as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class BlockStub extends Block
{
    /**
     * @return mixed
     */
    public function getIsActive()
    {
        return $this->getData('is_active');
    }

    /**
     * @return mixed
     */
    public function getStoreId()
    {
        return $this->getData('store_id');
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setStoreId($value)
    {
        return $this->setData('store_id', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setStores($value)
    {
        return $this->setData('stores', $value);
    }
}

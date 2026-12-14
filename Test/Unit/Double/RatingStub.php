<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Review\Model\Rating;

/**
 * Test double that declares the magic data accessors of Rating as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class RatingStub extends Rating
{
    /**
     * @param mixed $value
     * @return $this
     */
    public function setRatingCode($value)
    {
        return $this->setData('rating_code', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setStores($value)
    {
        return $this->setData('stores', $value);
    }

    /**
     * @return mixed
     */
    public function getRatingCode()
    {
        return $this->getData('rating_code');
    }
}

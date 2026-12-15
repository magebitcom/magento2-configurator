<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Integration\Model\Oauth\Token;

/**
 * Test double that declares the magic data accessors of Token as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class TokenStub extends Token
{
    /**
     * @param mixed $value
     * @return $this
     */
    public function setType($value)
    {
        return $this->setData('type', $value);
    }
}

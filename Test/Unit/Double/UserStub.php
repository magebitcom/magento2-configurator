<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\User\Model\User;

/**
 * Test double that declares the magic data accessors of User as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class UserStub extends User
{
    /**
     * @return mixed
     */
    public function getRoleId()
    {
        return $this->getData('role_id');
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setRoleId($value)
    {
        return $this->setData('role_id', $value);
    }
}

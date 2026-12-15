<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Authorization\Model\Role;

/**
 * Test double that declares the magic data accessors of Role as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class RoleStub extends Role
{
    /**
     * @return mixed
     */
    public function getRoleName()
    {
        return $this->getData('role_name');
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setRoleName($value)
    {
        return $this->setData('role_name', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setParentId($value)
    {
        return $this->setData('parent_id', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setRoleType($value)
    {
        return $this->setData('role_type', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setUserType($value)
    {
        return $this->setData('user_type', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setSortOrder($value)
    {
        return $this->setData('sort_order', $value);
    }
}

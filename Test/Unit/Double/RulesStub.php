<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Authorization\Model\Rules;

/**
 * Test double that declares the magic data accessors of Rules as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class RulesStub extends Rules
{
    /**
     * @param mixed $value
     * @return $this
     */
    public function setRoleId($value)
    {
        return $this->setData('role_id', $value);
    }

    /**
     * @param mixed $value
     * @return $this
     */
    public function setResources($value)
    {
        return $this->setData('resources', $value);
    }

    /**
     * @return mixed
     */
    public function getResourceId()
    {
        return $this->getData('resource_id');
    }
}

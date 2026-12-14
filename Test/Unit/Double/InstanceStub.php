<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Widget\Model\Widget\Instance;

/**
 * Test double that declares the magic data accessors of Instance as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class InstanceStub extends Instance
{
    /**
     * @return mixed
     */
    public function getInstanceType()
    {
        return $this->getData('instance_type');
    }

    /**
     * @return mixed
     */
    public function getTitle()
    {
        return $this->getData('title');
    }

    /**
     * @return mixed
     */
    public function getThemeId()
    {
        return $this->getData('theme_id');
    }
}

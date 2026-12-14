<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\Integration\Model\Integration;

/**
 * Test double that declares the magic data accessors of Integration as real methods,
 * so PHPUnit can mock them with onlyMethods() on every supported PHPUnit version.
 */
class IntegrationStub extends Integration
{
    /**
     * @return mixed
     */
    public function getConsumerId()
    {
        return $this->getData('consumer_id');
    }

    /**
     * @return mixed
     */
    public function getName()
    {
        return $this->getData('name');
    }

    /**
     * @return mixed
     */
    public function getEmail()
    {
        return $this->getData('email');
    }

    /**
     * @return mixed
     */
    public function getEndpoint()
    {
        return $this->getData('endpoint');
    }

    /**
     * @return mixed
     */
    public function getIdentityLinkUrl()
    {
        return $this->getData('identity_link_url');
    }
}

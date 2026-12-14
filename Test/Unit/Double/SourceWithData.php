<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Double;

use Magento\InventoryApi\Api\Data\SourceInterface;

/**
 * Source data model as the component sees it: the API interface plus the
 * DataObject accessors every concrete source implements.
 */
interface SourceWithData extends SourceInterface
{
    /**
     * @param string $key
     * @param mixed $index
     * @return mixed
     */
    public function getData($key = '', $index = null);

    /**
     * @param string|array $key
     * @param mixed $value
     * @return $this
     */
    public function setData($key, $value = null);
}

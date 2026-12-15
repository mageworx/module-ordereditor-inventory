<?php
/**
 * Copyright © MageWorx. All rights reserved.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageWorx\OrderEditorInventory\Test\Unit\Stub;

use Magento\Sales\Api\Data\ShipmentExtensionInterface;

interface ShipmentSourceExtensionInterface extends ShipmentExtensionInterface
{
    public function getSourceCode(): ?string;
}

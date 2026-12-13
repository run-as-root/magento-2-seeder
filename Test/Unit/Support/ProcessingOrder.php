<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Support;

abstract class ProcessingOrder extends \Magento\Sales\Model\Order
{
    abstract public function setIsInProcess($value);
}

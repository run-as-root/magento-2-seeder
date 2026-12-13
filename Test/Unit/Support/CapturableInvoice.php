<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Support;

abstract class CapturableInvoice extends \Magento\Sales\Model\Order\Invoice
{
    abstract public function setRequestedCaptureCase($value);
}

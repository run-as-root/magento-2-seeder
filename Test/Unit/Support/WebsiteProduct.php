<?php

declare(strict_types=1);

namespace RunAsRoot\Seeder\Test\Unit\Support;

abstract class WebsiteProduct extends \Magento\Catalog\Model\Product
{
    abstract public function setWebsiteIds($value);
}

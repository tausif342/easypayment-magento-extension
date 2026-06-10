<?php
/**
 * Easy Payment Gateway — Magento 2 Module Registration
 *
 * @see https://developer.adobe.com/commerce/php/development/build/component-registration/
 */

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'EasyPayment_Gateway',
    __DIR__
);

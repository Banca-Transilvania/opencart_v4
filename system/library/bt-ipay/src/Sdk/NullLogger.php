<?php
namespace BtIpay\Opencart\Sdk;

use BTransilvania\Api\Logger\SdkLogger;

/**
 * Discards SDK log output. The plugin reports errors through the OpenCart log.
 */
class NullLogger extends SdkLogger
{
    public function log($level, $message, array $context = [])
    {
    }
}

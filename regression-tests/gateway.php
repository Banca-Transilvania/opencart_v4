<?php
namespace BTransilvania\Api;

use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use BTransilvania\Api\Model\Response\RefundResponse;

class IPayClient
{
    public static $status = 'DEPOSITED';
    public static $amount = 1000;
    public static $loyalty = 0;
    public static $binding = false;

    public static $requests = [];
    /** @var callable|null */
    public static $onRequest = null;

    private function record(string $action): void
    {
        self::$requests[] = $action;
        if (self::$onRequest !== null) {
            (self::$onRequest)();
        }
    }

    public function __call(string $action, array $arguments): RefundResponse
    {
        $this->record($action);
        $response = new RefundResponse();
        $response->setResponse((object) ['errorCode' => '0']);
        return $response;
    }

    public function getOrderStatusExtended(array $data): GetOrderStatusResponseModel
    {
        $this->record('status');
        $response = new GetOrderStatusResponseModel();
        $response->setResponse((object) [
            'amount' => self::$amount,
            'cardAuthInfo' => self::$binding ? (object) [] : null,
            'bindingInfo' => self::$binding ? (object) ['bindingId' => 'binding', 'clientId' => '17'] : null,
            'paymentAmountInfo' => (object) [
                'paymentState' => self::$status,
                'depositedAmount' => self::$amount,
            ],
            'merchantOrderParams' => [(object) ['name' => 'loyaltyAmount', 'value' => self::$loyalty]],
            'attributes' => self::$loyalty ? [(object) ['name' => 'loyalties', 'value' => 'points:loy']] : [],
        ]);
        return $response;
    }
}

namespace Opencart\System\Library;

class Log
{
    public static $messages = [];

    public function write($message): void
    {
        self::$messages[] = $message;
    }
}

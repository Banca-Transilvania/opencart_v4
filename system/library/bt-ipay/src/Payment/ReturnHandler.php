<?php
namespace BtIpay\Opencart\Payment;

use ModelExtensionPaymentBtIpay;
use BtIpay\Opencart\Order\Message;
use BtIpay\Opencart\Sdk\DetailResponse;
use BtIpay\Opencart\Order\StatusService;
use BtIpay\Opencart\Payment\PaymentErrorException;
use BtIpay\Opencart\Card\Encrypt;

class ReturnHandler
{
    /** @var \ModelExtensionPaymentBtIpay */
    protected $paymentModel;

    protected string $ipayId;

    protected StatusService $statusService;

    /** @var object OpenCart Log (duck-typed: only ->write() is called) */
    protected $logger;

    public function __construct(
        $paymentModel,
        StatusService $statusService,
        string $ipayId,
        $logger
    ) {
        $this->paymentModel = $paymentModel;
        $this->statusService = $statusService;
        $this->ipayId = $ipayId;
        $this->logger = $logger;
    }


    public function handle(DetailResponse $response, array $payment): void
    {
        $firstReturn = $payment['status'] === StatusService::STATUS_CREATED;
        if ($firstReturn) {
            $this->updatePayment($response);
        }

        $status = $response->getStatus();
        if (!$this->paymentAccepted($status)) {
            if ($firstReturn) {
                $this->statusService->update(
                    $status === StatusService::STATUS_REVERSED ? StatusService::STATUS_DECLINED : $status,
                    new Message("received_payment_with_error", [$this->getErrorMessage($response)])
                );
            }
            throw new PaymentErrorException($this->getConsumerMessage($response));
        }

        if (!$this->statusService->coversOrderTotal($response->getRegisteredAmount())) {
            if ($firstReturn) {
                $this->statusService->addMessage(
                    new Message("amount_mismatch", [$this->ipayId, number_format($response->getRegisteredAmount(), 2, '.', '')])
                );
            }
            throw new PaymentErrorException(
                $this->statusService->translateMessage(new Message("amount_mismatch_customer"))
            );
        }

        $orderId = $this->statusService->getOrderId();
        if ($firstReturn || ($this->paymentAccepted($payment['status']) && $this->paymentModel->needsPaidTransition($orderId, $this->ipayId))) {
            if ($firstReturn && strlen($response->getLoyId() ?? '')) {
                $this->statusService->addMessage(
                    new Message("successful_created_payment", [$response->getLoyId()])
                );
            }
            $this->statusService->update($status, new Message("successful_created_payment", [$this->ipayId]));
        }

        if ($this->paymentModel->addOrderTotals($orderId, $response->getAmount(), $response->getLoyAmount())) {
            $this->updateCardData($response);
        }
    }

    private function getErrorMessage(DetailResponse $response)
    {
        if ( $response->getStatus() === StatusService::STATUS_REVERSED) {
            return "Insufficient funds";
        }
        return $response->getCustomerError();
    }

    private function getConsumerMessage(DetailResponse $response)
    {
        //if insufficient loy get correct message
        if (
            $response->getStatus() === StatusService::STATUS_REVERSED &&
            $response->getCustomerError() !== null
        ) {
            return $this->statusService->translateMessage(new Message('insufficient_funds'));
        }

        return $response->getCustomerError();
    }

    private function paymentAccepted(string $status): bool
    {
        return in_array(
            $status,
            array(
                StatusService::STATUS_DEPOSITED,
                StatusService::STATUS_APPROVED,
            )
        );
    }

    /**
     * Save the card used; a failure is only logged, because the payment is already accepted.
     */
    private function updateCardData(DetailResponse $response)
    {
        $cardInfo = $response->getCardInfo();
        if (is_array($cardInfo)) {
            try {
                $this->paymentModel->createCard(Encrypt::encryptCard($cardInfo));
            } catch (\Throwable $th) {
                $this->logger->write((string) $th);
            }
        }
    }

    private function updatePayment(DetailResponse $response)
    {
        $status = $response->getStatus();

        $this->paymentModel->updatePayment(
            $this->ipayId,
            [
                'status' => $status,
                'amount' => $response->getAmount(),
                'loy_id' => $response->getLoyId(),
                'loy_amount' => $response->getLoyAmount(),
                'loy_status' => ($response->getLoyId() === null || $response->getLoyId() === '') ? '' : ($status === StatusService::STATUS_REVERSED ? StatusService::STATUS_DECLINED : $status),
            ]
        );
    }

}
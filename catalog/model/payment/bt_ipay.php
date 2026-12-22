<?php
namespace Opencart\Catalog\Model\Extension\IpayOpencart\Payment;
use BtIpay\Opencart\Order\OrderLock;
use Opencart\System\Engine\Model;

class BtIpay extends Model
{

	public const CARD_STATUS_ENABLED = "enabled";
	public const CARD_STATUS_DISABLED = "disabled";
	public const CONFIG_KEY = "payment_bt_ipay";
	public function getMethods(array $address)
	{
		if ($this->getConfig('enabled') === "1" && $this->methodIsAvailable()) {
			return array(
				'code' => 'bt_ipay',
				'name' => $this->getConfig('title'),
				'option' => ["bt_ipay" => [
					'code' => 'bt_ipay.bt_ipay',
					'name' => $this->getConfig('title')
				]],
				'sort_order' => $this->getConfig('sort_order')
			);
		}
		return null;
	}

	private function methodIsAvailable() {
		$this->load->model('checkout/cart');
		$this->load->model('setting/setting');
		$billingAddressIsRequired = $this->model_setting_setting->getValue("config_checkout_payment_address");

		if (!$this->cart->hasShipping()) {
			return $billingAddressIsRequired == true;
		}
		return true;
	}

	/**
	 * Get config value,
	 * If no custom config is present for this store use the value from store = 0
	 *
	 * @param string $code
	 *
	 * @return mixed
	 */
	public function getConfig(string $code)
	{
		$storeId = $this->config->get('config_store_id');

		$this->load->model('setting/setting');

		$useMasterConfig = $this->model_setting_setting->getValue(self::CONFIG_KEY . "_customStoreConfig", $storeId) !== "1";

		if ($useMasterConfig && $storeId != 0) {
			$storeId = 0;
		}
		return $this->model_setting_setting->getValue(
			self::CONFIG_KEY . "_" . $code,
			$storeId
		);
	}

	public function isCofEnabled(): bool
	{
		return $this->getConfig("cofEnabled") === "1";
	}

	public function isAuthorize(): bool
	{
		return $this->getConfig('paymentFlow') === 'authorize';
	}

	
	/**
	 * Save a card, or refresh the stored one when its ipay_id is already known.
	 */
	public function createCard(array $cardData)
	{
		$values = [$cardData['ipay_id'], $cardData['customer_id']];
		$updates = [];
		foreach (['pan', 'expiration', 'cardholderName'] as $field) {
			$values[] = $cardData[$field] ?? '';
			$updates[] = "`$field` = IF(`customer_id` = VALUES(`customer_id`) AND VALUES(`$field`) <> '', VALUES(`$field`), `$field`)";
		}

		$this->db->query(
			"INSERT INTO `" . DB_PREFIX . "bt_ipay_cards`
				(`ipay_id`, `customer_id`, `pan`, `expiration`, `cardholderName`, `status`, `created_at`)
			 VALUES (" . $this->formatValuesForInsert($values) . ", '" . self::CARD_STATUS_ENABLED . "', NOW())
			 ON DUPLICATE KEY UPDATE " . implode(', ', $updates)
		);
	}

	public function deleteCardById(int $id, int $customerId): bool
	{
		return $this->db->query("DELETE FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" . $this->db->escape($id) . "' AND `customer_id` = '" . $customerId . "'");
	}

	public function cardExists(string $ipayCardId): bool
	{
		$qry = $this->db->query("SELECT `id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `ipay_id` = '" .  $this->db->escape($ipayCardId) . "'");

		return $qry->num_rows > 0;
		
	}

	public function getPartialRefundStatus(): int
    {
        $qry = $this->db->query(
            "SELECT `order_status_id` FROM `" . DB_PREFIX . "order_status` WHERE `name` = 'Partially Refunded'"
        );

        if ($qry->num_rows === 0 || !isset($qry->row["order_status_id"])) {
            return 2;
        }

        return intval($qry->row["order_status_id"]);
    }

	public function getCustomerCards(int $customerId):array 
	{
		$qry = $this->db->query("SELECT `id`, `expiration`, `cardholderName`, `pan`, `status` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `customer_id` = '" .  $this->db->escape($customerId) . "'");

		if ($qry->num_rows > 0) {
			return $qry->rows;
		}
		return [];
	}

	public function getOrderCurrency(int $orderId): string
    {
        $qry = $this->db->query(
            "SELECT currency_code FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "'"
        );

        if ($qry->num_rows == 0 || !isset($qry->row['currency_code']) || !is_string($qry->row['currency_code'])) {

            throw new \Exception("Could not determine order currency");
        }
            
        return $qry->row['currency_code'];
    }

	private function totalBaseCurrency(string $orderCurrency, float $total): float
    {
        $baseCurrency = $this->config->get('config_currency');
        return $this->currency->convert($total, $orderCurrency, $baseCurrency);
    }

	/** Only recover the latest payment on an order that has never reached a paid status. */
	public function needsPaidTransition(int $orderId, string $ipayId): bool
	{
		$order = $this->getOrder($orderId);
		if (!isset($order['order_status_id']) || (int) $order['order_status_id'] !== (int) $this->getConfig('statusCreated')) {
			return false;
		}

		$latest = $this->db->query(
			"SELECT `ipay_id` FROM `" . DB_PREFIX . "bt_ipay_payments`
			 WHERE `order_id` = " . $orderId . " ORDER BY `id` DESC LIMIT 1"
		);
		if (($latest->row['ipay_id'] ?? null) !== $ipayId) {
			return false;
		}

		$approved = (int) $this->getConfig('statusApproved');
		$deposited = (int) $this->getConfig('statusDeposited');
		$history = $this->db->query(
			"SELECT 1 FROM `" . DB_PREFIX . "order_history`
			 WHERE `order_id` = " . $orderId . " AND `order_status_id` IN ($approved, $deposited) LIMIT 1"
		);

		return !$history->num_rows;
	}

	/** Repair missing totals and return whether this is the first card total. */
	public function addOrderTotals(int $orderId, float $paymentTotal, float $loyTotal): bool
	{
		$rows = $this->db->query(
			"SELECT `code` FROM `" . DB_PREFIX . "order_total`
			 WHERE `order_id` = " . $orderId . " AND `code` IN ('bt_ipay', 'bt_ipay_loy')"
		);
		$existing = array_column($rows->rows, 'code');
		$addCard = !in_array('bt_ipay', $existing, true);
		$addLoyalty = $loyTotal > 0 && !in_array('bt_ipay_loy', $existing, true);
		if (!$addCard && !$addLoyalty) {
			return false;
		}

		$currency = $this->getOrderCurrency($orderId);
		$values = [];
		if ($addCard) {
			$amount = $this->totalBaseCurrency($currency, $paymentTotal);
			$values[] = "($orderId, 'ipay_opencart', 'bt_ipay', 'BT iPay Total(currency)', $amount, 10)";
		}
		if ($addLoyalty) {
			$amount = $this->totalBaseCurrency($currency, $loyTotal);
			$values[] = "($orderId, 'ipay_opencart', 'bt_ipay_loy', 'BT iPay Total(loyalty points)', $amount, 11)";
		}

		$this->db->query(
			"INSERT INTO `" . DB_PREFIX . "order_total` (`order_id`, `extension`, `code`, `title`, `value`, `sort_order`)
			 VALUES " . implode(', ', $values)
		);
		return $addCard;
	}

	public function getEnabledCustomerCards(int $customerId):array 
	{
		$qry = $this->db->query("SELECT `id`, `expiration`, `cardholderName`, `pan`, `status` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `customer_id` = '" .  $this->db->escape($customerId) . "' AND `status` = 'enabled'");

		if ($qry->num_rows > 0) {
			return $qry->rows;
		}
		return [];
	}

	public function getCardById(int $cardId, int $customerId): array
	{
		$qry = $this->db->query("SELECT `ipay_id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" . $cardId . "' AND `customer_id` = '" . $customerId . "' AND `status` = 'enabled'");

		if ($qry->num_rows > 0) {
			return $qry->row;
		}
		return [];
	}

	public function saveCardStatus(int $cardId, int $customerId, bool $enable): bool
	{
		$status = $enable ? 'enabled': 'disabled';
		return $this->db->query("UPDATE `" . DB_PREFIX . "bt_ipay_cards` SET `status` = '" .  $this->db->escape($status) . "' WHERE `id` = '" . $this->db->escape($cardId) . "' AND `customer_id` = '" .  $this->db->escape($customerId) . "'");
	}


	public function getCardIpayId(int $id, int $customerId): ?string
	{
		$qry = $this->db->query("SELECT `ipay_id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" . $id . "' AND `customer_id` = '" . $customerId . "' LIMIT 1");

		if ($qry->num_rows && isset($qry->row["ipay_id"]) && is_string($qry->row["ipay_id"])) {
			return $qry->row["ipay_id"];
		}
		return null;
	}


	public function createPayment(string $ipayId, int $orderId)
	{
		$dataString = implode(",", [
			"'" . $this->db->escape($orderId) . "'",
			"'" . $this->db->escape($ipayId) . "'",
			"'CREATED'"
		]);
		$this->db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_payments` ( `order_id`, `ipay_id`, `status`, `created_at`) VALUES (" . $dataString . ", NOW())");
	}

	public function updatePayment(string $ipayId, array $data )
	{
		$this->db->query("UPDATE `" . DB_PREFIX . "bt_ipay_payments` SET " . $this->formatUpdateValues($data) . " WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "'");
	}


	public function updatePaymentStatus(string $ipayId, string $status)
    {
        $this->updatePayment($ipayId, ["status" => $status]);
    }

    public function updateLoyStatus(string $ipayId, string $status)
    {
        $this->updatePayment($ipayId, ["loy_status" => $status]);
    }

    public function updatePaymentStatusAndAmount(string $ipayId, string $status, float $amount)
    {
        $this->updatePayment($ipayId, ["status" => $status, "amount" => $amount]);
    }

    public function updateLoyStatusAndAmount(string $ipayId, string $status, float $amount)
    {
        $this->updatePayment($ipayId, ["loy_status" => $status, "loy_amount" => $amount]);
    }

	public function getPaymentByiPayId(string $ipayId): ?array
	{
		$qry = $this->db->query("SELECT `order_id`, `ipay_id`, `loy_id` FROM `" . DB_PREFIX . "bt_ipay_payments` WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "' OR `loy_id` = '" . $this->db->escape($ipayId) . "' LIMIT 1");

		if ($qry->num_rows && isset($qry->row["order_id"]) && is_scalar($qry->row["order_id"])) {
			return$qry->row;
		}
		return null;
	}

	public function getPaymentStatuses(string $ipayId): ?array
	{
		$qry = $this->db->query("SELECT `status`, `loy_status` FROM `" . DB_PREFIX . "bt_ipay_payments` WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "' OR `loy_id` = '" . $this->db->escape($ipayId) . "' LIMIT 1");

		if ($qry->num_rows) {
			return $qry->row;
		}
		return null;
	}

	public function getOrderId(string $ipayId): ?int
	{
		$qry = $this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "bt_ipay_payments` WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "' LIMIT 1");

		if ($qry->num_rows && isset($qry->row["order_id"]) && is_scalar($qry->row["order_id"])) {
			return (int) $qry->row["order_id"];
		}
		return null;
	}

	public function addRefunds(int $orderId, array $refunds, string $ipayId)
    {

        $newRefunds = [];

        $keys = [];
        foreach ($refunds as $refund) {
            $values = array_merge(
                $refund,
                ["order_id" => $orderId]
            );
            $newRefunds[] = "(".$this->formatValuesForInsert($values).")";

            if (count($keys) === 0 ) {
                $keys = array_keys($values);
            }
        }

        $keys = implode(
			",",
			array_map(
				function ($key) {
					return "`" . $key . "`";
				},
				$keys
			)
		);

        if (count($newRefunds) === 0)
        {
            return;
        }

        $this->db->query("DELETE FROM `" . DB_PREFIX . "bt_ipay_refunds` WHERE `ipay_id` = '" . $ipayId . "'");
		
        $dataString = implode("," , $newRefunds);
		$this->db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_refunds` ( " . $keys . ") VALUES ".$dataString);

    }

	private function formatValuesForInsert(array $data)
    {
        return implode(
			",",
			array_map(function ($field) {
				return "'" . $this->db->escape($field) . "'";
			}, $data)
		);
    }

	/**
	 * Format array values for update
	 *
	 * @param array $values
	 *
	 * @return string
	 */
	private function formatUpdateValues(array $values): string
	{
		$data = [];
		foreach ($values as $key => $value) {
			if (is_string($key)) {
				$data[] = "`".$key."` = '" . $this->db->escape((string)$value) . "'";
			}
		}
		return implode(",",$data);
	}

	public function getOrder(int $orderId)
	{
        $this->load->model('checkout/order');
		return $this->model_checkout_order->getOrder($orderId);
	}

	public function addOrderHistory($order_id, $order_status_id, $comment = '')
	{
		$this->load->model('checkout/order');
		return $this->model_checkout_order->addHistory($order_id, $order_status_id, $comment);
	}

	public function withOrderLock(int $orderId, callable $process)
	{
		return OrderLock::run($this->db, $orderId, $process);
	}

	public function getOrderTotal(int $orderId): float
	{
		$order = $this->getOrder($orderId);

		if (!$order || !$this->currency->has((string) $order['currency_code'])) {
			throw new \Exception("Could not determine order total");
		}

		return (float) $this->currency->format(
			(float) $order['total'],
			$order['currency_code'],
			(float) $order['currency_value'],
			false
		);
	}
}

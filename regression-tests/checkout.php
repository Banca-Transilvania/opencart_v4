<?php
// Run with php regression-tests/checkout.php /path/to/opencart/config.php on a test install.
use Opencart\Catalog\Model\Extension\IpayOpencart\Payment\BtIpay;
use BTransilvania\Api\IPayClient;
use BtIpay\Opencart\Webhook\Handler;
use BtIpay\Opencart\Order\LockUnavailable;
use Opencart\System\Library\Log;
use BtIpay\Opencart\Payment\PaymentErrorException;
use Opencart\System\Engine\Registry;
use Opencart\System\Library\DB\MySQLi;

if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
    exit(1);
}
require $argv[1];
$root = dirname(__DIR__);
if (realpath(DIR_EXTENSION . 'ipay_opencart/system') !== $root . '/system') {
    throw new RuntimeException('Link the test installation to this checkout before running.');
}
require DIR_SYSTEM . 'engine/registry.php';
require DIR_SYSTEM . 'engine/model.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
require $root . '/catalog/model/payment/bt_ipay.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("FAIL $test");
    }
    echo "PASS $test\n";
}

function connection(): MySQLi
{
    return new MySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
}

$registry = new Registry();
$db = connection();
$registry->set('db', $db);

// Shadow the installed tables on this connection only. Never copy store data.
foreach (['bt_ipay_cards', 'bt_ipay_payments', 'order_total', 'order_history'] as $name) {
    $table = DB_PREFIX . $name;
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->row['Create Table'];
    $db->query(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $ddl));
}

$model = new BtIpay($registry);
$card = ['customer_id' => 17, 'ipay_id' => 'binding', 'pan' => 'first', 'expiration' => 'expiry', 'cardholderName' => 'name'];
$model->createCard($card);
$id = (int) $model->getEnabledCustomerCards(17)[0]['id'];
$model->saveCardStatus($id, 17, false);
$card['pan'] = 'updated';
$model->createCard($card);
$cards = $model->getCustomerCards(17);
check(count($cards) === 1 && $cards[0]['pan'] === 'updated' && !$model->getEnabledCustomerCards(17),
    'Refreshing a saved card preserves its disabled status');
$model->createCard(['ipay_id' => 'binding', 'customer_id' => 17, 'expiration' => 'new expiry']);
$updated = $model->getCustomerCards(17)[0];
check($updated['pan'] === 'updated' && $updated['expiration'] === 'new expiry',
    'A partial card refresh preserves fields absent from the gateway response');
$card['customer_id'] = 18;
$card['pan'] = 'other';
$model->createCard($card);
check(!$model->getCustomerCards(18) && $model->getCustomerCards(17)[0]['pan'] === 'updated',
    'A conflicting binding cannot change the owner or their card details');

require __DIR__ . '/gateway.php';
require $root . '/system/library/bt_ipay.php';

class CheckoutModel extends BtIpay
{
    public $orders = [];
    public $failHistory = false;
    public $failCard = false;

    public function createCard(array $cardData)
    {
        if ($this->failCard) {
            throw new RuntimeException('Card storage unavailable');
        }
        parent::createCard($cardData);
    }

    public function getConfig(string $code)
    {
        return ['statusCreated' => '1', 'statusApproved' => '2', 'statusDeposited' => '15', 'statusDeclined' => '10'][$code] ?? 'dummy';
    }

    public function getOrder(int $orderId)
    {
        return ['order_status_id' => $this->orders[$orderId] ?? 1];
    }

    public function getOrderTotal(int $orderId): float
    {
        return 10;
    }

    public function getOrderCurrency(int $orderId): string
    {
        return 'RON';
    }

    public function addOrderHistory($order_id, $order_status_id, $comment = '')
    {
        if ($this->failHistory) {
            throw new RuntimeException('History unavailable');
        }
        $this->orders[$order_id] = $order_status_id;
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET order_id = $order_id,
            order_status_id = $order_status_id, comment = '', date_added = NOW()");
    }
}

$registry->set('config', new class {
    public function get($key) { return 'RON'; }
});
$registry->set('currency', new class {
    public function convert($amount, $from, $to) { return $amount; }
});
$model = new CheckoutModel($registry);
$lib = new Bt_Ipay();
$order = random_int(1000000000, 1500000000);
$model->createPayment('interrupted', $order);
$model->failHistory = true;
try {
    $lib->finishPayment($model, 'interrupted', 'en');
    throw new RuntimeException('Expected an interrupted history write');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'History unavailable', 'A failed order transition does not report success');
}
$model->failHistory = false;
$lib->finishPayment($model, 'interrupted', 'en');
check($model->getOrder($order)['order_status_id'] === 15, 'A retry completes the missing paid transition');
$model->addOrderHistory($order, 5);
$lib->finishPayment($model, 'interrupted', 'en');
check($model->getOrder($order)['order_status_id'] === 5, 'A replay preserves a subsequent order status');
$model->addOrderHistory($order, 1);
$lib->finishPayment($model, 'interrupted', 'en');
check($model->getOrder($order)['order_status_id'] === 1, 'A replay preserves a manual reset to pending');

function callbackFor(CheckoutModel $model, string $payment): void
{
    $jwt = (object) ['payload' => (object) ['mdOrder' => $payment, 'operation' => 'deposited', 'status' => 1]];
    (new Handler($jwt, $model, 'en'))->handle();
}

function totals(MySQLi $db, int $order): array
{
    $rows = $db->query("SELECT code FROM `" . DB_PREFIX . "order_total` WHERE order_id = $order ORDER BY code")->rows;
    return array_column($rows, 'code');
}

$order++;
IPayClient::$amount = 800;
IPayClient::$loyalty = 200;
$model->createPayment('split', $order);
callbackFor($model, 'split');
$model->addOrderTotals($order, 8, 0);
$lib->finishPayment($model, 'split', 'en');
$lib->finishPayment($model, 'split', 'en');
check(totals($db, $order) === ['bt_ipay', 'bt_ipay_loy'], 'A retry adds only the missing loyalty total');
$history = $db->query("SELECT * FROM `" . DB_PREFIX . "order_history` WHERE order_id = $order");
check($history->num_rows === 1 && $model->orders[$order] === 15, 'Callback-first returns do not repeat the paid transition');

$order++;
$model->createPayment('new-split', $order);
$lib->finishPayment($model, 'new-split', 'en');
$lib->finishPayment($model, 'new-split', 'en');
check(totals($db, $order) === ['bt_ipay', 'bt_ipay_loy'], 'A fresh split records both totals exactly once');

$order++;
IPayClient::$loyalty = 0;
$model->createPayment('short', $order);
foreach (['first return', 'replay'] as $attempt) {
    try {
        $lib->finishPayment($model, 'short', 'en');
        throw new RuntimeException('An underpayment was accepted');
    } catch (PaymentErrorException $error) {
        check($model->getOrder($order)['order_status_id'] === 1 && !totals($db, $order), "Underpayment rejected on $attempt");
    }
}
IPayClient::$amount = 1000;

require DIR_SYSTEM . 'engine/controller.php';
require DIR_SYSTEM . 'library/response.php';
require $root . '/catalog/controller/payment/bt_ipay.php';
$controller = new Opencart\Catalog\Controller\Extension\IpayOpencart\Payment\BtIpay($registry);
$controller->model_extension_ipay_opencart_payment_bt_ipay = $model;
$controller->load = new class {
    public function model($route) {}
    public function language($route) {}
};
$controller->language = new class {
    public function get($key) { return $key; }
};
$controller->url = new class {
    public function link($route) { return $route; }
};
$controller->cart = new class {
    public $cleared = false;
    public function clear() { $this->cleared = true; }
};
$controller->response = new class extends Opencart\System\Library\Response {
    public $route;
    public function redirect(string $url, int $status = 302): void { $this->route = $url; }
};
$controller->session = (object) ['data' => ['order_id' => $order + 1]];
$controller->request = (object) ['get' => ['orderId' => 'split']];
$controller->finish();
check($controller->response->route === 'checkout/cart' && $controller->session->data['order_id'] === $order + 1,
    'An old success cannot complete the active checkout');
IPayClient::$status = 'DECLINED';
$controller->finish();
check(!$controller->cart->cleared && $controller->session->data['order_id'] === $order + 1,
    'An old failure cannot clear the active cart');
IPayClient::$status = 'DEPOSITED';
$controller->session->data['order_id'] = $model->getOrderId('split');
$controller->finish();
check($controller->response->route === 'checkout/success', 'A matching checkout still reaches success');

$order++;
$model->createPayment('card-failure', $order);
$model->failCard = true;
IPayClient::$binding = true;
Log::$messages = [];
$lib->finishPayment($model, 'card-failure', 'en');
$lib->finishPayment($model, 'card-failure', 'en');
check($model->orders[$order] === 15 && totals($db, $order) === ['bt_ipay']
    && count(Log::$messages) === 1 && strpos(Log::$messages[0], 'Card storage unavailable') !== false,
    'Card storage errors are logged once and do not fail a paid checkout');
$model->failCard = false;
IPayClient::$binding = false;

$order++;
$model->createPayment('superseded', $order);
$model->updatePaymentStatus('superseded', 'DEPOSITED');
$model->createPayment('new-attempt', $order);
$lib->finishPayment($model, 'superseded', 'en');
check($model->getOrder($order)['order_status_id'] === 1, 'An older payment cannot transition a newer attempt');

$order++;
$model->createPayment('busy', $order);
$controller->request->get['orderId'] = 'busy';
$controller->session->data['order_id'] = $order;
$controller->response->route = null;
$other = new CheckoutModel(new Registry());
$other->db = connection();
$other->withOrderLock($order, function () use ($controller, $model, $db, $order) {
    $controller->finish();
    check($controller->response->route === null && in_array('HTTP/1.1 503 Service Unavailable', $controller->response->getHeaders(), true)
        && in_array('Retry-After: 5', $controller->response->getHeaders(), true)
        && !$controller->cart->cleared && $controller->session->data['order_id'] === $order,
        'A busy return asks for a retry without redirecting or clearing checkout');
    try {
        callbackFor($model, 'busy');
        throw new RuntimeException('Callback wrote without owning the lock');
    } catch (LockUnavailable $error) {
        check($model->getPaymentStatuses('busy')['status'] === 'CREATED' && !isset($model->orders[$order]) && !totals($db, $order),
            'Neither request writes while another connection owns the order lock');
    }
});
callbackFor($model, 'busy');
$controller->finish();
check($controller->response->route === 'checkout/success' && totals($db, $order) === ['bt_ipay'],
    'The callback and return succeed after release');

try {
    $model->withOrderLock($order, function () {
        throw new RuntimeException('Interrupted request');
    });
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Interrupted request', 'Lock cleanup preserves the original error');
}
$other->withOrderLock($order, function () {
    check(true, 'Another connection can acquire the lock after an exception');
});

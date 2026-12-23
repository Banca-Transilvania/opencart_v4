<?php
// Run with php regression-tests/admin.php /path/to/opencart/config.php on a test install.
use BTransilvania\Api\IPayClient;
use Opencart\Admin\Model\Extension\IpayOpencart\Payment\BtIpay as AdminBtIpay;
use Opencart\Catalog\Model\Extension\IpayOpencart\Payment\BtIpay as CatalogBtIpay;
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
require __DIR__ . '/gateway.php';
require $root . '/system/library/bt_ipay.php';
require $root . '/admin/model/payment/bt_ipay.php';
require $root . '/catalog/model/payment/bt_ipay.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("FAIL $test");
    }
    echo "PASS $test\n";
}

/** Does not wait for a busy lock, so the suite stays fast. */
class NoWaitMySQLi extends MySQLi
{
    public function query(string $sql): mixed
    {
        return parent::query(preg_replace("/GET_LOCK\\(('[^']+'), 10\\)/", 'GET_LOCK($1, 0)', $sql));
    }
}

class AdminModel extends AdminBtIpay
{
    public $statuses = [];

    public function getConfig(string $code)
    {
        return ['statusReversed' => '7', 'statusRefunded' => '11', 'statusDeposited' => '15', 'statusPartiallyRefunded' => '17'][$code] ?? 'dummy';
    }

    public function getOrderCurrency(int $orderId): string
    {
        return 'RON';
    }

    public function addOrderHistory($order_id, $order_status_id, $comment = '')
    {
        $this->statuses[] = $order_status_id;
    }
}

function connection(): MySQLi
{
    return new NoWaitMySQLi(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
}

$registry = new Registry();
$db = connection();
$registry->set('db', $db);
$registry->set('config', new class {
    public function get($key) { return 'RON'; }
});
$registry->set('currency', new class {
    public function convert($amount, $from, $to) { return $amount; }
    public function format($amount, $currency, $value) { return "$amount $currency"; }
});

// Shadow the installed tables on this connection only. Never copy store data.
foreach (['bt_ipay_payments', 'bt_ipay_refunds', 'order_total'] as $name) {
    $table = DB_PREFIX . $name;
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->row['Create Table'];
    $db->query(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $ddl));
}

$model = new AdminModel($registry);
$lib = new Bt_Ipay();
$order = random_int(1000000000, 1500000000);

// A storefront request on its own connection competes for the same order.
$storefront = new CatalogBtIpay(new Registry());
$storefront->db = connection();

$actions = [
    'capture' => ['APPROVED', 'deposit', 'DEPOSITED', 15, function (int $order) use ($lib, $model) { return $lib->capture($model, 'en', $order, 10); }],
    'cancel' => ['APPROVED', 'reverse', 'REVERSED', 7, function (int $order) use ($lib, $model) { return $lib->cancel($model, 'en', $order); }],
    'refund' => ['DEPOSITED', 'refund', 'PARTIALLY_REFUNDED', 17, function (int $order) use ($lib, $model) { return $lib->refund($model, 'en', $order, 4); }],
];

foreach ($actions as $name => [$before, $request, $after, $orderStatus, $run]) {
    $order++;
    $db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_payments` SET order_id = $order, ipay_id = '$name', amount = 10, status = '$before', created_at = NOW()");
    IPayClient::$status = $before;
    $status = function () use ($model, $order) { return $model->getPaymentByOrderId($order)['status']; };

    IPayClient::$requests = [];
    $model->statuses = [];
    $result = null;
    $storefront->withOrderLock($order, function () use ($run, $order, &$result) { $result = $run($order); });
    check($result['error'] === true && IPayClient::$requests === [] && $status() === $before && $model->statuses === [],
        "A busy order stops the $name before it contacts the bank");

    $free = [];
    IPayClient::$onRequest = function () use ($storefront, $order, &$free) {
        try {
            $storefront->withOrderLock($order, function () {});
            $free[] = true;
        } catch (BtIpay\Opencart\Order\LockUnavailable $error) {
        }
    };
    $result = $run($order);
    IPayClient::$onRequest = null;
    check($result['error'] === false && in_array($request, IPayClient::$requests, true) && $status() === $after && $model->statuses === [$orderStatus],
        "The $name succeeds after release");
    check($free === [], "The $name holds the order lock during every bank request");
    $storefront->withOrderLock($order, function () use ($name) { check(true, "The $name releases the order lock"); });
}

$refundTotals = function (int $order) use ($db): int {
    return $db->query("SELECT 1 FROM `" . DB_PREFIX . "order_total` WHERE order_id = $order AND code IN ('bt_ipay_total_refunded', 'bt_ipay_total_available')")->num_rows;
};
$refunded = $order;
$model->updateOrderRefundTotals(++$order);
$model->updateOrderRefundTotals($order);
check($refundTotals($refunded) === 2 && $refundTotals($order) === 2, 'A refund replaces only the refund totals of its own order');

$db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_payments` SET order_id = " . ++$order . ", ipay_id = 'large', amount = 1234.56, status = 'DEPOSITED', created_at = NOW()");
$model->updateOrderRefundTotals($order);
$available = $db->query("SELECT `value` FROM `" . DB_PREFIX . "order_total` WHERE order_id = $order AND code = 'bt_ipay_total_available'")->row['value'];
check((float) $available === 1234.56, 'The amount left to refund is stored in full from 1,000 upwards');

$db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_payments` SET order_id = " . ++$order . ", ipay_id = 'lost', amount = 10, status = 'DEPOSITED', created_at = NOW()");
IPayClient::$onRequest = function () { throw new RuntimeException('Bank unavailable'); };
$result = $lib->refund($model, 'en', $order, 4);
IPayClient::$onRequest = null;
check($result === ['error' => true, 'message' => 'Bank unavailable'], 'A bank failure still reaches the merchant');
$storefront->withOrderLock($order, function () { check(true, 'A bank failure releases the order lock'); });

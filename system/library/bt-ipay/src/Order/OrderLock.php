<?php
namespace BtIpay\Opencart\Order;

class OrderLock
{
    /**
     * Run the process while this connection owns the lock of the order.
     *
     * @param object $db OpenCart database connection
     *
     * @return mixed result of the process
     * @throws LockUnavailable if the lock is still busy after 10 seconds
     */
    public static function run($db, int $orderId, callable $process)
    {
        // MySQL lock names are server-wide and limited to 64 characters.
        $name = 'bt_ipay_' . md5(DB_DATABASE . '.' . DB_PREFIX . $orderId);
        $result = $db->query("SELECT GET_LOCK('$name', 10) AS acquired");
        if ((int) ($result->row['acquired'] ?? 0) !== 1) {
            throw new LockUnavailable("Could not lock order " . $orderId);
        }

        try {
            return $process();
        } finally {
            $db->query("SELECT RELEASE_LOCK('$name')");
        }
    }
}

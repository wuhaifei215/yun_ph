<?php

namespace OrderStorage\Contract;

use OrderStorage\ValueObject\OrderQueryCriteria;

interface OrderRepositoryInterface
{
    public function create(array $orderData);

    public function findBySystemOrderId($orderId, $merchantId = null, $consistency = 'strong');

    public function findByMerchantOrderId($merchantId, $outTradeId, $consistency = 'strong');

    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array());

    public function search(
        OrderQueryCriteria $criteria,
        $cursor = null,
        $limit = 20,
        $consistency = 'eventual'
    );
}

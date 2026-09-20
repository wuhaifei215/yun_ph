<?php

namespace OrderStorage\Contract;

use OrderStorage\ValueObject\OrderQueryCriteria;

interface OrderRepositoryInterface
{
    public function create(array $orderData);

    public function findBySystemOrderId($orderId, $merchantId = null, $consistency = 'strong');

    public function findByMerchantOrderId($merchantId, $outTradeId, $consistency = 'strong');

    public function findByMerchantOrderIdOnDate($merchantId, $outTradeId, $date, $consistency = 'strong');

    public function findRecentByMerchantReference(
        $merchantId,
        $reference,
        $startDate,
        $endDate,
        $consistency = 'strong'
    );

    public function findBySystemOrderIdForUpdate(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus
    );

    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array());

    public function findPendingQueryCandidates(OrderQueryCriteria $criteria, $limit = 100);

    public function transitionQueryLock($orderId, $expectedQueryState, $targetQueryState);

    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt);

    public function updateLockStatus(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus,
        $targetLockStatus
    );

    public function search(
        OrderQueryCriteria $criteria,
        $cursor = null,
        $limit = 20,
        $consistency = 'eventual'
    );
}

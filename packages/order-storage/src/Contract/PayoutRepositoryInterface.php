<?php

namespace OrderStorage\Contract;

use OrderStorage\ValueObject\PayoutQueryCriteria;

interface PayoutRepositoryInterface
{
    public function create(array $payoutData);

    public function createMany(array $payoutRows);

    public function updateThirdPartyOrderId($orderId, $thirdPartyOrderId);

    public function acquireSubmissionLock($orderId, $lockTime);

    public function finishSubmissionAttempt($orderId, $submitted, $attemptedAt);

    public function releaseSubmissionLock($orderId);

    public function releaseExpiredSubmissionLock($orderId, $expiredBefore);

    public function findPendingQueryCandidates(PayoutQueryCriteria $criteria, $limit = 100);

    public function recordQueryAttempt($orderId, $maximumAttempts);

    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt);

    public function getAutomaticSubmissionTotals($userId, $date);

    public function getDailyTotals($userId, $date, array $filters = array());

    public function recordSkippedSubmissionAttempt($orderId, $attemptedAt);

    public function findBySystemOrderId($orderId, $userId = null, $consistency = 'strong');

    public function findByMerchantOrderId($userId, $outTradeNo, $consistency = 'strong');

    public function findByMerchantOrderIdOnDate($userId, $outTradeNo, $date, $consistency = 'strong');

    public function findRecentByMerchantReference(
        $userId,
        $reference,
        $startDate,
        $endDate,
        $consistency = 'strong'
    );

    public function findBySystemOrderIdForUpdate($orderId, array $allowedStatuses);

    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array());

    public function updateStatusFromAllowed(
        $orderId,
        array $expectedStatuses,
        $targetStatus,
        array $changes = array()
    );

    public function search(
        PayoutQueryCriteria $criteria,
        $cursor = null,
        $limit = 20,
        $consistency = 'eventual'
    );
}

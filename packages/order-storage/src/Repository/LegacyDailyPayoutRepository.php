<?php

namespace OrderStorage\Repository;

use OrderStorage\Consistency;
use OrderStorage\Contract\PayoutRepositoryInterface;
use OrderStorage\ValueObject\PayoutQueryCriteria;

final class LegacyDailyPayoutRepository extends AbstractLegacyDailyRepository implements PayoutRepositoryInterface
{
    public function create(array $payoutData)
    {
        $this->applyConsistency(Consistency::STRONG);
        if (empty($payoutData['sqdatetime'])) {
            throw new \InvalidArgumentException('sqdatetime is required');
        }
        $timestamp = strtotime($payoutData['sqdatetime']);
        if ($timestamp === false) {
            throw new \InvalidArgumentException('Invalid sqdatetime');
        }
        return $this->model->table($this->model->getRealTableName(date('Y-m-d', $timestamp)))->add($payoutData);
    }

    public function createMany(array $payoutRows)
    {
        $this->applyConsistency(Consistency::STRONG);
        if (!$payoutRows) {
            throw new \InvalidArgumentException('At least one payout row is required');
        }
        $rowsByDate = array();
        foreach ($payoutRows as $payoutData) {
            if (!is_array($payoutData) || empty($payoutData['sqdatetime'])) {
                throw new \InvalidArgumentException('sqdatetime is required');
            }
            $timestamp = strtotime($payoutData['sqdatetime']);
            if ($timestamp === false) {
                throw new \InvalidArgumentException('Invalid sqdatetime');
            }
            $rowsByDate[date('Y-m-d', $timestamp)][] = $payoutData;
        }

        $result = true;
        foreach ($rowsByDate as $date => $rows) {
            $writeResult = $this->model
                ->table($this->model->getRealTableName($date))
                ->addAll($rows);
            if ($writeResult === false) {
                return false;
            }
            $result = $writeResult;
        }
        return $result;
    }

    public function updateThirdPartyOrderId($orderId, $thirdPartyOrderId)
    {
        $this->applyConsistency(Consistency::STRONG);
        $thirdPartyOrderId = trim((string) $thirdPartyOrderId);
        if ($thirdPartyOrderId === '') {
            throw new \InvalidArgumentException('Third-party payout order id is required');
        }
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array('orderid' => array('eq', trim((string) $orderId))))
            ->save(array('three_orderid' => $thirdPartyOrderId));
    }

    public function acquireSubmissionLock($orderId, $lockTime)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('eq', 0),
                'df_lock' => array('eq', 0),
            ))
            ->save(array('df_lock' => 1, 'lock_time' => (int) $lockTime));
    }

    public function finishSubmissionAttempt($orderId, $submitted, $attemptedAt)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $changes = array(
            'last_submit_time' => (int) $attemptedAt,
            'auto_submit_try' => array('exp', 'auto_submit_try+1'),
            'df_lock' => 0,
        );
        if ($submitted) {
            $changes['is_auto'] = 1;
        }
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'df_lock' => array('eq', 1),
            ))
            ->save($changes);
    }

    public function releaseSubmissionLock($orderId)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'df_lock' => array('eq', 1),
            ))
            ->save(array('df_lock' => 0));
    }

    public function releaseExpiredSubmissionLock($orderId, $expiredBefore)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('eq', 0),
                'df_lock' => array('eq', 1),
                'lock_time' => array(array('gt', 0), array('lt', (int) $expiredBefore)),
            ))
            ->save(array('df_lock' => 0, 'lock_time' => 0));
    }

    public function findPendingQueryCandidates(PayoutQueryCriteria $criteria, $limit = 100)
    {
        $this->applyConsistency(Consistency::STRONG);
        $limit = $this->normalizeLimit($limit);
        return (array) $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,' . $limit,
            'id asc, auto_query_num asc',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
    }

    public function recordQueryAttempt($orderId, $maximumAttempts)
    {
        $this->applyConsistency(Consistency::STRONG);
        $maximumAttempts = (int) $maximumAttempts;
        if ($maximumAttempts <= 0) {
            throw new \InvalidArgumentException('Maximum query attempts must be positive');
        }
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'auto_query_num' => array('lt', $maximumAttempts),
            ))
            ->save(array('auto_query_num' => array('exp', 'auto_query_num+1')));
    }

    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt)
    {
        $this->applyConsistency(Consistency::STRONG);
        $maximumAttempts = (int) $maximumAttempts;
        if ($maximumAttempts <= 0) {
            throw new \InvalidArgumentException('Maximum reissue attempts must be positive');
        }
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('in', array(2, 4)),
                'notifyurl' => array('neq', ''),
                'num' => array('lt', $maximumAttempts),
                'last_reissue_time' => array('lt', (int) $minimumLastAttempt),
            ))
            ->save(array(
                'num' => array('exp', 'num+1'),
                'last_reissue_time' => time(),
            ));
    }

    public function getAutomaticSubmissionTotals($userId, $date)
    {
        $this->applyConsistency(Consistency::STRONG);
        $criteria = new PayoutQueryCriteria(
            $date,
            $date,
            (int) $userId,
            array('is_auto' => array('eq', 1))
        );
        return $this->getTotals($criteria);
    }

    public function getDailyTotals($userId, $date, array $filters = array())
    {
        $this->applyConsistency(Consistency::STRONG);
        return $this->getTotals(new PayoutQueryCriteria($date, $date, (int) $userId, $filters));
    }

    private function getTotals(PayoutQueryCriteria $criteria)
    {
        $rows = $this->model->getOrderByDateRange(
            'COUNT(id) AS order_count,SUM(tkmoney) AS total_amount',
            $criteria->toLegacyWhere(),
            '',
            '',
            '',
            array('max_days' => 1, 'max_execution_time' => 30000)
        );
        $row = $rows ? $rows[0] : array();
        return array(
            'count' => isset($row['order_count']) ? (int) $row['order_count'] : 0,
            'amount' => isset($row['total_amount']) ? (string) $row['total_amount'] : '0',
        );
    }

    public function recordSkippedSubmissionAttempt($orderId, $attemptedAt)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('eq', 0),
                'df_lock' => array('eq', 0),
            ))
            ->save(array(
                'last_submit_time' => (int) $attemptedAt,
                'auto_submit_try' => array('exp', 'auto_submit_try+1'),
            ));
    }

    public function findBySystemOrderId($orderId, $userId = null, $consistency = Consistency::STRONG)
    {
        $this->applyConsistency($consistency);
        $where = array();
        if ($userId !== null) {
            $where['userid'] = array('eq', (int) $userId);
        }
        return $this->model->findByOrderId($orderId, implode(',', (new PayoutQueryCriteria(
            date('Y-m-d'), date('Y-m-d')
        ))->fields()), $where);
    }

    public function findByMerchantOrderId($userId, $outTradeNo, $consistency = Consistency::STRONG)
    {
        $orderId = $this->locateMerchantOrder((int) $userId, trim((string) $outTradeNo));
        if (!$orderId) {
            return null;
        }
        return $this->findBySystemOrderId($orderId, $userId, $consistency);
    }

    public function findByMerchantOrderIdOnDate(
        $userId,
        $outTradeNo,
        $date,
        $consistency = Consistency::STRONG
    ) {
        $this->applyConsistency($consistency);
        $date = trim((string) $date);
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$parsedDate || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $parsedDate->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Invalid payout query date');
        }
        $outTradeNo = trim((string) $outTradeNo);
        if ($outTradeNo === '') {
            throw new \InvalidArgumentException('Merchant payout order id is required');
        }
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'userid' => array('eq', (int) $userId),
                'out_trade_no' => array('eq', $outTradeNo),
                'sqdatetime' => array('between', array(
                    $date . ' 00:00:00',
                    $date . ' 23:59:59',
                )),
            ))
            ->field(implode(',', (new PayoutQueryCriteria($date, $date))->fields()))
            ->find();
    }

    public function findRecentByMerchantReference(
        $userId,
        $reference,
        $startDate,
        $endDate,
        $consistency = Consistency::STRONG
    ) {
        $reference = trim((string) $reference);
        if ($this->model->getDateFromOrderId($reference) !== false) {
            return $this->findBySystemOrderId($reference, $userId, $consistency);
        }
        $this->applyConsistency($consistency);
        $criteria = new PayoutQueryCriteria(
            $startDate,
            $endDate,
            (int) $userId,
            array('out_trade_no' => array('eq', $reference))
        );
        $rows = $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,1',
            'sqdatetime desc,id desc',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
        return $rows ? $rows[0] : null;
    }

    public function findBySystemOrderIdForUpdate($orderId, array $allowedStatuses)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $statuses = $this->normalizeStatuses($allowedStatuses);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('in', implode(',', $statuses)),
            ))
            ->lock(true)
            ->field(implode(',', (new PayoutQueryCriteria(date('Y-m-d'), date('Y-m-d')))->fields()))
            ->find();
    }

    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array())
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $changes['status'] = $targetStatus;
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('eq', $expectedStatus),
            ))
            ->save($changes);
    }

    public function updateStatusFromAllowed(
        $orderId,
        array $expectedStatuses,
        $targetStatus,
        array $changes = array()
    ) {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $statuses = $this->normalizeStatuses($expectedStatuses);
        $changes['status'] = $targetStatus;
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'orderid' => array('eq', trim((string) $orderId)),
                'status' => array('in', implode(',', $statuses)),
            ))
            ->save($changes);
    }

    public function search(
        PayoutQueryCriteria $criteria,
        $cursor = null,
        $limit = 20,
        $consistency = Consistency::EVENTUAL
    ) {
        $this->applyConsistency($consistency);
        $limit = $this->normalizeLimit($limit);
        $queryOptions = array('max_days' => 7, 'max_execution_time' => 30000);
        $cursor = $this->normalizeCursor($cursor, 'datetime');
        if ($cursor !== null) {
            $queryOptions['cursor'] = $cursor;
        }
        $rows = $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,' . ($limit + 1),
            'sqdatetime desc,id desc',
            '',
            $queryOptions
        );
        return $this->resultPage((array) $rows, $limit, 'sqdatetime');
    }

    private function normalizeStatuses(array $statuses)
    {
        $result = array();
        foreach ($statuses as $status) {
            if (!is_numeric($status) || (int) $status < 0) {
                throw new \InvalidArgumentException('Payout status must be a non-negative integer');
            }
            $result[] = (int) $status;
        }
        $result = array_values(array_unique($result));
        if (!$result) {
            throw new \InvalidArgumentException('At least one payout status is required');
        }
        return $result;
    }
}

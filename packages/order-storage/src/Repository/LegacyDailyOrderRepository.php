<?php

namespace OrderStorage\Repository;

use OrderStorage\Consistency;
use OrderStorage\Contract\OrderRepositoryInterface;
use OrderStorage\ValueObject\OrderQueryCriteria;

final class LegacyDailyOrderRepository extends AbstractLegacyDailyRepository implements OrderRepositoryInterface
{
    public function create(array $orderData)
    {
        $this->applyConsistency(Consistency::STRONG);
        if (empty($orderData['pay_applydate'])) {
            throw new \InvalidArgumentException('pay_applydate is required');
        }
        $date = date('Y-m-d', (int) $orderData['pay_applydate']);
        return $this->model->table($this->model->getRealTableName($date))->add($orderData);
    }

    public function findBySystemOrderId($orderId, $merchantId = null, $consistency = Consistency::STRONG)
    {
        $this->applyConsistency($consistency);
        $where = array();
        if ($merchantId !== null) {
            $where['pay_memberid'] = array('eq', (int) $merchantId);
        }
        return $this->model->findByOrderId($orderId, implode(',', (new OrderQueryCriteria(
            date('Y-m-d'), date('Y-m-d')
        ))->fields()), $where);
    }

    public function findByMerchantOrderId($merchantId, $outTradeId, $consistency = Consistency::STRONG)
    {
        $orderId = $this->locateMerchantOrder((int) $merchantId, trim((string) $outTradeId));
        if (!$orderId) {
            return null;
        }
        return $this->findBySystemOrderId($orderId, $merchantId, $consistency);
    }

    public function findByMerchantOrderIdOnDate(
        $merchantId,
        $outTradeId,
        $date,
        $consistency = Consistency::STRONG
    ) {
        $this->applyConsistency($consistency);
        $date = trim((string) $date);
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$parsedDate || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $parsedDate->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Invalid order query date');
        }
        $outTradeId = trim((string) $outTradeId);
        if ($outTradeId === '') {
            throw new \InvalidArgumentException('Merchant order id is required');
        }
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'pay_memberid' => array('eq', (int) $merchantId),
                'out_trade_id' => array('eq', $outTradeId),
                'pay_applydate' => array('between', array(
                    strtotime($date . ' 00:00:00'),
                    strtotime($date . ' 23:59:59'),
                )),
            ))
            ->field(implode(',', (new OrderQueryCriteria($date, $date))->fields()))
            ->find();
    }

    public function findRecentByMerchantReference(
        $merchantId,
        $reference,
        $startDate,
        $endDate,
        $consistency = Consistency::STRONG
    ) {
        $reference = trim((string) $reference);
        if ($this->model->getDateFromOrderId($reference) !== false) {
            return $this->findBySystemOrderId($reference, $merchantId, $consistency);
        }
        $this->applyConsistency($consistency);
        $criteria = new OrderQueryCriteria(
            $startDate,
            $endDate,
            (int) $merchantId,
            array('out_trade_id' => array('eq', $reference))
        );
        $rows = $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,1',
            'pay_applydate desc,id desc',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
        return $rows ? $rows[0] : null;
    }

    public function findBySystemOrderIdForUpdate(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus
    ) {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $statuses = $this->normalizeStatuses($allowedPaymentStatuses);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'pay_orderid' => array('eq', trim((string) $orderId)),
                'pay_status' => array('in', implode(',', $statuses)),
                'lock_status' => array('eq', (int) $expectedLockStatus),
            ))
            ->lock(true)
            ->field(implode(',', (new OrderQueryCriteria(date('Y-m-d'), date('Y-m-d')))->fields()))
            ->find();
    }

    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array())
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $changes['pay_status'] = $targetStatus;
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'pay_orderid' => array('eq', trim((string) $orderId)),
                'pay_status' => array('eq', $expectedStatus),
            ))
            ->save($changes);
    }

    public function findPendingQueryCandidates(OrderQueryCriteria $criteria, $limit = 100)
    {
        $this->applyConsistency(Consistency::STRONG);
        $limit = $this->normalizeLimit($limit);
        return (array) $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,' . $limit,
            'id desc',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
    }

    public function transitionQueryLock($orderId, $expectedQueryState, $targetQueryState)
    {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'pay_orderid' => array('eq', trim((string) $orderId)),
                'pay_status' => array('eq', 0),
                'num' => array('eq', (int) $expectedQueryState),
            ))
            ->save(array('num' => (int) $targetQueryState));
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
                'pay_orderid' => array('eq', trim((string) $orderId)),
                'pay_status' => array('eq', 1),
                'num' => array('lt', $maximumAttempts),
                'last_reissue_time' => array('lt', (int) $minimumLastAttempt),
            ))
            ->save(array(
                'num' => array('exp', 'num+1'),
                'last_reissue_time' => time(),
            ));
    }

    public function updateLockStatus(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus,
        $targetLockStatus
    ) {
        $this->applyConsistency(Consistency::STRONG);
        $date = $this->requireSystemOrderDate($orderId);
        $statuses = $this->normalizeStatuses($allowedPaymentStatuses);
        return $this->model
            ->table($this->model->getRealTableName($date))
            ->where(array(
                'pay_orderid' => array('eq', trim((string) $orderId)),
                'pay_status' => array('in', implode(',', $statuses)),
                'lock_status' => array('eq', (int) $expectedLockStatus),
            ))
            ->save(array('lock_status' => (int) $targetLockStatus));
    }

    public function search(
        OrderQueryCriteria $criteria,
        $cursor = null,
        $limit = 20,
        $consistency = Consistency::EVENTUAL
    ) {
        $this->applyConsistency($consistency);
        $limit = $this->normalizeLimit($limit);
        $queryOptions = array('max_days' => 7, 'max_execution_time' => 30000);
        $cursor = $this->normalizeCursor($cursor, 'integer');
        if ($cursor !== null) {
            $queryOptions['cursor'] = $cursor;
        }
        $rows = $this->model->getOrderByDateRange(
            implode(',', $criteria->fields()),
            $criteria->toLegacyWhere(),
            '0,' . ($limit + 1),
            'pay_applydate desc,id desc',
            '',
            $queryOptions
        );
        return $this->resultPage((array) $rows, $limit, 'pay_applydate');
    }

    private function normalizeStatuses(array $statuses)
    {
        $result = array();
        foreach ($statuses as $status) {
            if (!is_numeric($status) || (int) $status < 0) {
                throw new \InvalidArgumentException('Payment status must be a non-negative integer');
            }
            $result[] = (int) $status;
        }
        $result = array_values(array_unique($result));
        if (!$result) {
            throw new \InvalidArgumentException('At least one payment status is required');
        }
        return $result;
    }
}

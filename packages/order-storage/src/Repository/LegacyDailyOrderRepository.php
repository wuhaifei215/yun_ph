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
}

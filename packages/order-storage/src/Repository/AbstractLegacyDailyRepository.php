<?php

namespace OrderStorage\Repository;

use OrderStorage\Consistency;
use OrderStorage\Exception\UnsupportedQueryException;

abstract class AbstractLegacyDailyRepository
{
    protected $model;
    private $merchantOrderLocator;

    public function __construct($model, callable $merchantOrderLocator = null)
    {
        $this->model = $model;
        $this->merchantOrderLocator = $merchantOrderLocator;
    }

    protected function applyConsistency($consistency)
    {
        $this->model->master(Consistency::usesPrimary($consistency));
    }

    protected function locateMerchantOrder($tenantId, $merchantOrderId)
    {
        if (!$this->merchantOrderLocator) {
            throw new UnsupportedQueryException('Merchant-order lookup requires a locator; partition scan is forbidden');
        }

        return call_user_func($this->merchantOrderLocator, $tenantId, $merchantOrderId);
    }

    protected function normalizeLimit($limit)
    {
        $limit = (int) $limit;
        if ($limit <= 0) {
            return 20;
        }

        return min(100, $limit);
    }

    protected function rejectUnsupportedCursor($cursor)
    {
        if ($cursor !== null && $cursor !== '') {
            throw new UnsupportedQueryException('Legacy cursor gateway is not implemented; OFFSET fallback is forbidden');
        }
    }

    protected function resultPage(array $rows, $limit, $timeField)
    {
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $nextCursor = null;
        if ($hasMore && $rows) {
            $last = end($rows);
            $nextCursor = array(
                'time' => isset($last[$timeField]) ? $last[$timeField] : null,
                'id' => isset($last['id']) ? $last['id'] : null,
            );
        }

        return array('items' => $rows, 'has_more' => $hasMore, 'next_cursor' => $nextCursor);
    }

    protected function requireSystemOrderDate($orderId)
    {
        $date = $this->model->getDateFromOrderId($orderId);
        if ($date === false) {
            throw new \InvalidArgumentException('Invalid system order id');
        }

        return $date;
    }
}

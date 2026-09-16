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

    protected function normalizeCursor($cursor, $timeType)
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (!is_array($cursor) || !array_key_exists('time', $cursor) || !array_key_exists('id', $cursor)) {
            throw new \InvalidArgumentException('Cursor requires time and id');
        }

        $id = filter_var($cursor['id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($id === false) {
            throw new \InvalidArgumentException('Invalid cursor id');
        }

        if ($timeType === 'integer') {
            $time = filter_var($cursor['time'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
            if ($time === false) {
                throw new \InvalidArgumentException('Invalid integer cursor time');
            }
        } elseif ($timeType === 'datetime') {
            $time = trim((string) $cursor['time']);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time);
            $errors = \DateTimeImmutable::getLastErrors();
            if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                || $date->format('Y-m-d H:i:s') !== $time) {
                throw new \InvalidArgumentException('Invalid datetime cursor time');
            }
        } else {
            throw new \InvalidArgumentException('Unsupported cursor time type');
        }

        return array('time' => $time, 'id' => $id);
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

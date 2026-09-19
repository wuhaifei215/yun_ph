<?php

namespace OrderStorage\ValueObject;

final class PayoutQueryCriteria extends AbstractQueryCriteria
{
    protected function allowedFilters()
    {
        return array(
            'orderid', 'out_trade_no', 'status', 'df_id', 'paytype', 'sqdatetime',
            'cldatetime', 'df_type', 'money', 'memo', 'bankfullname', 'payapiid', 'bankcode'
        );
    }

    protected function defaultFields()
    {
        return array(
            'id', 'orderid', 'userid', 'out_trade_no', 'sqdatetime', 'cldatetime',
            'status', 'tkmoney', 'sxfmoney', 'money', 'cost', 'df_id', 'paytype',
            'df_charge_type', 'memo', 'notifyurl', 'notifycount', 'last_notify_time',
            'additional'
        );
    }

    protected function allowedFields()
    {
        return array(
            'id', 'orderid', 'userid', 'out_trade_no', 'sqdatetime', 'cldatetime',
            'status', 'tkmoney', 'sxfmoney', 'money', 'cost', 'df_id', 'paytype',
            'bankname', 'bankzhiname', 'banknumber', 'bankfullname', 'memo', 'code',
            'bankcode', 'df_name', 'type', 'df_type', 'df_charge_type', 'notifyurl',
            'notifycount', 'last_notify_time', 'additional'
        );
    }

    public function withTenantId($tenantId)
    {
        return new self(...$this->copyArguments($tenantId));
    }

    public function toLegacyWhere()
    {
        $where = $this->filters();
        $dateField = array_key_exists('sqdatetime', $where)
            ? 'sqdatetime'
            : (array_key_exists('cldatetime', $where) ? 'cldatetime' : 'sqdatetime');
        if (!array_key_exists($dateField, $where)) {
            $where[$dateField] = array('between', array(
                $this->startDate() . ' 00:00:00',
                $this->endDate() . ' 23:59:59',
            ));
        }
        if ($this->tenantId() !== null) {
            $where['userid'] = array('eq', $this->tenantId());
        }

        return $where;
    }
}

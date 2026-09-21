<?php

namespace OrderStorage\ValueObject;

final class PayoutQueryCriteria extends AbstractQueryCriteria
{
    protected function allowedFilters()
    {
        return array(
            'orderid', 'out_trade_no', 'status', 'df_id', 'paytype', 'sqdatetime',
            'cldatetime', 'df_type', 'money', 'memo', 'bankfullname', 'payapiid',
            'bankcode', 'auto_query_num', 'userid', 'auto_submit_try', 'df_lock',
            'lock_time', 'is_auto', 'banknumber'
        );
    }

    protected function defaultFields()
    {
        return array(
            'id', 'orderid', 'userid', 'out_trade_no', 'sqdatetime', 'cldatetime',
            'status', 'tkmoney', 'sxfmoney', 'money', 'cost', 'df_id', 'paytype',
            'df_charge_type', 'memo', 'notifyurl', 'notifycount', 'last_notify_time',
            'additional', 'bankname', 'bankzhiname', 'banknumber', 'bankfullname',
            'code', 'bankcode', 'df_name', 'channel_mch_id', 'cost_rate', 'rate_type',
            'extends', 'auto_submit_try', 'last_submit_time', 'df_lock', 'lock_time',
            'auto_query_num', 'transaction_id', 'billno', 'fail_re', 'last_reissue_time',
            'num', 'is_auto', 'type', 'df_type', 'three_orderid'
        );
    }

    protected function allowedFields()
    {
        return array(
            'id', 'orderid', 'userid', 'out_trade_no', 'sqdatetime', 'cldatetime',
            'status', 'tkmoney', 'sxfmoney', 'money', 'cost', 'df_id', 'paytype',
            'bankname', 'bankzhiname', 'banknumber', 'bankfullname', 'memo', 'code',
            'bankcode', 'df_name', 'type', 'df_type', 'df_charge_type', 'notifyurl',
            'notifycount', 'last_notify_time', 'additional', 'channel_mch_id',
            'cost_rate', 'rate_type', 'extends', 'auto_submit_try', 'last_submit_time',
            'df_lock', 'lock_time', 'auto_query_num', 'transaction_id', 'billno',
            'fail_re', 'last_reissue_time', 'num', 'is_auto', 'three_orderid'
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

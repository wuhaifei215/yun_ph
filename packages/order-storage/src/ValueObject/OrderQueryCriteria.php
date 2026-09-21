<?php

namespace OrderStorage\ValueObject;

final class OrderQueryCriteria extends AbstractQueryCriteria
{
    protected function allowedFilters()
    {
        return array(
            'pay_orderid', 'out_trade_id', 'pay_status', 'channel_id', 'account_id',
            'lock_status', 'ddlx', 'pay_bankcode', 'pay_productname', 'pay_amount',
            'pay_applydate', 'pay_successdate', 'pay_tongdao', 'isdel', 'num',
            'last_reissue_time', 'pay_memberid'
        );
    }

    protected function defaultFields()
    {
        return array(
            'id', 'pay_orderid', 'pay_memberid', 'out_trade_id', 'pay_applydate',
            'pay_successdate', 'pay_status', 'pay_amount', 'pay_poundage',
            'pay_actualamount', 'cost', 'channel_id', 'account_id', 'pay_bankname',
            'pay_zh_tongdao', 'pay_channel_account', 'pay_productname', 'ddlx',
            'three_orderid', 'pay_ytongdao', 'pay_tongdao', 'lock_status', 'paytype',
            'pay_bankcode', 'memberid', 'key', 't', 'pay_notifyurl', 'pay_callbackurl',
            'attach', 'num', 'last_reissue_time'
        );
    }

    protected function allowedFields()
    {
        return array(
            'id', 'pay_orderid', 'pay_memberid', 'out_trade_id', 'pay_applydate',
            'pay_successdate', 'pay_status', 'pay_amount', 'pay_poundage',
            'pay_actualamount', 'cost', 'channel_id', 'account_id', 'pay_bankname',
            'pay_zh_tongdao', 'pay_channel_account', 'pay_productname', 'pay_tjurl', 'ddlx',
            'three_orderid', 'pay_ytongdao', 'pay_tongdao', 'lock_status', 'paytype',
            'pay_bankcode', 'isdel', 'memberid', 'key', 't', 'pay_notifyurl',
            'pay_callbackurl', 'attach', 'num', 'last_reissue_time'
        );
    }

    public function withTenantId($tenantId)
    {
        return new self(...$this->copyArguments($tenantId));
    }

    public function toLegacyWhere()
    {
        $where = $this->filters();
        $dateField = array_key_exists('pay_applydate', $where)
            ? 'pay_applydate'
            : (array_key_exists('pay_successdate', $where) ? 'pay_successdate' : 'pay_applydate');
        if (!array_key_exists($dateField, $where)) {
            $where[$dateField] = array('between', array(
                strtotime($this->startDate() . ' 00:00:00'),
                strtotime($this->endDate() . ' 23:59:59'),
            ));
        }
        if ($this->tenantId() !== null) {
            $where['pay_memberid'] = array('eq', $this->tenantId());
        }

        return $where;
    }
}

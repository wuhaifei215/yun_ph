<?php
namespace YunPh\Query;

class DateRangeGuard
{
    // 按包含首尾日期的自然日计算，允许同一天内的任意时间。
    public static function validate(array $where, $maxDays = 7)
    {
        foreach (['pay_applydate', 'pay_successdate', 'sqdatetime', 'cldatetime', 'datetime'] as $field) {
            if (!isset($where[$field]) || !is_array($where[$field])) { continue; }
            $condition = $where[$field];
            if (!isset($condition[0], $condition[1]) || strtolower($condition[0]) !== 'between') { continue; }
            $range = is_array($condition[1]) ? $condition[1] : explode(',', $condition[1]);
            if (count($range) !== 2) { return '查询时间范围格式不正确'; }
            $start = is_numeric($range[0]) ? (int)$range[0] : strtotime($range[0]);
            $end = is_numeric($range[1]) ? (int)$range[1] : strtotime($range[1]);
            if ($start === false || $end === false || $end < $start) { return '查询时间范围不正确，结束时间不能早于开始时间'; }
            $days = (strtotime(date('Y-m-d', $end)) - strtotime(date('Y-m-d', $start))) / 86400 + 1;
            if ($days > $maxDays) { return '查询时间范围不能超过' . $maxDays . '天，请缩小时间范围后重试'; }
        }
        return null;
    }
}

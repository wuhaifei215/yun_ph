<?php
// 隔离验证日期边界，不连接业务数据库。
require dirname(__DIR__, 2) . '/shared/DateRangeGuard.php';
use YunPh\Query\DateRangeGuard;
date_default_timezone_set('Asia/Shanghai');
function verifyRange($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
foreach (['pay_applydate', 'pay_successdate', 'sqdatetime', 'cldatetime'] as $field) {
    foreach ([1, 6, 7, 8] as $days) {
        $start = '2026-12-01 00:00:00';
        $end = '2026-12-' . sprintf('%02d', $days) . ' 23:59:59';
        $where = [$field => ['between', [$start, $end]]];
        verifyRange((DateRangeGuard::validate($where) === null) === ($days <= 7), '自然日边界校验错误');
        if ($field === 'pay_applydate') {
            verifyRange((DateRangeGuard::validate([$field => ['between', [strtotime($start), strtotime($end)]]]) === null) === ($days <= 7), '时间戳校验错误');
        }
    }
}
verifyRange(DateRangeGuard::validate(['sqdatetime' => ['between', ['2026-12-07', '2026-12-01']]]) !== null, '倒序日期应拒绝');
foreach (['api', 'open', 'glht', 'user'] as $site) {
    foreach (['Order', 'Wttklist'] as $model) {
        $path = dirname(__DIR__, 2) . '/' . $site . '/Application/Common/Model/' . $model . 'Model.class.php';
        $source = file_get_contents($path);
        preg_match('/public function getDateRange\(.*?\n    }/s', $source, $match);
        $class = 'RangeTest' . $site . $model;
        eval('class ' . $class . ' { ' . $match[0] . ' }');
        $instance = new $class();
        $dates = $instance->getDateRange('2026-12-01 00:00:00', '2026-12-07 23:59:59');
        verifyRange(count($dates) === 7 && $dates[0] === '20261207' && end($dates) === '20261201', '七天日期枚举错误：' . $class);
        verifyRange(count($instance->getDateRange('2026-12-01 23:00:00', '2026-12-02 01:00:00')) === 2, '跨自然日枚举错误');
    }
}
echo "日期范围及代收代付七天边界测试通过\n";

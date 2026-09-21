<?php
// Run with php -n tests/order_partition_query_test.php. Does not access external services.
namespace Common\Model {
    abstract class DailyPartitionModel
    {
        public $capturedTable;
        public $capturedField;
        public $capturedWhere;
        public $findResult = array('id' => 1);

        public function __construct() {}
        protected function createTable() {}
        public function table($table) { $this->capturedTable = $table; return $this; }
        public function field($field) { $this->capturedField = $field; return $this; }
        public function where($where) { $this->capturedWhere = $where; return $this; }
        public function find() { return $this->findResult; }
    }
}

namespace {
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message) {
        throw new \RuntimeException($message);
    });

    $checks = 0;

    function E($message)
    {
        throw new \RuntimeException($message);
    }

    function check($condition, $message)
    {
        $GLOBALS['checks']++;
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    require __DIR__ . '/../glht/Application/Common/Model/OrderModel.class.php';
    require __DIR__ . '/../glht/Application/Common/Model/WttklistModel.class.php';

    class TestOrderModel extends \Common\Model\OrderModel
    {
        public $capturedSql;
        public $queryResult = array();

        public function setOrderTables($tables)
        {
            $this->orderTables = $tables;
        }

        public function query($sql, $fetchSql = false, $master = false)
        {
            $this->capturedSql = $sql;
            return $this->queryResult;
        }
    }

    class TestWttklistModel extends \Common\Model\WttklistModel
    {
        public $capturedSql;
        public $queryResult = array();

        public function setOrderTables($tables)
        {
            $this->orderTables = $tables;
        }

        public function query($sql, $fetchSql = false, $master = false)
        {
            $this->capturedSql = $sql;
            return $this->queryResult;
        }
    }

    $model = new TestOrderModel();
    $model->setOrderTables(array(
        'pay_order',
        'pay_order0915',
        'pay_order0914',
        'pay_order0913',
        'pay_order0912',
        'pay_order0911',
        'pay_order0910',
        'pay_order0909',
        'pay_order0908',
    ));

    check($model->getDateFromOrderId('202609151234567890') === '20260915',
        'Valid order id date is extracted');
    check($model->getDateFromOrderId('202602301234567890') === false,
        'Invalid calendar date is rejected');
    check($model->getDateFromOrderId('invalid-order-id') === false,
        'Invalid order id format is rejected');
    check($model->getDateFromOrderId(array('20260915')) === false,
        'Non-scalar order id is rejected');

    $wideDateCondition = array('between', array(
        strtotime('2026-08-01 00:00:00'),
        strtotime('2026-09-15 23:59:59'),
    ));
    $model->capturedSql = null;
    $result = $model->findByOrderId(
        '202609151234567890',
        'id,pay_orderid',
        array(
            'pay_memberid' => 10001,
            'pay_applydate' => $wideDateCondition,
        )
    );
    check($result['id'] === 1, 'Single-table lookup returns model result');
    check($model->capturedTable === 'pay_order0915',
        'Current order id routes to one daily table');
    check($model->capturedField === 'id,pay_orderid',
        'Single-table lookup preserves requested fields');
    check($model->capturedWhere['pay_memberid'] === 10001,
        'Single-table lookup preserves merchant isolation condition');
    check($model->capturedWhere['pay_orderid'] === array('eq', '202609151234567890'),
        'Single-table lookup adds exact order id condition');
    check($model->capturedSql === null,
        'Order id with a 46-day filter bypasses UNION query generation');

    $model->findByOrderId('202502241234567890');
    check($model->capturedTable === 'pay_order',
        'Order before partition cutover routes to legacy table');

    $model->capturedTable = null;
    check($model->findByOrderId('202609161234567890') === null,
        'Missing partition returns no result');
    check($model->capturedTable === null,
        'Missing partition does not execute a table query');

    $twoDayOptions = array(
        'pay_applydate' => array('between', array(
            strtotime('2026-09-14 00:00:00'),
            strtotime('2026-09-15 23:59:59'),
        )),
        'lock_status' => array('neq', 1),
    );
    $model->getOrderByDateRange(
        'id,pay_orderid',
        $twoDayOptions,
        '0,50',
        'id desc',
        '',
        array('max_days' => 7, 'max_execution_time' => 30000)
    );
    check(strpos($model->capturedSql, 'MAX_EXECUTION_TIME(30000)') !== false,
        'Online query contains MySQL execution timeout');
    check(substr_count($model->capturedSql, ' UNION ALL ') === 1,
        'Two-day range generates exactly one UNION ALL');
    check(strpos($model->capturedSql, '`pay_order0915`') !== false
        && strpos($model->capturedSql, '`pay_order0914`') !== false,
        'Date range includes only expected daily tables');
    check(strpos($model->capturedSql, 'ORDER BY id desc LIMIT 0,50') !== false,
        'Ordering and pagination are preserved');

    $model->getOrderByDateRange(
        'id,pay_orderid,pay_applydate',
        $twoDayOptions,
        '0,21',
        'pay_applydate desc,id desc',
        '',
        array(
            'max_days' => 7,
            'max_execution_time' => 30000,
            'cursor' => array('time' => 1789434000, 'id' => 123),
        )
    );
    check(strpos($model->capturedSql,
        '(pay_applydate < 1789434000 OR (pay_applydate = 1789434000 AND id < 123))') !== false,
        'Order cursor uses the stable time and id boundary');
    check(strpos($model->capturedSql, 'OFFSET') === false,
        'Order cursor query never falls back to OFFSET');
    $model->capturedSql = null;
    try {
        $model->getOrderByDateRange(
            'id,pay_applydate',
            $twoDayOptions,
            '0,21',
            'pay_applydate desc,id desc',
            '',
            array('cursor' => array('time' => '0 OR 1=1', 'id' => 123))
        );
        check(false, 'Unsafe order cursor was accepted');
    } catch (\RuntimeException $error) {
        check($model->capturedSql === null,
            'Unsafe order cursor is rejected before SQL execution');
    }

    $eightDayOptions = array(
        'pay_applydate' => array('between', array(
            strtotime('2026-09-08 00:00:00'),
            strtotime('2026-09-15 23:59:59'),
        )),
    );
    try {
        $model->getOrderByDateRange(
            'id',
            $eightDayOptions,
            '',
            '',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
        check(false, 'Eight-day online query was accepted');
    } catch (\RuntimeException $error) {
        check(strpos($error->getMessage(), '最多支持7天') !== false,
            'Eight-day online query is rejected before SQL execution');
    }

    $model->getOrderByDateRange(
        'id',
        $twoDayOptions,
        '',
        '',
        '',
        array('max_execution_time' => 999999)
    );
    check(strpos($model->capturedSql, 'MAX_EXECUTION_TIME(60000)') !== false,
        'Execution timeout is capped at 60 seconds');

    $model->getOrderByDateRange('id', $twoDayOptions);
    check(strpos($model->capturedSql, 'MAX_EXECUTION_TIME') === false,
        'Legacy callers remain unchanged when query protection is omitted');

    $model->queryResult = array(array('tp_count' => 1), array('tp_count' => 2));
    check($model->getCount(
        $twoDayOptions,
        array('max_days' => 7, 'max_execution_time' => 30000)
    ) === 3, 'Count forwards query protection and sums partitions');

    $withdrawalModel = new TestWttklistModel();
    $withdrawalModel->setOrderTables(array(
        'pay_wttklist',
        'pay_wttklist0915',
        'pay_wttklist0914',
        'pay_wttklist0913',
        'pay_wttklist0912',
        'pay_wttklist0911',
        'pay_wttklist0910',
        'pay_wttklist0909',
    ));

    check($withdrawalModel->getDateFromOrderId('Q202609151234567890') === '20260915',
        'Valid withdrawal order id date is extracted after its prefix');
    check($withdrawalModel->getDateFromOrderId('q202609151234567890') === false,
        'Lowercase withdrawal order prefix is rejected');
    check($withdrawalModel->getDateFromOrderId('Q202602301234567890') === false,
        'Invalid withdrawal calendar date is rejected');

    $withdrawalModel->capturedSql = null;
    $withdrawal = $withdrawalModel->findByOrderId(
        'Q202609151234567890',
        'id,orderid,status,money',
        array(
            'userid' => 1,
            'sqdatetime' => array('between', array(
                '2026-08-01 00:00:00',
                '2026-09-15 23:59:59',
            )),
        )
    );
    check($withdrawal['id'] === 1, 'Withdrawal single-table lookup returns model result');
    check($withdrawalModel->capturedTable === 'pay_wttklist0915',
        'Withdrawal order id routes to one daily table');
    check($withdrawalModel->capturedWhere['userid'] === 1,
        'Withdrawal single-table lookup preserves user isolation condition');
    check($withdrawalModel->capturedWhere['orderid'] === array('eq', 'Q202609151234567890'),
        'Withdrawal single-table lookup adds exact order id condition');
    check($withdrawalModel->capturedSql === null,
        'Withdrawal order id with a wide filter bypasses UNION generation');

    $withdrawalModel->findByOrderId('P202502241234567890');
    check($withdrawalModel->capturedTable === 'pay_wttklist',
        'Withdrawal before partition cutover routes to legacy table');

    check(count($withdrawalModel->getDateRange(
        '2026-09-15 00:00:00',
        '2026-09-15 23:59:59'
    )) === 1, 'Withdrawal same-day range generates one date');
    check(count($withdrawalModel->getDateRange(
        '2026-09-09 00:00:00',
        '2026-09-15 23:59:59'
    )) === 7, 'Withdrawal seven-day range generates seven dates');

    $withdrawalTwoDayOptions = array(
        'sqdatetime' => array('between', array(
            '2026-09-14 00:00:00',
            '2026-09-15 23:59:59',
        )),
        'status' => array('between', array(2, 3)),
    );
    $withdrawalModel->getOrderByDateRange(
        'id,orderid',
        $withdrawalTwoDayOptions,
        '0,15',
        'id desc',
        '',
        array('max_days' => 7, 'max_execution_time' => 30000)
    );
    check(strpos($withdrawalModel->capturedSql, 'MAX_EXECUTION_TIME(30000)') !== false,
        'Withdrawal online query contains MySQL execution timeout');
    check(substr_count($withdrawalModel->capturedSql, ' UNION ALL ') === 1,
        'Withdrawal two-day range generates exactly one UNION ALL');

    $withdrawalModel->getOrderByDateRange(
        'id,orderid,sqdatetime',
        $withdrawalTwoDayOptions,
        '0,16',
        'sqdatetime desc,id desc',
        '',
        array(
            'max_days' => 7,
            'max_execution_time' => 30000,
            'cursor' => array('time' => '2026-09-15 12:34:56', 'id' => 456),
        )
    );
    check(strpos($withdrawalModel->capturedSql,
        "(sqdatetime < '2026-09-15 12:34:56' OR (sqdatetime = '2026-09-15 12:34:56' AND id < 456))") !== false,
        'Withdrawal cursor uses the stable time and id boundary');
    check(strpos($withdrawalModel->capturedSql, 'OFFSET') === false,
        'Withdrawal cursor query never falls back to OFFSET');
    $withdrawalModel->capturedSql = null;
    try {
        $withdrawalModel->getOrderByDateRange(
            'id,sqdatetime',
            $withdrawalTwoDayOptions,
            '0,16',
            'sqdatetime desc,id desc',
            '',
            array('cursor' => array('time' => "2026-09-15 12:34:56' OR 1=1", 'id' => 456))
        );
        check(false, 'Unsafe withdrawal cursor was accepted');
    } catch (\RuntimeException $error) {
        check($withdrawalModel->capturedSql === null,
            'Unsafe withdrawal cursor is rejected before SQL execution');
    }

    $withdrawalEightDayOptions = array(
        'sqdatetime' => array('between', array(
            '2026-09-08 00:00:00',
            '2026-09-15 23:59:59',
        )),
    );
    try {
        $withdrawalModel->getOrderByDateRange(
            'id',
            $withdrawalEightDayOptions,
            '',
            '',
            '',
            array('max_days' => 7, 'max_execution_time' => 30000)
        );
        check(false, 'Eight-day withdrawal online query was accepted');
    } catch (\RuntimeException $error) {
        check(strpos($error->getMessage(), '最多支持7天') !== false,
            'Eight-day withdrawal online query is rejected before SQL execution');
    }

    $adminController = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/Controller/OrderController.class.php'
    );
    $userController = file_get_contents(
        __DIR__ . '/../glht/Application/User/Controller/OrderController.class.php'
    );
    $adminWithdrawalController = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/Controller/WithdrawalController.class.php'
    );
    $glhtCommonFunctions = file_get_contents(
        __DIR__ . '/../glht/Application/Common/Common/function.php'
    );
    $userWithdrawalController = file_get_contents(
        __DIR__ . '/../glht/Application/User/Controller/WithdrawalController.class.php'
    );
    $statisticsController = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/Controller/StatisticsController.class.php'
    );
    $apiPayController = file_get_contents(
        __DIR__ . '/../api/Application/Pay/Controller/PayController.class.php'
    );
    $glhtPayController = file_get_contents(
        __DIR__ . '/../glht/Application/Pay/Controller/PayController.class.php'
    );
    $apiPayoutController = file_get_contents(
        __DIR__ . '/../api/Application/Payment/Controller/CreateDFController.class.php'
    );
    $apiPayout2Controller = file_get_contents(
        __DIR__ . '/../api/Application/Payment/Controller/CreateDF2Controller.class.php'
    );
    $userDfpayController = file_get_contents(
        __DIR__ . '/../user/Application/Payment/Controller/DfpayController.class.php'
    );
    $apiCommonFunctions = file_get_contents(
        __DIR__ . '/../api/Application/Common/Common/function.php'
    );
    $openCommonFunctions = file_get_contents(
        __DIR__ . '/../open/Application/Common/Common/function.php'
    );
    $apiAutodfController = file_get_contents(
        __DIR__ . '/../api/Application/Cli/Controller/AutodfController.class.php'
    );
    $openAutodfController = file_get_contents(
        __DIR__ . '/../open/Application/Cli/Controller/AutodfController.class.php'
    );
    $glhtAutodfController = file_get_contents(
        __DIR__ . '/../glht/Application/Cli/Controller/AutodfController.class.php'
    );
    $userCommonFunctions = file_get_contents(
        __DIR__ . '/../user/Application/Common/Common/function.php'
    );
    $userPaymentController = file_get_contents(
        __DIR__ . '/../user/Application/Payment/Controller/PaymentController.class.php'
    );
    $userPaymentIndexController = file_get_contents(
        __DIR__ . '/../user/Application/Payment/Controller/IndexController.class.php'
    );
    $paymentBaseControllers = array(
        file_get_contents(__DIR__ . '/../api/Application/Payment/Controller/PaymentController.class.php'),
        file_get_contents(__DIR__ . '/../open/Application/Payment/Controller/PaymentController.class.php'),
        file_get_contents(__DIR__ . '/../glht/Application/Payment/Controller/PaymentController.class.php'),
        $userPaymentController,
    );
    check(substr_count($adminController, 'findByOrderId(') >= 2,
        'Admin normal and frozen lists use single-table lookup');
    $adminIndexStart = strpos($adminController, 'public function index()');
    $adminIndexEnd = strpos($adminController, 'public function indexCount()', $adminIndexStart);
    $adminIndex = substr($adminController, $adminIndexStart, $adminIndexEnd - $adminIndexStart);
    check(strpos($adminIndex, 'OrderQueryService') !== false,
        'Admin order list uses the shared query service');
    check(strpos($adminIndex, '->getCount(') === false,
        'Admin order list no longer executes a total count query');
    check(strpos($adminIndex, 'CursorCodec::decode') !== false,
        'Admin order list accepts a validated cursor token');
    $adminFrozenStart = strpos($adminController, 'public function frozenOrder()');
    $adminFrozenEnd = strpos($adminController, 'public function getAccount()', $adminFrozenStart);
    $adminFrozen = substr(
        $adminController,
        $adminFrozenStart,
        $adminFrozenEnd - $adminFrozenStart
    );
    check(strpos($adminFrozen, 'OrderQueryService') !== false,
        'Admin frozen order list uses the shared query service');
    check(strpos($adminFrozen, '->getCount(') === false
        && strpos($adminFrozen, '$page->firstRow') === false,
        'Admin frozen order list executes neither a total count nor OFFSET pagination');
    check(strpos($adminFrozen, 'CursorCodec::INTEGER_TIME') !== false,
        'Admin frozen order list accepts a validated cursor token');
    $adminFrozenView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Order/frozenOrder.html'
    );
    check(strpos($adminFrozenView, '<{$page}>') === false
        && strpos($adminFrozenView, 'next_page_url') !== false,
        'Admin frozen order view uses cursor navigation');
    check(strpos($adminFrozenView, 'name="a" value="frozenOrder"') !== false,
        'Admin frozen order filters submit back to the frozen list');
    $setPaidStart = strpos($adminController, 'public function setOrderPaid()');
    $setPaidEnd = strpos($adminController, 'public function setnOrderPaid()', $setPaidStart);
    $setPaid = substr($adminController, $setPaidStart, $setPaidEnd - $setPaidStart);
    check(strpos($setPaid, 'findForAdmin($orderid)') !== false
        && strpos($setPaid, 'getTables()') === false,
        'Admin paid action locates an order by system id without scanning daily tables');
    $setFailedStart = $setPaidEnd;
    $setFailedEnd = strpos($adminController, 'public function setOrderPaidSend()', $setFailedStart);
    $setFailed = substr($adminController, $setFailedStart, $setFailedEnd - $setFailedStart);
    check(strpos($setFailed, 'OrderApplicationService') !== false
        && strpos($setFailed, 'transitionStatus($orderid, 0, 3)') !== false,
        'Admin failed action uses the shared compare-and-set write service');
    check(strpos($setFailed, 'getTables()') === false
        && strpos($setFailed, '->table($realTableName)') === false,
        'Admin failed action no longer scans or selects a physical daily table');
    $adminOrderView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Order/index.html'
    );
    check(strpos($adminOrderView, "['orderid'=>\$vo[pay_orderid]]") !== false,
        'Admin status actions submit the routable system order id');
    $freezeStart = strpos($adminController, 'public function doForzen()');
    $freezeEnd = strpos($adminController, 'public function frozenOrder()', $freezeStart);
    $freezeActions = substr($adminController, $freezeStart, $freezeEnd - $freezeStart);
    check(strpos($freezeActions, 'lockForBalanceChange(') !== false
        && strpos($freezeActions, 'transitionLockStatus(') !== false,
        'Admin freeze actions use repository locking and compare-and-set updates');
    check(strpos($freezeActions, 'getTables()') === false
        && strpos($freezeActions, '$realTableName') === false,
        'Admin freeze actions no longer scan or expose physical order tables');
    check(substr_count($freezeActions, 'M()->startTrans();') === 2
        && substr_count($freezeActions, 'M()->commit();') === 2,
        'Admin freeze and thaw keep balance and order changes in database transactions');
    $statisticsListStart = strpos($statisticsController, '$queryWhere = array();');
    $statisticsListEnd = strpos($statisticsController, '$amount = $rate = $realmoney = 0;', $statisticsListStart);
    $statisticsList = substr(
        $statisticsController,
        $statisticsListStart,
        $statisticsListEnd - $statisticsListStart
    );
    check(strpos($statisticsList, 'OrderQueryService') !== false,
        'Statistics detail list uses the shared query service');
    check(strpos($statisticsList, 'new Page(') === false
        && strpos($statisticsList, '$page->firstRow') === false,
        'Statistics detail list executes no count-based OFFSET pagination');
    check(strpos($statisticsController, "strtotime('-6 days')") !== false,
        'Statistics detail list defaults to seven natural days');
    $statisticsView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Statistics/index.html'
    );
    check(strpos($statisticsView, '<{$page}>') === false
        && strpos($statisticsView, 'next_page_url') !== false,
        'Statistics detail view uses cursor navigation');
    check(strpos($statisticsView, 'name="c" value="Statistics"') !== false,
        'Statistics filters submit back to the statistics controller');
    $orderAddStart = strpos($apiPayController, 'protected function orderadd(');
    $orderAddEnd = strpos($apiPayController, 'protected function EditMoney(', $orderAddStart);
    $orderAdd = substr($apiPayController, $orderAddStart, $orderAddEnd - $orderAddStart);
    check(strpos($orderAdd, 'OrderApplicationService') !== false
        && strpos($orderAdd, '->create($data)') !== false,
        'Central pay-in creation uses the shared application service');
    check(strpos($orderAdd, 'getRealTableName(') === false
        && strpos($orderAdd, '->table(') === false,
        'Central pay-in creation no longer selects a physical daily table');
    $payinGetOrderStart = strpos($apiPayController, 'protected function getOrder(');
    $payinGetOrderEnd = strpos($apiPayController, 'protected function getClientIp()', $payinGetOrderStart);
    $payinGetOrder = substr(
        $apiPayController,
        $payinGetOrderStart,
        $payinGetOrderEnd - $payinGetOrderStart
    );
    check(strpos($payinGetOrder, 'OrderQueryService') !== false
        && strpos($payinGetOrder, 'findForAdmin($orderid)') !== false,
        'Shared pay-in exact lookup uses the query service');
    check(strpos($payinGetOrder, 'getRealTableName(') === false
        && strpos($payinGetOrder, '->table(') === false,
        'Shared pay-in exact lookup does not select a physical table');
    $editMoneyStart = strpos($apiPayController, 'protected function EditMoney(');
    $editMoneyEnd = strpos($apiPayController, '//修改渠道跟账号风控状态', $editMoneyStart);
    $editMoney = substr($apiPayController, $editMoneyStart, $editMoneyEnd - $editMoneyStart);
    check(strpos($editMoney, '$this->getOrder($trans_id)') !== false
        && strpos($editMoney, "(string)\$order_info['pay_tongdao'] !== (string)\$pay_name") !== false,
        'Pay-in settlement reads by system order id and preserves channel matching');
    check(strpos($editMoney, 'transitionStatus(') !== false
        && strpos($editMoney, "['pay_successdate' => \$time]") !== false,
        'Pay-in settlement conditionally transitions status through the application service');
    check(strpos($editMoney, 'getRealTableName(') === false
        && strpos($editMoney, '->table(') === false,
        'Pay-in settlement no longer selects a physical order table');
    check(strpos($editMoney, 'M()->startTrans();') !== false
        && strpos($editMoney, 'M()->commit();') !== false
        && strpos($editMoney, 'M()->rollback();') !== false,
        'Pay-in settlement keeps order, balance, and ledger changes in one transaction');
    $payinRepairStart = strpos($apiPayController, 'public function bufa()');
    $payinRepairEnd = strpos($apiPayController, 'protected function showmessage(', $payinRepairStart);
    $payinRepair = substr(
        $apiPayController,
        $payinRepairStart,
        $payinRepairEnd - $payinRepairStart
    );
    check(substr_count($payinRepair, '$this->getOrder(') === 2
        && strpos($payinRepair, 'getRealTableName(') === false
        && strpos($payinRepair, '->table(') === false,
        'Pay-in repair and browser status checks use the shared exact lookup');
    check(strpos($apiPayController, 'protected function findOrderByMerchantOrderIdOnDate(') !== false
        && strpos($apiPayController, 'findForMerchantByMerchantOrderIdOnDate(') !== false,
        'Central pay-in API exposes a tenant-scoped dated lookup helper');
    $glhtOrderAddStart = strpos($glhtPayController, 'protected function orderadd(');
    $glhtOrderAddEnd = strpos($glhtPayController, 'protected function EditMoney(', $glhtOrderAddStart);
    $glhtOrderAdd = substr(
        $glhtPayController,
        $glhtOrderAddStart,
        $glhtOrderAddEnd - $glhtOrderAddStart
    );
    check(strpos($glhtOrderAdd, 'OrderApplicationService') !== false
        && strpos($glhtOrderAdd, '->create($data)') !== false
        && strpos($glhtOrderAdd, 'getRealTableName(') === false,
        'Glht central pay-in creation uses the shared application service');
    $glhtEditMoneyStart = strpos($glhtPayController, 'protected function EditMoney(');
    $glhtEditMoneyEnd = strpos(
        $glhtPayController,
        '//修改渠道跟账号风控状态',
        $glhtEditMoneyStart
    );
    $glhtEditMoney = substr(
        $glhtPayController,
        $glhtEditMoneyStart,
        $glhtEditMoneyEnd - $glhtEditMoneyStart
    );
    check(strpos($glhtEditMoney, '$this->getOrder($trans_id)') !== false
        && strpos($glhtEditMoney, 'transitionStatus(') !== false
        && strpos($glhtEditMoney, 'getRealTableName(') === false,
        'Glht pay-in settlement uses routed reads and conditional status writes');
    $glhtGetOrderStart = strpos($glhtPayController, 'protected function getOrder(');
    $glhtGetOrder = substr($glhtPayController, $glhtGetOrderStart);
    check(strpos($glhtGetOrder, 'OrderQueryService') !== false
        && strpos($glhtGetOrder, 'findForAdmin($orderid)') !== false
        && strpos($glhtGetOrder, 'getRealTableName(') === false,
        'Glht pay-in exact lookup uses the shared query service');
    $glhtRepairStart = strpos($glhtPayController, 'public function bufa()');
    $glhtRepairEnd = strpos($glhtPayController, 'protected function showmessage(', $glhtRepairStart);
    $glhtRepair = substr(
        $glhtPayController,
        $glhtRepairStart,
        $glhtRepairEnd - $glhtRepairStart
    );
    check(substr_count($glhtRepair, '$this->getOrder(') === 2
        && strpos($glhtRepair, 'getRealTableName(') === false
        && strpos($glhtRepair, '->table(') === false,
        'Glht pay-in repair and browser status checks use routed exact reads');
    foreach (array(
        'api' => $apiPayController,
        'glht' => $glhtPayController,
    ) as $payApp => $payController) {
        $monitorStart = strpos($payController, 'public function jiankong(');
        $monitorEnd = strpos($payController, 'protected function MoenyChange(', $monitorStart);
        $monitor = substr($payController, $monitorStart, $monitorEnd - $monitorStart);
        check(strpos($monitor, 'findForAdmin($orderid)') !== false
            && strpos($monitor, 'recordReissueAttempt(') !== false,
            'Pay-in monitor uses routed reads and conditional reissue attempts: ' . $payApp);
        check(strpos($monitor, 'do {') === false
            && strpos($monitor, 'getRealTableName(') === false
            && strpos($monitor, '->table(') === false,
            'Pay-in monitor performs one bounded operation without physical routing: ' . $payApp);
    }
    $payinTradeController = file_get_contents(
        __DIR__ . '/../api/Application/Pay/Controller/TradeController.class.php'
    );
    check(substr_count($payinTradeController, 'findOrderByMerchantOrderIdOnDate(') === 2
        && strpos($payinTradeController, 'getRealTableName(') === false
        && strpos($payinTradeController, '->table(') === false,
        'Merchant pay-in query uses the dated shared lookup with its next-day fallback');
    foreach (array(
        'api/Application/Pay/Controller/HxPayGcashController.class.php',
        'api/Application/Pay/Controller/HxPayMayaController.class.php',
        'api/Application/Pay/Controller/V8PayMayaController.class.php',
    ) as $specialPayinPath) {
        $specialPayinController = file_get_contents(__DIR__ . '/../' . $specialPayinPath);
        check(strpos($specialPayinController, '$this->getOrder($orderid)') !== false
            && strpos($specialPayinController, 'getRealTableName(') === false
            && strpos($specialPayinController, '->table(') === false,
            'Special pay-in callback uses the shared exact lookup: ' . $specialPayinPath);
    }
    foreach (array(
        'api/Application/Pay/Controller/HxPayGcashController.class.php',
        'api/Application/Pay/Controller/HxPayMayaController.class.php',
    ) as $hxPayCallbackPath) {
        $hxPayController = file_get_contents(__DIR__ . '/../' . $hxPayCallbackPath);
        $hxPayCallbackStart = strpos($hxPayController, 'public function callbackurl()');
        $hxPayCallbackEnd = strpos(
            $hxPayController,
            'public function notifyurl()',
            $hxPayCallbackStart
        );
        $hxPayCallback = substr(
            $hxPayController,
            $hxPayCallbackStart,
            $hxPayCallbackEnd - $hxPayCallbackStart
        );
        check(strpos($hxPayCallback, '$this->getOrder($outTradeNo)') !== false
            && strpos($hxPayCallback, "M('Order')") === false
            && strpos($hxPayCallback, '->where(') === false,
            'HxPay browser callback uses the shared exact lookup: ' . $hxPayCallbackPath);
    }
    foreach (array(
        'api/Application/Pay/Controller/PakEasypaisaGreyLinesController.class.php',
        'api/Application/Pay/Controller/PakJazzcashGreyLinesController.class.php',
    ) as $greyLinesQueryPath) {
        $greyLinesQueryController = file_get_contents(__DIR__ . '/../' . $greyLinesQueryPath);
        $greyLinesQueryStart = strpos($greyLinesQueryController, 'public function queryOrder($orderid)');
        $greyLinesQueryEnd = strpos(
            $greyLinesQueryController,
            'public function ',
            $greyLinesQueryStart + 25
        );
        $greyLinesQuery = substr(
            $greyLinesQueryController,
            $greyLinesQueryStart,
            $greyLinesQueryEnd - $greyLinesQueryStart
        );
        check(strpos($greyLinesQuery, '$this->getOrder($orderid)') !== false
            && strpos($greyLinesQuery, "D('Order')") === false
            && strpos($greyLinesQuery, 'getRealTableName(') === false
            && strpos($greyLinesQuery, '->table(') === false,
            'GreyLines pay-in query uses the shared exact lookup: ' . $greyLinesQueryPath);
    }
    foreach (array(
        'glht/Application/User/Controller/OrderController.class.php',
        'user/Application/User/Controller/OrderController.class.php',
    ) as $merchantOrderDetailPath) {
        $merchantOrderDetailController = file_get_contents(
            __DIR__ . '/../' . $merchantOrderDetailPath
        );
        $merchantOrderDetailStart = strpos($merchantOrderDetailController, 'public function show()');
        $merchantOrderDetailEnd = strpos(
            $merchantOrderDetailController,
            'public function ',
            $merchantOrderDetailStart + 20
        );
        if ($merchantOrderDetailEnd === false) {
            $merchantOrderDetailEnd = strlen($merchantOrderDetailController);
        }
        $merchantOrderDetail = substr(
            $merchantOrderDetailController,
            $merchantOrderDetailStart,
            $merchantOrderDetailEnd - $merchantOrderDetailStart
        );
        check(strpos(
            $merchantOrderDetail,
            "findForMerchant(\$orderid, 10000 + \$this->fans['uid'])"
        ) !== false
            && strpos($merchantOrderDetail, 'getRealTableName(') === false
            && strpos($merchantOrderDetail, '->table(') === false,
            'Merchant order detail uses the tenant-scoped shared exact lookup: '
                . $merchantOrderDetailPath);
    }
    foreach (array(
        'glht/Application/User/Controller/AgentController.class.php',
        'user/Application/User/Controller/AgentController.class.php',
    ) as $agentOrderDetailPath) {
        $agentOrderDetailController = file_get_contents(__DIR__ . '/../' . $agentOrderDetailPath);
        $agentOrderDetailStart = strpos($agentOrderDetailController, 'public function show()');
        $agentOrderDetailEnd = strpos(
            $agentOrderDetailController,
            'public function ',
            $agentOrderDetailStart + 20
        );
        $agentOrderDetail = substr(
            $agentOrderDetailController,
            $agentOrderDetailStart,
            $agentOrderDetailEnd - $agentOrderDetailStart
        );
        check(strpos($agentOrderDetail, 'findForAdmin($orderid)') !== false
            && strpos($agentOrderDetail, "'parentid' => \$this->fans['uid']") !== false
            && strpos($agentOrderDetail, 'getRealTableName(') === false
            && strpos($agentOrderDetail, '->table(') === false,
            'Agent order detail uses shared routing and verifies the direct child tenant: '
                . $agentOrderDetailPath);
        $agentSetPaidStart = strpos($agentOrderDetailController, 'public function setOrderPaid()');
        $agentSetPaidEnd = strpos(
            $agentOrderDetailController,
            'public function setOrderPaidSend()',
            $agentSetPaidStart
        );
        $agentSetPaid = substr(
            $agentOrderDetailController,
            $agentSetPaidStart,
            $agentSetPaidEnd - $agentSetPaidStart
        );
        $agentApplication = substr($agentOrderDetailPath, 0, strpos($agentOrderDetailPath, '/'));
        $agentSetPaidView = file_get_contents(
            __DIR__ . '/../' . $agentApplication
                . '/Application/User/View/New/Agent/setOrderPaid.html'
        );
        check(substr_count($agentSetPaid, 'findForAdmin($orderid)') === 2
            && substr_count($agentSetPaid, "'parentid' => \$this->fans['uid']") === 2
            && strpos($agentSetPaid, "M('Order')") === false
            && strpos($agentSetPaid, "\$order['pay_status']") !== false
            && strpos($agentSetPaidView, 'value="<{$order.pay_orderid}>"') !== false,
            'Agent manual pay-in completion routes and authorizes by system order id: '
                . $agentOrderDetailPath);
        $agentChildOrdersStart = strpos($agentOrderDetailController, 'public function childord()');
        $agentChildOrdersEnd = strpos(
            $agentOrderDetailController,
            'public function order()',
            $agentChildOrdersStart
        );
        $agentChildOrders = substr(
            $agentOrderDetailController,
            $agentChildOrdersStart,
            $agentChildOrdersEnd - $agentChildOrdersStart
        );
        $agentChildOrdersView = file_get_contents(
            __DIR__ . '/../' . $agentApplication . '/Application/User/View/Agent/childord.html'
        );
        check(strpos($agentChildOrders, 'searchForMerchant($criteria, $userid, $cursor, $rows)')
            !== false
            && strpos($agentChildOrders, "(int) \$memberid !== \$userid") !== false
            && strpos($agentChildOrders, '$Page->firstRow') === false
            && strpos($agentChildOrders, "join('LEFT JOIN __MEMBER__") === false,
            'Agent child order list injects the authorized child merchant and uses cursor routing: '
                . $agentOrderDetailPath);
        check(strpos($agentChildOrdersView, '<{$page}>') === false
            && strpos($agentChildOrdersView, 'next_page_url') !== false,
            'Agent child order view uses cursor navigation: ' . $agentOrderDetailPath);
        $agentOrdersStart = strpos($agentOrderDetailController, 'public function order()');
        $agentOrdersEnd = strpos(
            $agentOrderDetailController,
            'public function exportorder()',
            $agentOrdersStart
        );
        $agentOrders = substr(
            $agentOrderDetailController,
            $agentOrdersStart,
            $agentOrdersEnd - $agentOrdersStart
        );
        $agentOrdersView = file_get_contents(
            __DIR__ . '/../' . $agentApplication . '/Application/User/View/Agent/order.html'
        );
        check(strpos(
            $agentOrders,
            'searchForMerchants($criteria, $authorizedMerchantIds, $cursor, $rows)'
        ) !== false
            && strpos($agentOrders, '$Page->firstRow') === false
            && strpos($agentOrders, "\$where['pay_memberid'] = 1") === false,
            'Agent merchant-group order list injects the authorized merchant set: '
                . $agentOrderDetailPath);
        check(strpos($agentOrdersView, '<{$page}>') === false
            && strpos($agentOrdersView, 'next_page_url') !== false
            && strpos($agentOrdersView, "['oid'=>\$vo[pay_orderid]]") !== false
            && strpos($agentOrdersView, 'value="1000"') === false,
            'Agent merchant-group order view uses cursor navigation and system order ids: '
                . $agentOrderDetailPath);
    }
    foreach (array('api', 'open', 'glht', 'user') as $orderTypeApplication) {
        $commonFunctionPath = $orderTypeApplication . '/Application/Common/Common/function.php';
        $commonFunctions = file_get_contents(__DIR__ . '/../' . $commonFunctionPath);
        $orderTypeStart = strpos($commonFunctions, 'function huoquddlx($transid)');
        $orderTypeEnd = strpos($commonFunctions, 'function ', $orderTypeStart + 30);
        $orderTypeFunction = substr(
            $commonFunctions,
            $orderTypeStart,
            $orderTypeEnd - $orderTypeStart
        );
        check(strpos($orderTypeFunction, 'LegacyDailyOrderRepository') !== false
            && strpos($orderTypeFunction, 'findForAdmin($transid)') !== false
            && strpos($orderTypeFunction, 'getRealTableName(') === false
            && strpos($orderTypeFunction, '->table(') === false
            && strpos($orderTypeFunction, 'M("Order")') === false,
            'Money-change order type lookup uses shared exact routing: ' . $commonFunctionPath);
    }
    foreach (array('api', 'open', 'glht', 'user') as $payModelApplication) {
        $payModelPath = $payModelApplication . '/Application/Common/Model/PayModel.class.php';
        $payModelSource = file_get_contents(__DIR__ . '/../' . $payModelPath);
        $completeOrderStart = strpos($payModelSource, 'public function completeOrder(');
        $completeOrderEnd = strpos($payModelSource, 'protected function saveOfflineStatus(', $completeOrderStart);
        $completeOrder = substr(
            $payModelSource,
            $completeOrderStart,
            $completeOrderEnd - $completeOrderStart
        );
        $completeOrderTransaction = strpos($completeOrder, 'M()->startTrans()');
        $completeOrderTransition = strpos(
            $completeOrder,
            '$orderApplicationService->transitionStatus('
        );
        $completeOrderCommit = strpos($completeOrder, 'M()->commit()');
        check(strpos($completeOrder, 'OrderQueryService') !== false
            && strpos($completeOrder, 'findForAdmin($trans_id)') !== false
            && $completeOrderTransaction !== false
            && $completeOrderTransition > $completeOrderTransaction
            && $completeOrderCommit > $completeOrderTransition
            && strpos($completeOrder, 'getRealTableName(') === false
            && strpos($completeOrder, '->table(') === false
            && strpos($payModelSource, 'public function jiankong(') === false,
            'Manual pay-in completion uses shared exact read and status transition in its balance transaction: '
                . $payModelPath);
    }
    foreach (array('api', 'glht') as $payCommonApplication) {
        $payCommonPath = $payCommonApplication . '/Application/Pay/Common/function.php';
        $payCommonFunctions = file_get_contents(__DIR__ . '/../' . $payCommonPath);
        check(strpos($payCommonFunctions, 'function getKey($orderid)') === false,
            'Unused direct order-key helper remains removed: ' . $payCommonPath);
    }
    foreach (array(
        'api/Application/Pay/Controller/BDbKashACEPayController.class.php',
        'api/Application/Pay/Controller/BDbKashCBPayController.class.php',
        'api/Application/Pay/Controller/BDNagadACEPayController.class.php',
        'api/Application/Pay/Controller/BDNagadCBPayController.class.php',
        'api/Application/Pay/Controller/FlowPayPakEPController.class.php',
        'api/Application/Pay/Controller/FlowPayPakJZController.class.php',
        'api/Application/Pay/Controller/Gcash196Pay2Controller.class.php',
        'api/Application/Pay/Controller/Gcash196PayController.class.php',
        'api/Application/Pay/Controller/Gcash982PayController.class.php',
        'api/Application/Pay/Controller/GcashAliPayController.class.php',
        'api/Application/Pay/Controller/GcashBePayController.class.php',
        'api/Application/Pay/Controller/GcashEWPayController.class.php',
        'api/Application/Pay/Controller/GcashFiliPayController.class.php',
        'api/Application/Pay/Controller/GcashHiPay222Controller.class.php',
        'api/Application/Pay/Controller/GcashHiPayController.class.php',
        'api/Application/Pay/Controller/GcashScan982PayController.class.php',
        'api/Application/Pay/Controller/GcashScanAliPayController.class.php',
        'api/Application/Pay/Controller/GcashScanCBPayController.class.php',
        'api/Application/Pay/Controller/GcashScanFiliPayController.class.php',
        'api/Application/Pay/Controller/GcashScanPayController.class.php',
        'api/Application/Pay/Controller/GcashScanWMPayController.class.php',
        'api/Application/Pay/Controller/GcashTelepay2Controller.class.php',
        'api/Application/Pay/Controller/GcashTelepayController.class.php',
        'api/Application/Pay/Controller/GcashTigerPay2Controller.class.php',
        'api/Application/Pay/Controller/GcashTigerPayController.class.php',
        'api/Application/Pay/Controller/GcashWMPayController.class.php',
        'api/Application/Pay/Controller/H88PayGcash222Controller.class.php',
        'api/Application/Pay/Controller/H88PayGcashController.class.php',
        'api/Application/Pay/Controller/H88PayMaya222Controller.class.php',
        'api/Application/Pay/Controller/InPayPakEPController.class.php',
        'api/Application/Pay/Controller/InPayPakJZController.class.php',
        'api/Application/Pay/Controller/InrNewNinePayController.class.php',
        'api/Application/Pay/Controller/InrUPINinePayController.class.php',
        'api/Application/Pay/Controller/InrUPISKPayController.class.php',
        'api/Application/Pay/Controller/InrWake3TPayController.class.php',
        'api/Application/Pay/Controller/InrWakeMasterPayController.class.php',
        'api/Application/Pay/Controller/InrWakeNinePayController.class.php',
        'api/Application/Pay/Controller/InrWakeSKPayController.class.php',
        'api/Application/Pay/Controller/InrWakeTigerPayController.class.php',
        'api/Application/Pay/Controller/InrWapMasterPayController.class.php',
        'api/Application/Pay/Controller/InrWapNinePayController.class.php',
        'api/Application/Pay/Controller/InrWapSKPayController.class.php',
        'api/Application/Pay/Controller/InrWapTigerPayController.class.php',
        'api/Application/Pay/Controller/Maya196PayController.class.php',
        'api/Application/Pay/Controller/Maya982PayController.class.php',
        'api/Application/Pay/Controller/MayaAliPayController.class.php',
        'api/Application/Pay/Controller/MayaFiliPayController.class.php',
        'api/Application/Pay/Controller/MayaMyPayController.class.php',
        'api/Application/Pay/Controller/MayaWMPayController.class.php',
        'api/Application/Pay/Controller/Pak2TigerPayController.class.php',
        'api/Application/Pay/Controller/PakEasypaisaH88PayController.class.php',
        'api/Application/Pay/Controller/PakEasypaisaPkPayController.class.php',
        'api/Application/Pay/Controller/PakJazzcashH88PayController.class.php',
        'api/Application/Pay/Controller/PakJazzcashPkPayController.class.php',
        'api/Application/Pay/Controller/PakTigerPayController.class.php',
        'api/Application/Pay/Controller/QQVNBankScanController.class.php',
        'api/Application/Pay/Controller/QQVNBankToCardController.class.php',
        'api/Application/Pay/Controller/QQVNBankWapController.class.php',
        'api/Application/Pay/Controller/U88PayGcashController.class.php',
        'api/Application/Pay/Controller/UPISKPayController.class.php',
        'api/Application/Pay/Controller/VN196PayController.class.php',
        'api/Application/Pay/Controller/Vn8VNBankScanController.class.php',
        'api/Application/Pay/Controller/Vn8VNBanktoCardController.class.php',
        'api/Application/Pay/Controller/Vn8VNBankWapController.class.php',
        'api/Application/Pay/Controller/Vn8VNMomoController.class.php',
        'api/Application/Pay/Controller/VnSPayBankScanController.class.php',
        'api/Application/Pay/Controller/WinPayCeShiController.class.php',
        'api/Application/Pay/Controller/WinPayController.class.php',
        'api/Application/Pay/Controller/WinPayMayaController.class.php',
        'api/Application/Pay/Controller/WinPayMxnController.class.php',
        'api/Application/Pay/Controller/WinPayPakController.class.php',
        'api/Application/Pay/Controller/WinPayScanController.class.php',
        'api/Application/Pay/Controller/World2VNBankScanController.class.php',
        'api/Application/Pay/Controller/WorldVNBankScanController.class.php',
        'api/Application/Pay/Controller/WorldVNMomoController.class.php',
        'api/Application/Pay/Controller/WorldVNVtpayController.class.php',
        'api/Application/Pay/Controller/WorldVNZaloController.class.php',
    ) as $payinCallbackPath) {
        $payinCallbackController = file_get_contents(__DIR__ . '/../' . $payinCallbackPath);
        $payinNotifyStart = strpos($payinCallbackController, 'public function notifyurl()');
        $payinNotifyEnd = strpos($payinCallbackController, 'public function ', $payinNotifyStart + 25);
        if ($payinNotifyEnd === false) {
            $payinNotifyEnd = strlen($payinCallbackController);
        }
        $payinNotify = substr(
            $payinCallbackController,
            $payinNotifyStart,
            $payinNotifyEnd - $payinNotifyStart
        );
        check(strpos($payinNotify, '$this->getOrder($orderid)') !== false
            && strpos($payinNotify, 'getRealTableName(') === false
            && strpos($payinNotify, '->table(') === false,
            'Pay-in callback uses the shared exact lookup: ' . $payinCallbackPath);
    }
    $payoutCreationControllers = array(
        $apiPayoutController,
        $apiPayout2Controller,
        file_get_contents(__DIR__ . '/../open/Application/Payment/Controller/CreateDFController.class.php'),
        file_get_contents(__DIR__ . '/../open/Application/Payment/Controller/CreateDF2Controller.class.php'),
        file_get_contents(__DIR__ . '/../glht/Application/Payment/Controller/CreateDFController.class.php'),
        file_get_contents(__DIR__ . '/../glht/Application/Payment/Controller/CreateDF2Controller.class.php'),
    );
    foreach ($payoutCreationControllers as $payoutCreationController) {
        $payoutCreateStart = strpos($payoutCreationController, 'protected function doNext()');
        $payoutCreateEnd = strpos($payoutCreationController, 'protected function getOrderId()', $payoutCreateStart);
        $payoutCreate = substr(
            $payoutCreationController,
            $payoutCreateStart,
            $payoutCreateEnd - $payoutCreateStart
        );
        check(strpos($payoutCreate, 'PayoutApplicationService') !== false
            && strpos($payoutCreate, '->create($wttkData)') !== false,
            'Central payout creation uses the shared application service');
        check(strpos($payoutCreate, '$table = $Wttklist->getRealTableName') === false
            && strpos($payoutCreate, '$res2 = $Wttklist->table(') === false,
            'Central payout creation no longer selects a physical payout table');
        check(strpos($payoutCreate, 'M()->startTrans();') !== false
            && strpos($payoutCreate, 'M()->commit();') !== false,
            'Central payout creation keeps balance, ledger, and payout in one transaction');
    }
    foreach (array(
        'open/Application/Payment/Controller/CreateDFController.class.php',
        'open/Application/Payment/Controller/CreateDF2Controller.class.php',
    ) as $openPayoutCreatePath) {
        $openPayoutCreateController = file_get_contents(__DIR__ . '/../' . $openPayoutCreatePath);
        $openPayoutDoNextStart = strpos($openPayoutCreateController, 'protected function doNext()');
        $openPayoutDoNextEnd = strpos(
            $openPayoutCreateController,
            'protected function getOrderId()',
            $openPayoutDoNextStart
        );
        $openPayoutDoNext = substr(
            $openPayoutCreateController,
            $openPayoutDoNextStart,
            $openPayoutDoNextEnd - $openPayoutDoNextStart
        );
        $openPayoutStatusStart = strpos(
            $openPayoutCreateController,
            'protected function changeStatus('
        );
        $openPayoutStatusEnd = strpos(
            $openPayoutCreateController,
            'protected function redis_connect(',
            $openPayoutStatusStart
        );
        $openPayoutStatus = substr(
            $openPayoutCreateController,
            $openPayoutStatusStart,
            $openPayoutStatusEnd - $openPayoutStatusStart
        );
        check(strpos($openPayoutDoNext, '->acquireSubmissionLock($orderid)') !== false
            && strpos($openPayoutDoNext, '->finishSubmissionAttempt($orderid, false)') !== false
            && strpos($openPayoutDoNext, '->finishSubmissionAttempt($orderid, true)') !== false
            && strpos($openPayoutDoNext, '->releaseSubmissionLock($orderid)') !== false
            && strpos($openPayoutDoNext, "\$this->changeStatus(\$id, \$result['status'], \$data, '', \$orderid)") !== false
            && strpos($openPayoutDoNext, '$Wttklist->table($table)') === false,
            'Open payout creation uses the shared submission lifecycle: ' . $openPayoutCreatePath);
        check(strpos($openPayoutStatus, 'findForAdmin($orderId)') !== false
            && strpos($openPayoutStatus, 'transitionStatusFromAllowed(') !== false
            && strpos($openPayoutStatus, "'orderid' => \$orderId") !== false
            && strpos($openPayoutStatus, '->table(') === false,
            'Open payout creation routes local status changes by system order id: '
                . $openPayoutCreatePath);
    }
    foreach (array(
        'api/Application/Payment/Controller/TradeController.class.php',
        'glht/Application/Payment/Controller/TradeController.class.php',
        'open/Application/Payment/Controller/TradeController.class.php',
    ) as $tradePath) {
        $tradeController = file_get_contents(__DIR__ . '/../' . $tradePath);
        check(strpos($tradeController, 'findPayoutByMerchantOrderIdOnDate(') !== false,
            'Merchant payout query uses the dated shared lookup: ' . $tradePath);
        check(strpos($tradeController, 'getRealTableName(') === false
            && strpos($tradeController, '->table(') === false,
            'Merchant payout query does not select a physical table: ' . $tradePath);
    }
    foreach (array(
        $apiPayoutController,
        file_get_contents(__DIR__ . '/../open/Application/Payment/Controller/CreateDFController.class.php'),
        file_get_contents(__DIR__ . '/../glht/Application/Payment/Controller/CreateDFController.class.php'),
    ) as $payoutApiController) {
        check(strpos($payoutApiController, 'protected function findPayoutByMerchantOrderIdOnDate(') !== false
            && strpos($payoutApiController, 'findForUserByMerchantOrderIdOnDate(') !== false,
            'Central payout API exposes a tenant-scoped dated lookup helper');
    }
    $userDfpayAddStart = strpos($userDfpayController, 'public function add()');
    $userDfpayAddEnd = strpos($userDfpayController, 'public function query()', $userDfpayAddStart);
    $userDfpayAdd = substr(
        $userDfpayController,
        $userDfpayAddStart,
        $userDfpayAddEnd - $userDfpayAddStart
    );
    check(strpos($userDfpayAdd, 'PayoutApplicationService') !== false
        && strpos($userDfpayAdd, '->create($wttkData)') !== false,
        'Standalone payout API creates orders through the shared application service');
    check(strpos($userDfpayAdd, '$res2 = $Wttklist->table($table)->add($wttkData)') === false,
        'Standalone payout API no longer creates orders through a physical table');
    check(strpos($userDfpayAdd, '$Wttklist->getRealTableName(') === false,
        'Standalone payout API does not compute an unused physical table name');
    check(strpos($userDfpayAdd, 'M()->startTrans();') !== false
        && strpos($userDfpayAdd, 'M()->commit();') !== false,
        'Standalone payout API keeps its balance and order creation transaction');
    $userDfpayQueryStart = strpos($userDfpayController, 'public function query()');
    $userDfpayQueryEnd = strpos($userDfpayController, 'public function balance()', $userDfpayQueryStart);
    $userDfpayQuery = substr(
        $userDfpayController,
        $userDfpayQueryStart,
        $userDfpayQueryEnd - $userDfpayQueryStart
    );
    check(strpos($userDfpayQuery, 'findForUserByMerchantOrderIdOnDate(') !== false
        && strpos($userDfpayQuery, '$user_id') !== false,
        'Standalone payout query uses a tenant-scoped dated lookup');
    check(strpos($userDfpayQuery, 'getOrderByDateRange(') === false
        && strpos($userDfpayQuery, 'getRealTableName(') === false
        && strpos($userDfpayQuery, '->table(') === false,
        'Standalone payout query does not scan or select physical tables');
    check(strpos($userController, "\$where['pay_memberid'] = 10000 + \$this->fans['uid'];") !== false,
        'User controller retains merchant isolation assignment');
    check(strpos($userController, 'findByOrderId($orderid') !== false,
        'User list uses single-table lookup');
    $userListStart = strpos($userController, '$size = 15;');
    $userListEnd = strpos($userController, '//统计今日交易数据', $userListStart);
    $userListQuery = substr($userController, $userListStart, $userListEnd - $userListStart);
    check(strpos($userListQuery, 'searchForMerchant(') !== false,
        'Merchant order list injects the authenticated merchant through the query service');
    check(strpos($userListQuery, 'searchForAdmin(') !== false,
        'Channel-agent order list retains its authenticated channel scope');
    check(strpos($userListQuery, 'CursorCodec::INTEGER_TIME') !== false,
        'Merchant order list accepts a validated integer cursor');
    check(strpos($userListQuery, '->getCount(') === false
        && strpos($userListQuery, '$page->firstRow') === false,
        'Merchant order list executes neither a total count nor OFFSET pagination');
    check(strpos($userListQuery, "findByOrderId(\$orderid, '*'") === false,
        'Merchant order list no longer selects every column');
    $merchantOrderView = file_get_contents(
        __DIR__ . '/../glht/Application/User/View/Order/index.html'
    );
    check(strpos($merchantOrderView, '<{$page}>') === false
        && strpos($merchantOrderView, 'next_page_url') !== false,
        'Merchant order view uses cursor navigation');
    check(strpos($merchantOrderView, '1000条') === false,
        'Merchant order view enforces the 100-row maximum');
    check(strpos($adminWithdrawalController, 'findByOrderId($orderid') !== false,
        'Admin withdrawal list uses single-table lookup');
    check(strpos($glhtCommonFunctions, 'lockForStatusChange($systemOrderId, array(0, 1))') !== false
        && strpos($glhtCommonFunctions, 'transitionStatusFromAllowed(') !== false,
        'Admin payout refund locks and updates the routed order through the application service');
    check(substr_count($adminWithdrawalController, "'orderid' => \$withdraw['orderid']") >= 2
        && strpos($adminWithdrawalController, "'orderid' => \$orderid") !== false,
        'Admin single and batch refund calls pass the routable system order id');
    $editStatusStart = strpos($adminWithdrawalController, 'public function editwtStatus()');
    $editStatusEnd = strpos($adminWithdrawalController, 'public function refund()', $editStatusStart);
    $editStatus = substr(
        $adminWithdrawalController,
        $editStatusStart,
        $editStatusEnd - $editStatusStart
    );
    check(strpos($editStatus, 'findForAdmin($orderid)') !== false
        && strpos($editStatus, 'transitionStatusFromAllowed(') !== false,
        'Admin manual payout status changes use routed exact reads and conditional writes');
    check(strpos($editStatus, 'getTables()') === false
        && strpos($editStatus, '->table(') === false,
        'Admin manual payout status changes do not scan or select physical tables');
    $editStatusView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Withdrawal/editwtStatus.html'
    );
    check(strpos($editStatusView, 'name="orderid"') !== false,
        'Admin manual payout form preserves the system order id');
    $refundStart = strpos($adminWithdrawalController, 'public function refund()');
    $refundEnd = strpos($adminWithdrawalController, 'public function notifyAllOrder()', $refundStart);
    $refund = substr($adminWithdrawalController, $refundStart, $refundEnd - $refundStart);
    check(strpos($refund, 'findForAdmin($orderid)') !== false
        && strpos($refund, 'lockForStatusChange($orderid, array(2, 3))') !== false,
        'Admin payout reversal rechecks and locks the routed successful order');
    check(strpos($refund, 'transitionStatusFromAllowed(') !== false
        && strpos($refund, '$Wttklistmodel') === false
        && strpos($refund, '$WttklistTableName') === false,
        'Admin payout reversal conditionally updates through the application service');
    $notifyAllStart = strpos($adminWithdrawalController, 'public function notifyAllOrder()');
    $notifyAllEnd = strpos($adminWithdrawalController, 'public function submitDf()', $notifyAllStart);
    $notifyAll = substr(
        $adminWithdrawalController,
        $notifyAllStart,
        $notifyAllEnd - $notifyAllStart
    );
    check(strpos($notifyAll, 'findForAdmin($orderid)') !== false
        && strpos($notifyAll, 'getTables()') === false
        && strpos($notifyAll, '->table(') === false,
        'Admin batch notification resolves selected system order ids without partition scans');
    $refundAllStart = strpos($adminWithdrawalController, 'public function refundAll()');
    $refundAllEnd = strpos($adminWithdrawalController, 'public function exportpayment()', $refundAllStart);
    $refundAll = substr(
        $adminWithdrawalController,
        $refundAllStart,
        $refundAllEnd - $refundAllStart
    );
    check(strpos($refundAll, 'findForAdmin($orderid)') !== false
        && strpos($refundAll, "'orderid' => \$orderid") !== false,
        'Admin batch rejection resolves each selected system order id exactly');
    check(strpos($refundAll, 'getTables()') === false
        && strpos($refundAll, '->table(') === false,
        'Admin batch rejection does not scan or select physical tables');
    $adminPayoutViewSource = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Withdrawal/payment.html'
    );
    check(strpos($adminPayoutViewSource, 'data-orderid="<{$vo.orderid}>"') !== false
        && strpos($adminPayoutViewSource, "_this.data('orderid')") !== false,
        'Admin batch rejection sends system order ids from selected rows');
    foreach (array(
        array($apiCommonFunctions, $apiAutodfController),
        array($openCommonFunctions, $openAutodfController),
        array($glhtCommonFunctions, $glhtAutodfController),
    ) as $refundPair) {
        check(strpos($refundPair[0], 'lockForStatusChange($systemOrderId, array(0, 1))') !== false
            && strpos($refundPair[0], 'transitionStatusFromAllowed(') !== false,
            'Automated payout refund uses the routed application service');
        check(strpos($refundPair[1], "'orderid' => \$orderId") !== false
            && substr_count($refundPair[1], ", \$v['orderid']);") >= 2,
            'Automated payout handlers carry the system order id into refund processing');
        $handleStart = strpos($refundPair[1], 'protected function handle($id, $status = 1');
        $handleEnd = strpos($refundPair[1], '//记录日志', $handleStart);
        $activeHandle = substr($refundPair[1], $handleStart, $handleEnd - $handleStart);
        check(strpos($activeHandle, 'findForAdmin($orderId)') !== false
            && strpos($activeHandle, 'transitionStatusFromAllowed(') !== false,
            'Automated payout success states use routed strong reads and conditional writes');
        check(strpos($activeHandle, 'Automatic_Notify($orderId)') !== false
            && strpos($activeHandle, "M('Wttklist')->where(['id' => \$id])->getField('memo')") === false,
            'Automated payout notifications and reads use the system order id');
    }
    check(strpos($userCommonFunctions, 'lockForStatusChange($systemOrderId, array(0, 1))') !== false
        && strpos($userCommonFunctions, 'transitionStatusFromAllowed(') !== false,
        'User payout refund uses the routed application service');
    check(strpos($glhtCommonFunctions, 'function edit_payment(') === false
        && strpos($userCommonFunctions, 'function edit_payment(') === false,
        'Inactive default-table payout status helpers are removed');
    foreach (array(
        $apiCommonFunctions,
        $openCommonFunctions,
        $glhtCommonFunctions,
        $userCommonFunctions,
    ) as $refundFunctions) {
        $rejectStart = strpos($refundFunctions, 'function Reject(');
        $rejectEnd = strpos($refundFunctions, 'function Automatic_Notify', $rejectStart);
        $rejectFunction = substr($refundFunctions, $rejectStart, $rejectEnd - $rejectStart);
        check(strpos($rejectFunction, "if (\$systemOrderId !== '')") !== false
            && strpos($rejectFunction, '$Wttklist->getTables()') === false
            && strpos($rejectFunction, '$Wttklist->table(') === false
            && strpos($rejectFunction, 'transitionStatusFromAllowed(') !== false,
            'Payout refund requires a system order id and never scans payout partitions');
    }
    check(strpos($userPaymentController, "'orderid' => \$Wttklist['orderid']") !== false
        && strpos($userPaymentController, '], $return, $tableName);') !== false,
        'User payment handler passes routing and callback context into refund processing');
    check(strpos($userDfpayController, "'orderid' => \$orderId") !== false
        && substr_count($userDfpayController, ', $table, $orderid);') >= 2,
        'Standalone payout handler carries its new system order id into refund processing');
    $userHandleStart = strpos($userPaymentController, 'protected function handle(');
    $userHandleEnd = strpos($userPaymentController, 'protected function redis_connect()', $userHandleStart);
    $userHandle = substr($userPaymentController, $userHandleStart, $userHandleEnd - $userHandleStart);
    check(strpos($userHandle, 'findForAdmin($orderId)') !== false
        && strpos($userHandle, 'transitionStatusFromAllowed(') !== false
        && strpos($userHandle, 'getTables()') === false,
        'Inherited user payout handler uses routed exact reads and conditional writes');
    check(substr_count($userPaymentIndexController, ", '', \$orderId);") >= 2
        && strpos($userPaymentIndexController, ", '', \$v['orderid']);") !== false,
        'User payout task carries the system order id into its inherited handler');
    $userDfpayHandleStart = strpos($userDfpayController, 'protected function handle(');
    $userDfpayHandle = substr($userDfpayController, $userDfpayHandleStart);
    check(strpos($userDfpayHandle, 'findForAdmin($orderId)') !== false
        && strpos($userDfpayHandle, 'transitionStatusFromAllowed(') !== false,
        'Standalone payout status handling uses routed exact reads and conditional writes');
    check(strpos($userDfpayHandle, 'Automatic_Notify($id, $table)') !== false,
        'Standalone payout notification keeps the legacy callback locator');
    foreach ($paymentBaseControllers as $paymentBaseIndex => $paymentBaseController) {
        $selectOrderStart = strpos($paymentBaseController, 'protected function selectOrder(');
        $selectOrderEnd = strpos($paymentBaseController, 'protected function checkMoney(', $selectOrderStart);
        $selectOrder = substr(
            $paymentBaseController,
            $selectOrderStart,
            $selectOrderEnd - $selectOrderStart
        );
        check(strpos($selectOrder, 'findForAdmin($orderId)') !== false
            && strpos($selectOrder, 'getTables()') === false
            && strpos($selectOrder, '->table(') === false,
            'Shared payout exact lookup helper routes by system order id');
        if ($paymentBaseIndex < 3) {
            check(strpos($paymentBaseController, 'changeStatusBySystemOrderId(') !== false
                && strpos($paymentBaseController, 'transitionStatusFromAllowed(') !== false,
                'Shared payout callback handler provides routed conditional state changes');
            $changeStatusStart = strpos($paymentBaseController, 'function changeStatus(');
            $changeStatusEnd = strpos(
                $paymentBaseController,
                'protected function changeStatusBySystemOrderId(',
                $changeStatusStart
            );
            $changeStatus = substr(
                $paymentBaseController,
                $changeStatusStart,
                $changeStatusEnd - $changeStatusStart
            );
            check(strpos($changeStatus, "trim((string) \$orderId)") !== false
                && strpos($changeStatus, 'changeStatusBySystemOrderId(') !== false
                && strpos($changeStatus, "D('Wttklist')") === false
                && strpos($changeStatus, '->table(') === false,
                'Shared payout callback handler requires system-order routing without a default-table fallback');
            check(strpos($paymentBaseController, 'protected function recordThirdPartyOrderId(') !== false
                && strpos($paymentBaseController, '->recordThirdPartyOrderId($orderId, $thirdPartyOrderId)') !== false,
                'Shared payout controller records provider ids through the application service');
        }
    }
    foreach (array(
        'api/Application/Payment/Controller/WinPayDFController.class.php',
        'api/Application/Payment/Controller/WinPayMxnDFController.class.php',
        'api/Application/Payment/Controller/WinPayPakDFController.class.php',
        'api/Application/Payment/Controller/WinPayPakEPDFController.class.php',
        'glht/Application/Payment/Controller/WinPayDFController.class.php',
        'glht/Application/Payment/Controller/WinPayMxnDFController.class.php',
        'glht/Application/Payment/Controller/WinPayPakDFController.class.php',
        'glht/Application/Payment/Controller/WinPayPakEPDFController.class.php',
        'open/Application/Payment/Controller/WinPayDFController.class.php',
    ) as $providerIdPath) {
        $providerIdController = file_get_contents(__DIR__ . '/../' . $providerIdPath);
        $paymentExecStart = strpos($providerIdController, 'public function PaymentExec(');
        $paymentExecEnd = strpos($providerIdController, 'public function notifyurl()', $paymentExecStart);
        $paymentExec = substr($providerIdController, $paymentExecStart, $paymentExecEnd - $paymentExecStart);
        check(strpos($paymentExec, 'recordThirdPartyOrderId(') !== false
            && strpos($paymentExec, 'getRealTableName(') === false
            && strpos($paymentExec, '->table(') === false,
            'Payout submission records its provider id without selecting a daily table: ' . $providerIdPath);
    }
    foreach (array(
        file_get_contents(__DIR__ . '/../api/Application/Payment/Controller/IndexController.class.php'),
        file_get_contents(__DIR__ . '/../glht/Application/Payment/Controller/IndexController.class.php'),
    ) as $paymentIndexController) {
        check(substr_count($paymentIndexController, ", '', \$orderId);") >= 2
            && strpos($paymentIndexController, ", '', \$v['orderid']);") !== false,
            'Payout task supplies system order ids to the routed callback state handler');
    }
    foreach (array(
        'api/Application/Payment/Controller/IndexController.class.php',
        'glht/Application/Payment/Controller/IndexController.class.php',
        'open/Application/Payment/Controller/IndexController.class.php',
    ) as $voucherPath) {
        $voucherController = file_get_contents(__DIR__ . '/../' . $voucherPath);
        $voucherStart = strpos($voucherController, 'public function voucher()');
        $voucher = substr($voucherController, $voucherStart);
        check(strpos($voucher, 'findPayoutBySystemOrderId($orderid)') !== false
            && strpos($voucher, 'getRealTableName(') === false
            && strpos($voucher, '->table(') === false,
            'Payout voucher lookup routes by system order id: ' . $voucherPath);
    }
    foreach (array(
        'api/Application/Payment/Controller/V8PayMayaDFController.class.php',
        'glht/Application/Payment/Controller/V8PayMayaDFController.class.php',
    ) as $v8CallbackPath) {
        $v8CallbackController = file_get_contents(__DIR__ . '/../' . $v8CallbackPath);
        $findOrderStart = strpos($v8CallbackController, 'private function findOrder(');
        $findOrderEnd = strpos($v8CallbackController, 'private function resolveEndpoint(', $findOrderStart);
        $findOrder = substr($v8CallbackController, $findOrderStart, $findOrderEnd - $findOrderStart);
        check(strpos($findOrder, 'findPayoutBySystemOrderId($orderid)') !== false
            && strpos($findOrder, 'getRealTableName(') === false
            && strpos($findOrder, '->table(') === false,
            'V8 payout callback uses the shared exact lookup: ' . $v8CallbackPath);
        check(substr_count($v8CallbackController, ", '', \$orderid);") >= 2,
            'V8 payout callback supplies the system order id to state changes: ' . $v8CallbackPath);
    }
    foreach (array(
        'api/Application/Payment/Controller/CBPayBDDFController.class.php',
        'glht/Application/Payment/Controller/CBPayBDDFController.class.php',
        'api/Application/Payment/Controller/G982PayDFController.class.php',
        'glht/Application/Payment/Controller/G982PayDFController.class.php',
        'api/Application/Payment/Controller/ACEPayBDDFController.class.php',
        'glht/Application/Payment/Controller/ACEPayBDDFController.class.php',
        'api/Application/Payment/Controller/BePayDFGcashController.class.php',
        'glht/Application/Payment/Controller/BePayDFGcashController.class.php',
        'api/Application/Payment/Controller/FiliPayDFGcashController.class.php',
        'glht/Application/Payment/Controller/FiliPayDFGcashController.class.php',
        'api/Application/Payment/Controller/FiliPayDFMayaController.class.php',
        'glht/Application/Payment/Controller/FiliPayDFMayaController.class.php',
        'api/Application/Payment/Controller/G196PayDFController.class.php',
        'glht/Application/Payment/Controller/G196PayDFController.class.php',
        'api/Application/Payment/Controller/G196Pay2DFController.class.php',
        'glht/Application/Payment/Controller/G196Pay2DFController.class.php',
        'api/Application/Payment/Controller/G196PayMayaDFController.class.php',
        'glht/Application/Payment/Controller/G196PayMayaDFController.class.php',
        'api/Application/Payment/Controller/G7tPayDFController.class.php',
        'glht/Application/Payment/Controller/G7tPayDFController.class.php',
        'api/Application/Payment/Controller/H88PayDFController.class.php',
        'glht/Application/Payment/Controller/H88PayDFController.class.php',
        'api/Application/Payment/Controller/H88PayDF222Controller.class.php',
        'glht/Application/Payment/Controller/H88PayDF222Controller.class.php',
        'api/Application/Payment/Controller/H88PayPAKDFController.class.php',
        'glht/Application/Payment/Controller/H88PayPAKDFController.class.php',
        'api/Application/Payment/Controller/HiPayDFGcashController.class.php',
        'glht/Application/Payment/Controller/HiPayDFGcashController.class.php',
        'api/Application/Payment/Controller/HiPayDFGcash222Controller.class.php',
        'glht/Application/Payment/Controller/HiPayDFGcash222Controller.class.php',
        'api/Application/Payment/Controller/InPayPakDFController.class.php',
        'glht/Application/Payment/Controller/InPayPakDFController.class.php',
        'api/Application/Payment/Controller/JLPayDFController.class.php',
        'glht/Application/Payment/Controller/JLPayDFController.class.php',
        'api/Application/Payment/Controller/MasterPayIndWakeDFController.class.php',
        'glht/Application/Payment/Controller/MasterPayIndWakeDFController.class.php',
        'api/Application/Payment/Controller/MasterPayIndWapDFController.class.php',
        'glht/Application/Payment/Controller/MasterPayIndWapDFController.class.php',
        'api/Application/Payment/Controller/NewNinePayInrDFController.class.php',
        'glht/Application/Payment/Controller/NewNinePayInrDFController.class.php',
        'api/Application/Payment/Controller/NinePayInrWakeDFController.class.php',
        'glht/Application/Payment/Controller/NinePayInrWakeDFController.class.php',
        'api/Application/Payment/Controller/NinePayInrWapDFController.class.php',
        'glht/Application/Payment/Controller/NinePayInrWapDFController.class.php',
        'api/Application/Payment/Controller/PkPayPakDFController.class.php',
        'glht/Application/Payment/Controller/PkPayPakDFController.class.php',
        'api/Application/Payment/Controller/SKPayDFController.class.php',
        'glht/Application/Payment/Controller/SKPayDFController.class.php',
        'api/Application/Payment/Controller/ShiJiePayDFController.class.php',
        'glht/Application/Payment/Controller/ShiJiePayDFController.class.php',
        'api/Application/Payment/Controller/T3TPayInrDFController.class.php',
        'glht/Application/Payment/Controller/T3TPayInrDFController.class.php',
        'api/Application/Payment/Controller/TelePayDFGcashController.class.php',
        'glht/Application/Payment/Controller/TelePayDFGcashController.class.php',
        'api/Application/Payment/Controller/TelePayDFGcash2Controller.class.php',
        'glht/Application/Payment/Controller/TelePayDFGcash2Controller.class.php',
        'api/Application/Payment/Controller/TigerPayDFController.class.php',
        'glht/Application/Payment/Controller/TigerPayDFController.class.php',
        'api/Application/Payment/Controller/TigerPayDF2Controller.class.php',
        'glht/Application/Payment/Controller/TigerPayDF2Controller.class.php',
        'api/Application/Payment/Controller/TigerPayIndWakeDFController.class.php',
        'glht/Application/Payment/Controller/TigerPayIndWakeDFController.class.php',
        'api/Application/Payment/Controller/TigerPayIndWapDFController.class.php',
        'glht/Application/Payment/Controller/TigerPayIndWapDFController.class.php',
        'api/Application/Payment/Controller/TigerPayPAKDFController.class.php',
        'glht/Application/Payment/Controller/TigerPayPAKDFController.class.php',
        'api/Application/Payment/Controller/U88PayDFController.class.php',
        'glht/Application/Payment/Controller/U88PayDFController.class.php',
        'api/Application/Payment/Controller/V196PayVNDFController.class.php',
        'glht/Application/Payment/Controller/V196PayVNDFController.class.php',
        'api/Application/Payment/Controller/Vn8PayDFController.class.php',
        'glht/Application/Payment/Controller/Vn8PayDFController.class.php',
        'api/Application/Payment/Controller/WinPayPakDFController.class.php',
        'glht/Application/Payment/Controller/WinPayPakDFController.class.php',
        'api/Application/Payment/Controller/WinPayPakEPDFController.class.php',
        'glht/Application/Payment/Controller/WinPayPakEPDFController.class.php',
        'api/Application/Payment/Controller/GlobalPayDFController.class.php',
        'glht/Application/Payment/Controller/GlobalPayDFController.class.php',
        'api/Application/Payment/Controller/AliPayDFController.class.php',
        'glht/Application/Payment/Controller/AliPayDFController.class.php',
        'api/Application/Payment/Controller/EWPayDFGcashController.class.php',
        'glht/Application/Payment/Controller/EWPayDFGcashController.class.php',
        'api/Application/Payment/Controller/FlowPayPakDFController.class.php',
        'glht/Application/Payment/Controller/FlowPayPakDFController.class.php',
        'api/Application/Payment/Controller/FiliPayPAKDFController.class.php',
        'glht/Application/Payment/Controller/FiliPayPAKDFController.class.php',
        'api/Application/Payment/Controller/VnSPayDFController.class.php',
        'glht/Application/Payment/Controller/VnSPayDFController.class.php',
        'api/Application/Payment/Controller/WinPayMxnDFController.class.php',
        'glht/Application/Payment/Controller/WinPayMxnDFController.class.php',
        'api/Application/Payment/Controller/WinPayDFController.class.php',
        'glht/Application/Payment/Controller/WinPayDFController.class.php',
        'api/Application/Payment/Controller/WorldPayDFController.class.php',
        'glht/Application/Payment/Controller/WorldPayDFController.class.php',
        'api/Application/Payment/Controller/WMPayDFController.class.php',
        'glht/Application/Payment/Controller/WMPayDFController.class.php',
        'api/Application/Payment/Controller/WMPayMayaDFController.class.php',
        'glht/Application/Payment/Controller/WMPayMayaDFController.class.php',
        'api/Application/Payment/Controller/HxPayDFGcashController.class.php',
        'glht/Application/Payment/Controller/HxPayDFGcashController.class.php',
        'api/Application/Payment/Controller/HxPayDFMayaController.class.php',
        'glht/Application/Payment/Controller/HxPayDFMayaController.class.php',
        'open/Application/Payment/Controller/WinPayDFController.class.php',
    ) as $callbackPath) {
        $callbackController = file_get_contents(__DIR__ . '/../' . $callbackPath);
        $notifyStart = strpos($callbackController, 'public function notifyurl()');
        $notifyEnd = strpos($callbackController, 'public function PaymentQuery(', $notifyStart);
        $notifyMethod = substr($callbackController, $notifyStart, $notifyEnd - $notifyStart);
        check(strpos($notifyMethod, "\$this->selectOrder(['orderid' => \$orderid])") !== false
            && strpos($notifyMethod, ", '', \$orderid);") !== false,
            'Payout callback uses the shared exact lookup and routed state handler: ' . $callbackPath);
        check(strpos($notifyMethod, '$Wttklistmodel->getRealTableName($date)') === false,
            'Payout callback no longer selects a physical daily table: ' . $callbackPath);
    }
    foreach (array(
        'api/Application/Payment/Controller/HiPayDFGcashController.class.php',
        'glht/Application/Payment/Controller/HiPayDFGcashController.class.php',
        'api/Application/Payment/Controller/HiPayDFGcash222Controller.class.php',
        'glht/Application/Payment/Controller/HiPayDFGcash222Controller.class.php',
    ) as $hiPayCallbackPath) {
        $hiPayCallbackController = file_get_contents(__DIR__ . '/../' . $hiPayCallbackPath);
        $hiPayNotifyStart = strpos($hiPayCallbackController, 'public function notifyurl()');
        $hiPayNotifyEnd = strpos(
            $hiPayCallbackController,
            'public function PaymentQuery(',
            $hiPayNotifyStart
        );
        $hiPayNotify = substr(
            $hiPayCallbackController,
            $hiPayNotifyStart,
            $hiPayNotifyEnd - $hiPayNotifyStart
        );
        check(strpos($hiPayNotify, "\$data['billno'] = \$re_data['invoiceNo']") !== false
            && strpos($hiPayNotify, "\$data['additional']") !== false
            && strpos($hiPayNotify, '$Wttklistmodel->table(') === false
            && strpos($hiPayNotify, '$re_save') === false,
            'HiPay callback persists receipt fields through the routed status transition: '
                . $hiPayCallbackPath);
    }
    foreach (array(
        'api/Application/Cli/Controller/NotifyController.class.php',
        'open/Application/Cli/Controller/NotifyController.class.php',
    ) as $orderNotifyPath) {
        $orderNotifyController = file_get_contents(__DIR__ . '/../' . $orderNotifyPath);
        check(strpos($orderNotifyController, 'OrderQueryService') !== false
            && strpos($orderNotifyController, 'findForAdmin($orderKey)') !== false,
            'CLI order notification uses the shared exact lookup: ' . $orderNotifyPath);
        check(strpos($orderNotifyController, 'OrderApplicationService') !== false
            && strpos($orderNotifyController, 'transitionStatus($orderKey, 1, 2)') !== false,
            'CLI order notification uses the shared conditional state transition: '
                . $orderNotifyPath);
        check(strpos($orderNotifyController, 'getRealTableName(') === false
            && strpos($orderNotifyController, '->table(') === false,
            'CLI order notification no longer selects a physical daily table: '
                . $orderNotifyPath);
    }
    foreach (array(
        'api/Application/Cli/Controller/NotifyDFController.class.php',
        'open/Application/Cli/Controller/NotifyDFController.class.php',
        'api/Application/Cli/Controller/NotifyDFBuFaController.class.php',
    ) as $payoutNotifyPath) {
        $payoutNotifyController = file_get_contents(__DIR__ . '/../' . $payoutNotifyPath);
        check(strpos($payoutNotifyController, 'PayoutQueryService') !== false
            && strpos($payoutNotifyController, 'findForAdmin($orderKey)') !== false,
            'CLI payout notification uses the shared exact lookup: ' . $payoutNotifyPath);
        check(strpos($payoutNotifyController, 'PayoutApplicationService') !== false
            && strpos($payoutNotifyController, '->transitionStatus(') !== false
            && strpos($payoutNotifyController, "'notifycount'") !== false
            && strpos($payoutNotifyController, "'last_notify_time'") !== false,
            'CLI payout notification writes status and metadata through the shared service: '
                . $payoutNotifyPath);
        check(strpos($payoutNotifyController, 'getRealTableName(') === false
            && strpos($payoutNotifyController, '->table(') === false,
            'CLI payout notification no longer selects a physical daily table: '
                . $payoutNotifyPath);
    }
    $paymentExecPath = 'api/Application/Cli/Controller/PaymentExecController.class.php';
    $paymentExecController = file_get_contents(__DIR__ . '/../' . $paymentExecPath);
    check(strpos($paymentExecController, 'PayoutQueryService') !== false
        && strpos($paymentExecController, 'findForAdmin($orderKey)') !== false,
        'CLI payout execution uses the shared exact lookup');
    check(strpos($paymentExecController, 'acquireSubmissionLock($orderKey)') !== false
        && strpos($paymentExecController, 'finishSubmissionAttempt($orderKey, false)') !== false
        && strpos($paymentExecController, 'finishSubmissionAttempt($orderKey, true)') !== false
        && substr_count($paymentExecController, 'releaseSubmissionLock($orderKey)') >= 3,
        'CLI payout execution owns the shared submission lock lifecycle');
    check(strpos($paymentExecController, "'', \$orderKey") !== false,
        'CLI payout execution routes status changes by system order id');
    check(strpos($paymentExecController, 'getRealTableName(') === false
        && strpos($paymentExecController, '->table(') === false,
        'CLI payout execution no longer selects a physical daily table');
    foreach (array(
        'api/Application/Cli/Controller/QueryDfOrderController.class.php',
        'api/Application/Cli/Controller/QueryDfOrder2Controller.class.php',
    ) as $payoutQueryTaskPath) {
        $payoutQueryTask = file_get_contents(__DIR__ . '/../' . $payoutQueryTaskPath);
        check(strpos($payoutQueryTask, 'findPendingQueryCandidatesForAdmin(') !== false
            && strpos($payoutQueryTask, 'findForAdmin($candidate[') !== false,
            'CLI payout query task uses shared candidate and exact reads: '
                . $payoutQueryTaskPath);
        check(strpos($payoutQueryTask, 'recordQueryAttempt(') !== false
            && strpos($payoutQueryTask, "'', \$order['orderid']") !== false,
            'CLI payout query task routes status and query metadata through shared services: '
                . $payoutQueryTaskPath);
        check(strpos($payoutQueryTask, 'getRealTableName(') === false
            && strpos($payoutQueryTask, '->table(') === false,
            'CLI payout query task no longer selects a physical daily table: '
                . $payoutQueryTaskPath);
    }
    $orderQueryTaskPath = 'api/Application/Cli/Controller/QueryOrderController.class.php';
    $orderQueryTask = file_get_contents(__DIR__ . '/../' . $orderQueryTaskPath);
    check(strpos($orderQueryTask, 'findPendingQueryCandidatesForAdmin(') !== false
        && strpos($orderQueryTask, 'findForAdmin($orderId)') !== false,
        'CLI order query task uses shared candidate and exact reads');
    check(strpos($orderQueryTask, 'transitionQueryLock($orderId, 0, 1)') !== false
        && substr_count($orderQueryTask, 'transitionQueryLock($orderId, 1, 0)') === 2,
        'CLI order query task uses compare-and-set query lock transitions');
    check(strpos($orderQueryTask, 'getRealTableName(') === false
        && strpos($orderQueryTask, '->table(') === false,
        'CLI order query task no longer selects a physical daily table');
    $secondOrderQueryTaskPath = 'api/Application/Cli/Controller/QueryOrder2Controller.class.php';
    $secondOrderQueryTask = file_get_contents(__DIR__ . '/../' . $secondOrderQueryTaskPath);
    check(strpos($secondOrderQueryTask, "'num' => array('eq', 1)") !== false
        && strpos($secondOrderQueryTask, "(int) \$order['num'] !== 1") !== false,
        'Second CLI order query task accepts the intended second-pass state');
    check(strpos($secondOrderQueryTask, 'transitionQueryLock($orderId, 1, 2)') !== false
        && substr_count($secondOrderQueryTask, 'transitionQueryLock($orderId, 2, 0)') === 2,
        'Second CLI order query task claims and releases its query state with CAS');
    check(strpos($secondOrderQueryTask, 'getRealTableName(') === false
        && strpos($secondOrderQueryTask, '->table(') === false,
        'Second CLI order query task no longer selects a physical daily table');
    foreach (array(
        'api/Application/Cli/Controller/AutodfTelController.class.php',
        'open/Application/Cli/Controller/AutodfTelController.class.php',
    ) as $telegramPayoutTaskPath) {
        $telegramPayoutTask = file_get_contents(__DIR__ . '/../' . $telegramPayoutTaskPath);
        check(strpos($telegramPayoutTask, 'PayoutQueryService') !== false
            && strpos($telegramPayoutTask, 'findForAdmin($orderId)') !== false,
            'Telegram payout task uses the shared exact lookup: ' . $telegramPayoutTaskPath);
        check(strpos($telegramPayoutTask, 'acquireSubmissionLock($orderId)') !== false
            && strpos($telegramPayoutTask, 'finishSubmissionAttempt($orderId, false)') !== false
            && strpos($telegramPayoutTask, 'finishSubmissionAttempt($orderId, true)') !== false,
            'Telegram payout task uses the shared submission lock lifecycle: '
                . $telegramPayoutTaskPath);
        check(strpos($telegramPayoutTask, "'', \$orderId") !== false
            && strpos($telegramPayoutTask, 'getRealTableName(') === false
            && strpos($telegramPayoutTask, '->table(') === false,
            'Telegram payout task routes status by order id without a physical table: '
                . $telegramPayoutTaskPath);
    }
    foreach (array(
        'api/Application/Cli/Controller/SendTelegramController.class.php',
        'open/Application/Cli/Controller/SendTelegramController.class.php',
    ) as $telegramOrderTaskPath) {
        $telegramOrderTask = file_get_contents(__DIR__ . '/../' . $telegramOrderTaskPath);
        check(strpos($telegramOrderTask, 'OrderQueryService') !== false
            && strpos($telegramOrderTask, 'findForAdmin($orderid)') !== false,
            'Telegram order notification uses the shared exact lookup: '
                . $telegramOrderTaskPath);
        check(strpos($telegramOrderTask, 'getRealTableName(') === false
            && strpos($telegramOrderTask, '->table(') === false,
            'Telegram order notification no longer selects a physical daily table: '
                . $telegramOrderTaskPath);
    }
    foreach (array(
        'api/Application/Telegram/Controller/ApiNewController.class.php',
        'open/Application/Telegram/Controller/ApiNewController.class.php',
        'glht/Application/Telegram/Controller/ApiNewController.class.php',
        'user/Application/Telegram/Controller/ApiNewController.class.php',
        'api/Application/Telegram/Controller/ApiOldController.class.php',
    ) as $telegramApprovalPath) {
        $telegramApproval = file_get_contents(__DIR__ . '/../' . $telegramApprovalPath);
        check(strpos($telegramApproval, 'PayoutQueryService($repository)') !== false
            && strpos($telegramApproval, '->findForAdmin($str[1])') !== false,
            'Telegram approval callback uses the shared exact payout lookup: '
                . $telegramApprovalPath);
        check(strpos($telegramApproval,
            "where(['orderid'=>\$str[1], 'status'=>'0'])") === false,
            'Telegram approval callback no longer selects its payout table directly: '
                . $telegramApprovalPath);
    }
    foreach (array(
        'api/Application/Telegram/Controller/ApiNewController.class.php',
        'open/Application/Telegram/Controller/ApiNewController.class.php',
        'glht/Application/Telegram/Controller/ApiNewController.class.php',
        'user/Application/Telegram/Controller/ApiNewController.class.php',
        'api/Application/Telegram/Controller/Api2Controller.class.php',
        'glht/Application/Telegram/Controller/Api2Controller.class.php',
        'user/Application/Telegram/Controller/Api2Controller.class.php',
        'api/Application/Telegram/Controller/ApiOldController.class.php',
    ) as $telegramQueryPath) {
        $telegramQuery = file_get_contents(__DIR__ . '/../' . $telegramQueryPath);
        check(strpos($telegramQuery, 'findRecentForMerchantByReference(') !== false
            && strpos($telegramQuery, 'findRecentForUserByReference(') !== false,
            'Telegram query commands use tenant-scoped recent reference lookups: '
                . $telegramQueryPath);
        check(strpos($telegramQuery, 'getTables(') === false
            && strpos($telegramQuery, '->table(') === false,
            'Telegram query commands no longer scan physical daily tables: '
                . $telegramQueryPath);
    }
    foreach (array(
        'api/Application/Cli/Controller/AutodfController.class.php',
        'open/Application/Cli/Controller/AutodfController.class.php',
        'glht/Application/Cli/Controller/AutodfController.class.php',
    ) as $automaticPayoutPath) {
        $automaticPayout = file_get_contents(__DIR__ . '/../' . $automaticPayoutPath);
        $queryStart = strpos($automaticPayout, 'private function doQuery()');
        $queryEnd = strpos($automaticPayout, 'protected function handle(', $queryStart);
        $automaticPayoutQuery = substr($automaticPayout, $queryStart, $queryEnd - $queryStart);
        check(strpos($automaticPayoutQuery, 'findPendingQueryCandidatesForAdmin(') !== false
            && strpos($automaticPayoutQuery, 'findForAdmin($candidate[') !== false,
            'Automatic payout query uses shared candidate and exact reads: '
                . $automaticPayoutPath);
        check(strpos($automaticPayoutQuery, 'recordQueryAttempt(') !== false
            && strpos($automaticPayoutQuery, "M('Wttklist')") === false,
            'Automatic payout query records bounded attempts through the shared service: '
                . $automaticPayoutPath);
        $submitStart = strpos($automaticPayout, 'private function doDf2(');
        $submitEnd = strpos($automaticPayout, 'public function dfQuery()', $submitStart);
        $automaticPayoutSubmit = substr(
            $automaticPayout,
            $submitStart,
            $submitEnd - $submitStart
        );
        check(strpos($automaticPayoutSubmit, 'findPendingQueryCandidatesForAdmin(') !== false
            && strpos($automaticPayoutSubmit, 'getAutomaticSubmissionTotalsForUser(') !== false,
            'Automatic payout submission uses shared candidates and daily totals: '
                . $automaticPayoutPath);
        check(strpos($automaticPayoutSubmit, 'acquireSubmissionLock(') !== false
            && strpos($automaticPayoutSubmit, 'finishSubmissionAttempt(') !== false
            && strpos($automaticPayoutSubmit, "M('Wttklist')") === false,
            'Automatic payout submission uses the shared lock lifecycle: '
                . $automaticPayoutPath);
        check(strpos($automaticPayout, 'private function doDf(') === false
            && strpos($automaticPayout, "M('Wttklist')") === false,
            'Automatic payout task has no fixed-table legacy submission path: '
                . $automaticPayoutPath);
        check(strpos($automaticPayout, "I('orderid'") !== false
            && strpos($automaticPayout, '->findForAdmin($orderId)') !== false,
            'Automatic payout diagnostic query routes by system order id: '
                . $automaticPayoutPath);
    }
    foreach (array(
        'api/Application/Payment/Controller/IndexController.class.php',
        'open/Application/Payment/Controller/IndexController.class.php',
        'glht/Application/Payment/Controller/IndexController.class.php',
        'user/Application/Payment/Controller/IndexController.class.php',
    ) as $paymentIndexPath) {
        $paymentIndex = file_get_contents(__DIR__ . '/../' . $paymentIndexPath);
        $evenQueryStart = strpos($paymentIndex, 'public function evenQuery()');
        $evenQueryEnd = strpos($paymentIndex, 'public function batchQuery()', $evenQueryStart);
        $evenQuery = substr($paymentIndex, $evenQueryStart, $evenQueryEnd - $evenQueryStart);
        check(strpos($evenQuery, 'findPendingQueryCandidatesForAdmin(') !== false
            && strpos($evenQuery, 'findForAdmin($candidate[') !== false,
            'Payment scheduled payout query uses shared candidate and exact reads: '
                . $paymentIndexPath);
        check(strpos($evenQuery, 'recordQueryAttempt(') !== false
            && strpos($evenQuery, 'getTables(') === false
            && strpos($evenQuery, '->table(') === false,
            'Payment scheduled payout query records bounded attempts without table scans: '
                . $paymentIndexPath);
        $manualStart = strpos($paymentIndex, 'public function index()');
        $manual = substr($paymentIndex, $manualStart, $evenQueryStart - $manualStart);
        check(strpos($manual, 'findForAdmin($orderId)') !== false
            && strpos($manual, 'acquireSubmissionLock($orderId)') !== false
            && strpos($manual, 'releaseExpiredSubmissionLock(') !== false,
            'Payment manual payout operation routes exact reads and submission locks: '
                . $paymentIndexPath);
        $batchStart = strpos($paymentIndex, 'public function batchQuery()');
        $batchEnd = strpos($paymentIndex, 'public function voucher()', $batchStart);
        if ($batchEnd === false) {
            $batchEnd = strlen($paymentIndex);
        }
        $batchQuery = substr($paymentIndex, $batchStart, $batchEnd - $batchStart);
        check(strpos($batchQuery, 'findForAdmin($orderId)') !== false
            && strpos($batchQuery, 'getTables(') === false
            && strpos($batchQuery, '->table(') === false,
            'Payment manual batch query routes each system order id without table scans: '
                . $paymentIndexPath);
        check(strpos($paymentIndex, 'getTables(') === false
            && strpos($paymentIndex, '->table(') === false,
            'Payment index controller no longer accesses physical payout tables: '
                . $paymentIndexPath);
    }
    foreach (array(
        'api/Application/Payment/Controller/RepostController.class.php',
        'open/Application/Payment/Controller/RepostController.class.php',
        'glht/Application/Payment/Controller/RepostController.class.php',
    ) as $payoutRepostPath) {
        $payoutRepost = file_get_contents(__DIR__ . '/../' . $payoutRepostPath);
        check(strpos($payoutRepost, 'findPendingQueryCandidatesForAdmin(') !== false
            && strpos($payoutRepost, 'findForAdmin($orderId)') !== false,
            'Payout reissue task uses shared candidate and exact reads: '
                . $payoutRepostPath);
        check(strpos($payoutRepost, 'recordReissueAttempt(') !== false
            && strpos($payoutRepost, "rPush('notifyList_DF_BuFa', \$orderId)") !== false,
            'Payout reissue task conditionally claims attempts before queueing: '
                . $payoutRepostPath);
        check(strpos($payoutRepost, 'getTables(') === false
            && strpos($payoutRepost, '->table(') === false,
            'Payout reissue task no longer scans physical daily tables: '
                . $payoutRepostPath);
    }
    $orderRepostPath = 'api/Application/Pay/Controller/RepostController.class.php';
    $orderRepost = file_get_contents(__DIR__ . '/../' . $orderRepostPath);
    check(strpos($orderRepost, 'findPendingQueryCandidatesForAdmin(') !== false
        && strpos($orderRepost, 'findForAdmin($orderId)') !== false,
        'Order reissue task uses shared candidate and exact reads');
    check(strpos($orderRepost, 'recordReissueAttempt(') !== false
        && strpos($orderRepost, 'EditMoney($orderId') !== false,
        'Order reissue task conditionally claims attempts before notifying');
    check(strpos($orderRepost, 'getTables(') === false
        && strpos($orderRepost, 'getRealTableName(') === false
        && strpos($orderRepost, '->table(') === false,
        'Order reissue task no longer scans or routes physical daily tables');
    foreach (array(
        'glht/Application/Admin/View/Withdrawal/payment.html',
        'glht/Application/Admin/View/Withdrawal/paymentU.html',
    ) as $paymentViewPath) {
        $paymentView = file_get_contents(__DIR__ . '/../' . $paymentViewPath);
        check(strpos($paymentView, "submitPayment(this, '<{\$vo[orderid]}>'") !== false
            && strpos($paymentView, "_this.attr('data-orderid')") !== false,
            'Admin payout actions submit system order ids: ' . $paymentViewPath);
    }
    foreach (array(
        'glht/Application/User/View/New/Agent/withdrawal-副本.html',
        'user/Application/User/View/New/Agent/withdrawal-副本.html',
    ) as $userPaymentViewPath) {
        $userPaymentView = file_get_contents(__DIR__ . '/../' . $userPaymentViewPath);
        check(substr_count($userPaymentView, "submitPayment(this, '<{\$vo[orderid]}>'") >= 2,
            'User payout actions submit system order ids: ' . $userPaymentViewPath);
    }
    $adminPaymentStart = strpos($adminWithdrawalController, 'public function payment()');
    $adminPaymentEnd = strpos($adminWithdrawalController, 'public function payment1()', $adminPaymentStart);
    $adminPayment = substr(
        $adminWithdrawalController,
        $adminPaymentStart,
        $adminPaymentEnd - $adminPaymentStart
    );
    check(strpos($adminPayment, 'PayoutQueryService') !== false,
        'Admin payout list uses the shared query service');
    check(strpos($adminPayment, '->getCount(') === false,
        'Admin payout list no longer executes a total count query');
    check(strpos($adminPayment, 'CursorCodec::DATETIME_TIME') !== false,
        'Admin payout list accepts a validated datetime cursor');
    check(strpos($adminPayment, "\$field = '*'") === false,
        'Admin payout list no longer selects every column');
    $adminPayoutView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Withdrawal/payment.html'
    );
    $adminPayoutUView = file_get_contents(
        __DIR__ . '/../glht/Application/Admin/View/Withdrawal/paymentU.html'
    );
    check(strpos($adminPayoutView, '<{$page}>') === false
        && strpos($adminPayoutUView, '<{$page}>') === false,
        'Both admin payout views use cursor navigation');
    check(strpos($adminPayoutView, '1000条') === false
        && strpos($adminPayoutUView, '1000条') === false,
        'Both admin payout views enforce the 100-row maximum');
    check(strpos($adminPayoutUView, 'name="type" value="2"') !== false,
        'U payout search keeps its route type across submissions');
    check(strpos($userWithdrawalController, "\$where['userid'] = \$this->fans['uid'];") !== false,
        'User withdrawal controller retains user isolation assignment');
    check(strpos($userWithdrawalController, 'findByOrderId($orderid') !== false,
        'User withdrawal list uses single-table lookup');
    check(substr_count($userWithdrawalController, '->create($wttkData)') >= 4
        && substr_count($userWithdrawalController, '->createMany($wttkData)') >= 2,
        'Merchant single and batch payout creation use the shared application service');
    check(strpos($userWithdrawalController, '$result2 = $Wttklist->table($table)->add($wttkData)') === false
        && strpos($userWithdrawalController, '$result = $Wttklistmodel->table($table)->addAll($wttkData)') === false,
        'Merchant payout creation no longer selects physical payout tables');
    check(substr_count(
        $userWithdrawalController,
        "getDailyTotalsForUser(\$userid, date('Y-m-d'))"
    ) === 4
        && substr_count($userWithdrawalController, "'banknumber' => array('eq',") === 2,
        'Merchant payout total and bank-card limit checks use tenant-scoped daily totals');
    check(strpos($userWithdrawalController, '$Wttklist->getCount($map)') === false
        && strpos($userWithdrawalController, '$Wttklist->getSum(\'tkmoney\',$map)') === false,
        'Merchant payout limit checks no longer aggregate through the daily model');
    check(strpos($userController, 'public function delOrder()') === false,
        'Inactive merchant order soft-delete endpoint is removed');
    $merchantOrderIndexView = file_get_contents(
        __DIR__ . '/../glht/Application/User/View/Order/index.html'
    );
    check(strpos($merchantOrderIndexView, 'Order/delOrder') === false
        && strpos($merchantOrderIndexView, 'function order_del(') === false,
        'Inactive merchant order soft-delete client action is removed');
    $userPaymentStart = strpos($userWithdrawalController, 'public function payment()');
    $userPaymentEnd = strpos($userWithdrawalController, '//统计汇总信息', $userPaymentStart);
    $userPaymentQuery = substr(
        $userWithdrawalController,
        $userPaymentStart,
        $userPaymentEnd - $userPaymentStart
    );
    check(strpos($userPaymentQuery, 'PayoutQueryService') !== false
        && strpos($userPaymentQuery, 'searchForUser(') !== false,
        'Merchant payout list uses the shared service with authenticated user injection');
    check(strpos($userPaymentQuery, 'CursorCodec::DATETIME_TIME') !== false,
        'Merchant payout list accepts a validated datetime cursor');
    check(strpos($userPaymentQuery, '->getCount(') === false
        && strpos($userPaymentQuery, '$page->firstRow') === false,
        'Merchant payout list executes neither a total count nor OFFSET pagination');
    $merchantPayoutView = file_get_contents(
        __DIR__ . '/../glht/Application/User/View/Withdrawal/payment.html'
    );
    check(strpos($merchantPayoutView, '<{$page}>') === false
        && strpos($merchantPayoutView, 'next_page_url') !== false,
        'Merchant payout view uses cursor navigation');
    check(strpos($merchantPayoutView, '1000条') === false,
        'Merchant payout view enforces the 100-row maximum');

    $normalizeLineEndings = function ($source) {
        return rtrim(str_replace(array("\r\n", "\r"), "\n", $source), "\n");
    };
    $normalizeOrderModel = function ($source) use ($normalizeLineEndings) {
        $source = $normalizeLineEndings($source);
        return preg_replace('/`pay_orderid` varchar\(\d+\)/',
            '`pay_orderid` varchar(N)', $source);
    };
    $canonicalOrderModel = $normalizeOrderModel(file_get_contents(
        __DIR__ . '/../glht/Application/Common/Model/OrderModel.class.php'
    ));
    $canonicalWithdrawalModel = $normalizeLineEndings(file_get_contents(
        __DIR__ . '/../glht/Application/Common/Model/WttklistModel.class.php'
    ));

    foreach (array('glht', 'api', 'open', 'user') as $applicationRoot) {
        $orderModelSource = file_get_contents(
            __DIR__ . '/../' . $applicationRoot . '/Application/Common/Model/OrderModel.class.php'
        );
        $withdrawalModelSource = file_get_contents(
            __DIR__ . '/../' . $applicationRoot . '/Application/Common/Model/WttklistModel.class.php'
        );

        check(strpos($orderModelSource, 'function findByOrderId(') !== false
            && strpos($orderModelSource, "'max_execution_time'") !== false,
            $applicationRoot . ' order model contains single-table and timeout protection');
        check(strpos($orderModelSource, "rtrim(\$unionSql, 'UNION") === false,
            $applicationRoot . ' order model no longer trims UNION as a character mask');
        check(strpos($withdrawalModelSource, 'function findByOrderId(') !== false
            && strpos($withdrawalModelSource, "'max_execution_time'") !== false,
            $applicationRoot . ' withdrawal model contains single-table and timeout protection');
        check(strpos($withdrawalModelSource,
            'floor(($etimestamp - $stimestamp) / 86400) + 1') === false,
            $applicationRoot . ' withdrawal date range has no extra day');
        check($normalizeOrderModel($orderModelSource) === $canonicalOrderModel,
            $applicationRoot . ' order model logic matches the canonical glht copy');
        check($normalizeLineEndings($withdrawalModelSource) === $canonicalWithdrawalModel,
            $applicationRoot . ' withdrawal model matches the canonical glht copy');
    }

    check($normalizeLineEndings(file_get_contents(
        __DIR__ . '/../glht/Application/User/Controller/OrderController.class.php'
    )) === $normalizeLineEndings(file_get_contents(
        __DIR__ . '/../user/Application/User/Controller/OrderController.class.php'
    )), 'Standalone user order controller matches glht user controller');
    check($normalizeLineEndings(file_get_contents(
        __DIR__ . '/../glht/Application/User/View/Order/index.html'
    )) === $normalizeLineEndings(file_get_contents(
        __DIR__ . '/../user/Application/User/View/Order/index.html'
    )), 'Standalone user order view matches glht user view');
    check($normalizeLineEndings(file_get_contents(
        __DIR__ . '/../glht/Application/User/Controller/WithdrawalController.class.php'
    )) === $normalizeLineEndings(file_get_contents(
        __DIR__ . '/../user/Application/User/Controller/WithdrawalController.class.php'
    )), 'Standalone user withdrawal controller matches glht user controller');
    check($normalizeLineEndings(file_get_contents(
        __DIR__ . '/../glht/Application/User/View/Withdrawal/payment.html'
    )) === $normalizeLineEndings(file_get_contents(
        __DIR__ . '/../user/Application/User/View/Withdrawal/payment.html'
    )), 'Standalone user payout view matches glht user view');

    echo 'OK (' . $checks . " behavioral checks)\n";
}

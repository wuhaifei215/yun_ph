<?php
// Run with php -n tests/order_storage_foundation_test.php. Does not access external services.

require __DIR__ . '/../packages/order-storage/bootstrap.php';

use OrderStorage\Consistency;
use OrderStorage\Contract\OrderRepositoryInterface;
use OrderStorage\Contract\PayoutRepositoryInterface;
use OrderStorage\Exception\UnsupportedQueryException;
use OrderStorage\Pagination\CursorCodec;
use OrderStorage\Repository\LegacyDailyOrderRepository;
use OrderStorage\Repository\LegacyDailyPayoutRepository;
use OrderStorage\Service\OrderApplicationService;
use OrderStorage\Service\OrderQueryService;
use OrderStorage\Service\PayoutApplicationService;
use OrderStorage\Service\PayoutQueryService;
use OrderStorage\ValueObject\OrderQueryCriteria;
use OrderStorage\ValueObject\PayoutQueryCriteria;

error_reporting(E_ALL);
set_error_handler(function ($level, $message) {
    throw new RuntimeException($message);
});

$checks = 0;

function checkFoundation($condition, $message)
{
    $GLOBALS['checks']++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectFoundationException($class, callable $callback, $message)
{
    try {
        $callback();
    } catch (Throwable $error) {
        checkFoundation($error instanceof $class, $message . ': unexpected ' . get_class($error));
        return;
    }
    checkFoundation(false, $message . ': exception was not thrown');
}

final class CapturingOrderRepository implements OrderRepositoryInterface
{
    public $method;
    public $arguments;

    public function create(array $orderData)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 11;
    }
    public function findBySystemOrderId($orderId, $merchantId = null, $consistency = 'strong')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 1);
    }
    public function findByMerchantOrderId($merchantId, $outTradeId, $consistency = 'strong') { return null; }
    public function findByMerchantOrderIdOnDate($merchantId, $outTradeId, $date, $consistency = 'strong')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 3);
    }
    public function findRecentByMerchantReference(
        $merchantId,
        $reference,
        $startDate,
        $endDate,
        $consistency = 'strong'
    ) {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 4);
    }
    public function findBySystemOrderIdForUpdate($orderId, array $allowedPaymentStatuses, $expectedLockStatus)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 1, 'lock_status' => $expectedLockStatus);
    }
    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array())
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function findPendingQueryCandidates(OrderQueryCriteria $criteria, $limit = 100)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array(array('id' => 1));
    }
    public function transitionQueryLock($orderId, $expectedQueryState, $targetQueryState)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function updateLockStatus(
        $orderId,
        array $allowedPaymentStatuses,
        $expectedLockStatus,
        $targetLockStatus
    ) {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function search(OrderQueryCriteria $criteria, $cursor = null, $limit = 20, $consistency = 'eventual')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('items' => array(), 'has_more' => false, 'next_cursor' => null);
    }
}

final class CapturingPayoutRepository implements PayoutRepositoryInterface
{
    public $method;
    public $arguments;

    public function create(array $payoutData)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 12;
    }
    public function createMany(array $payoutRows)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 13;
    }
    public function updateThirdPartyOrderId($orderId, $thirdPartyOrderId)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function acquireSubmissionLock($orderId, $lockTime)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function finishSubmissionAttempt($orderId, $submitted, $attemptedAt)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function releaseSubmissionLock($orderId)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function releaseExpiredSubmissionLock($orderId, $expiredBefore)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function findPendingQueryCandidates(PayoutQueryCriteria $criteria, $limit = 100)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array(array('id' => 1));
    }
    public function recordQueryAttempt($orderId, $maximumAttempts)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function recordReissueAttempt($orderId, $maximumAttempts, $minimumLastAttempt)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function getAutomaticSubmissionTotals($userId, $date)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('count' => 2, 'amount' => '30.00');
    }
    public function getDailyTotals($userId, $date, array $filters = array())
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('count' => 4, 'amount' => '50.00');
    }
    public function recordSkippedSubmissionAttempt($orderId, $attemptedAt)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function findBySystemOrderId($orderId, $userId = null, $consistency = 'strong')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 1);
    }
    public function findByMerchantOrderId($userId, $outTradeNo, $consistency = 'strong') { return null; }
    public function findByMerchantOrderIdOnDate($userId, $outTradeNo, $date, $consistency = 'strong')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 2);
    }
    public function findRecentByMerchantReference(
        $userId,
        $reference,
        $startDate,
        $endDate,
        $consistency = 'strong'
    ) {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 5);
    }
    public function findBySystemOrderIdForUpdate($orderId, array $allowedStatuses)
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('id' => 1, 'status' => $allowedStatuses[0]);
    }
    public function updateStatus($orderId, $expectedStatus, $targetStatus, array $changes = array())
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function updateStatusFromAllowed(
        $orderId,
        array $expectedStatuses,
        $targetStatus,
        array $changes = array()
    ) {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return 1;
    }
    public function search(PayoutQueryCriteria $criteria, $cursor = null, $limit = 20, $consistency = 'eventual')
    {
        $this->method = __FUNCTION__;
        $this->arguments = func_get_args();
        return array('items' => array(), 'has_more' => false, 'next_cursor' => null);
    }
}

class FakeLegacyModel
{
    public $masterValue;
    public $findArguments;
    public $rangeArguments;
    public $tableName;
    public $whereValue;
    public $savedData;
    public $locked;
    public $selectedFields;
    public $findRow = array('id' => 7, 'pay_orderid' => '2026091612345');
    public $rows = array();

    public function master($value) { $this->masterValue = $value; return $this; }
    public function findByOrderId($orderId, $field, $where)
    {
        $this->findArguments = func_get_args();
        return array('id' => 7);
    }
    public function getOrderByDateRange($field, $where, $limit, $orderBy, $groupBy, $queryOptions)
    {
        $this->rangeArguments = func_get_args();
        return $this->rows;
    }
    public function getDateFromOrderId($orderId)
    {
        if (preg_match('/^[A-Z]?(\d{8})/', $orderId, $matches)) {
            return $matches[1];
        }
        return false;
    }
    public function getRealTableName($date) { return 'resolved_' . str_replace('-', '', $date); }
    public function table($table) { $this->tableName = $table; return $this; }
    public function where($where) { $this->whereValue = $where; return $this; }
    public function lock($locked) { $this->locked = $locked; return $this; }
    public function field($fields) { $this->selectedFields = $fields; return $this; }
    public function find() { return $this->findRow; }
    public function save($data) { $this->savedData = $data; return 1; }
    public function add($data) { $this->savedData = $data; return 11; }
    public function addAll($data) { $this->savedData = $data; return 12; }
}

$criteria = new OrderQueryCriteria(
    '2026-09-01',
    '2026-10-01',
    99999,
    array('pay_status' => array('eq', 1)),
    array('id', 'pay_orderid', 'pay_applydate')
);
checkFoundation($criteria->rangeDays() === 31, '31 natural days are accepted');
checkFoundation($criteria->tenantId() === 99999, 'Criteria stores its original tenant before service injection');
checkFoundation($criteria->fields() === array('id', 'pay_orderid', 'pay_applydate'), 'Criteria keeps an explicit field list');
$merchantListCriteria = new OrderQueryCriteria(
    '2026-09-16',
    '2026-09-16',
    null,
    array('isdel' => 0, 'pay_tongdao' => array('eq', 'channel-code')),
    array('id', 'pay_tjurl', 'isdel')
);
checkFoundation($merchantListCriteria->fields() === array('id', 'pay_tjurl', 'isdel'),
    'Merchant order list fields are explicitly allowed');

$encodedCursor = CursorCodec::encode(array('time' => 200, 'id' => 4));
checkFoundation(
    CursorCodec::decode($encodedCursor, CursorCodec::INTEGER_TIME) === array('time' => 200, 'id' => 4),
    'Integer page cursor round-trips through the URL token'
);
expectFoundationException(InvalidArgumentException::class, function () {
    CursorCodec::decode('not+a+cursor', CursorCodec::INTEGER_TIME);
}, 'Malformed cursor token is rejected');

expectFoundationException(InvalidArgumentException::class, function () {
    new OrderQueryCriteria('2026-09-01', '2026-10-02');
}, '32-day online range is rejected');
expectFoundationException(InvalidArgumentException::class, function () {
    new OrderQueryCriteria('2026-02-30', '2026-03-01');
}, 'Invalid calendar date is rejected');
expectFoundationException(InvalidArgumentException::class, function () {
    new OrderQueryCriteria('2026-09-01', '2026-09-01', null, array('physical_table' => 'pay_order0916'));
}, 'Unknown filters cannot inject a physical table');
expectFoundationException(InvalidArgumentException::class, function () {
    new OrderQueryCriteria('2026-09-01', '2026-09-01', null, array(), array('*'));
}, 'SELECT star is rejected');
$preciseOrderRange = array('between', array(1789435800, 1789441200));
$preciseOrderCriteria = new OrderQueryCriteria(
    '2026-09-15',
    '2026-09-15',
    null,
    array('pay_applydate' => $preciseOrderRange)
);
checkFoundation($preciseOrderCriteria->toLegacyWhere()['pay_applydate'] === $preciseOrderRange,
    'Legacy order criteria preserves the requested time-of-day bounds');

$capturingOrderRepository = new CapturingOrderRepository();
$orderService = new OrderQueryService($capturingOrderRepository);
$orderService->searchForMerchant($criteria, 10023, null, 25);
checkFoundation($capturingOrderRepository->method === 'search', 'Order service delegates search');
checkFoundation($capturingOrderRepository->arguments[0]->tenantId() === 10023,
    'Authenticated merchant overrides criteria tenant');
checkFoundation($capturingOrderRepository->arguments[2] === 25, 'Order service preserves requested page size');
checkFoundation($capturingOrderRepository->arguments[3] === Consistency::EVENTUAL,
    'Online order list uses eventual consistency');
$orderService->searchForMerchants($criteria, array(10023, '10024', 10023), null, 30);
checkFoundation($capturingOrderRepository->method === 'search'
    && $capturingOrderRepository->arguments[0]->filters()['pay_memberid']
        === array('in', array(10023, 10024))
    && $capturingOrderRepository->arguments[2] === 30
    && $capturingOrderRepository->arguments[3] === Consistency::EVENTUAL,
    'Agent order list injects the authorized merchant set');
$orderService->findForMerchant('2026091612345', 10023);
checkFoundation($capturingOrderRepository->arguments[1] === 10023,
    'Exact order lookup includes authenticated merchant');
checkFoundation($capturingOrderRepository->arguments[2] === Consistency::STRONG,
    'Exact business order lookup defaults to Primary');
$orderService->findForAdmin('2026091612345');
checkFoundation($capturingOrderRepository->arguments[1] === null
    && $capturingOrderRepository->arguments[2] === Consistency::STRONG,
    'Admin exact order lookup uses Primary without tenant injection');
$pendingOrders = $orderService->findPendingQueryCandidatesForAdmin($criteria, 100);
checkFoundation($capturingOrderRepository->method === 'findPendingQueryCandidates'
    && $capturingOrderRepository->arguments === array($criteria, 100)
    && $pendingOrders[0]['id'] === 1,
    'Background order query candidates delegate to the Primary repository path');
$datedOrder = $orderService->findForMerchantByMerchantOrderIdOnDate(
    'merchant-order',
    '2026-09-16',
    10023
);
checkFoundation($capturingOrderRepository->method === 'findByMerchantOrderIdOnDate'
    && $capturingOrderRepository->arguments === array(
        10023, 'merchant-order', '2026-09-16', Consistency::STRONG,
    ) && $datedOrder['id'] === 3,
    'Dated merchant order lookup injects the authenticated merchant and selects Primary');
$recentOrder = $orderService->findRecentForMerchantByReference('merchant-order', 10023);
checkFoundation($capturingOrderRepository->method === 'findRecentByMerchantReference'
    && $capturingOrderRepository->arguments[0] === 10023
    && $capturingOrderRepository->arguments[1] === 'merchant-order'
    && $capturingOrderRepository->arguments[4] === Consistency::STRONG
    && $recentOrder['id'] === 4,
    'Recent merchant order reference lookup is tenant-scoped and selects Primary');
$orderApplicationService = new OrderApplicationService($capturingOrderRepository, 'legacy');
checkFoundation($orderApplicationService->create(array('pay_applydate' => 123)) === 11
    && $capturingOrderRepository->method === 'create',
    'Order application service delegates legacy creation');
$orderApplicationService->transitionStatus('2026091612345', 0, 1, array('pay_successdate' => 123));
checkFoundation($capturingOrderRepository->method === 'updateStatus'
    && $capturingOrderRepository->arguments[1] === 0
    && $capturingOrderRepository->arguments[2] === 1,
    'Order application service preserves compare-and-set status transition');
$orderApplicationService->transitionQueryLock('2026091612345', 0, 1);
checkFoundation($capturingOrderRepository->method === 'transitionQueryLock'
    && $capturingOrderRepository->arguments === array('2026091612345', 0, 1),
    'Order application service delegates compare-and-set query locking');
$orderApplicationService->recordReissueAttempt('2026091612345', 5, 123400);
checkFoundation($capturingOrderRepository->method === 'recordReissueAttempt'
    && $capturingOrderRepository->arguments === array('2026091612345', 5, 123400),
    'Order application service delegates the conditional reissue attempt');
$lockedOrder = $orderApplicationService->lockForBalanceChange('2026091612345', array(1, 2), 0);
checkFoundation($capturingOrderRepository->method === 'findBySystemOrderIdForUpdate'
    && $lockedOrder['lock_status'] === 0,
    'Order application service delegates the locking balance-change read');
$orderApplicationService->transitionLockStatus('2026091612345', array(1, 2), 0, 1);
checkFoundation($capturingOrderRepository->method === 'updateLockStatus'
    && $capturingOrderRepository->arguments[3] === 1,
    'Order application service delegates compare-and-set lock transition');
expectFoundationException(LogicException::class, function () use ($capturingOrderRepository) {
    (new OrderApplicationService($capturingOrderRepository, 'dual'))->create(array());
}, 'Dual order writes stay disabled before migration gates pass');

$payoutCriteria = new PayoutQueryCriteria('2026-09-16', '2026-09-16', 88);
checkFoundation(in_array('notifycount', $payoutCriteria->fields(), true)
    && in_array('last_notify_time', $payoutCriteria->fields(), true),
    'Exact payout reads include downstream notification metadata');
$adminPayoutFields = explode(',',
    'id,userid,orderid,out_trade_no,banknumber,bankfullname,tkmoney,sxfmoney,money,'
    . 'sqdatetime,cldatetime,status,memo,code,bankcode,df_id,df_name,type,df_type'
);
$adminPayoutCriteria = new PayoutQueryCriteria(
    '2026-09-16',
    '2026-09-16',
    88,
    array(
        'df_type' => array('neq', 2),
        'money' => array('eq', '100.00'),
        'memo' => array('like', '%review%'),
        'bankfullname' => array('eq', 'masked'),
        'payapiid' => array('eq', 3),
        'bankcode' => array('eq', 4),
    ),
    $adminPayoutFields
);
checkFoundation($adminPayoutCriteria->fields() === $adminPayoutFields,
    'Admin payout list uses an approved explicit field list');
$payoutCompletionRange = array('between', array('2026-09-16 10:00:00', '2026-09-16 11:00:00'));
$payoutCompletionCriteria = new PayoutQueryCriteria(
    '2026-09-16',
    '2026-09-16',
    88,
    array('cldatetime' => $payoutCompletionRange)
);
checkFoundation($payoutCompletionCriteria->toLegacyWhere()['cldatetime'] === $payoutCompletionRange,
    'Legacy payout criteria preserves completion-time routing bounds');
$capturingPayoutRepository = new CapturingPayoutRepository();
$payoutService = new PayoutQueryService($capturingPayoutRepository);
$payoutService->searchForUser($payoutCriteria, 7);
checkFoundation($capturingPayoutRepository->arguments[0]->tenantId() === 7,
    'Authenticated payout user overrides criteria tenant');
checkFoundation($capturingPayoutRepository->arguments[3] === Consistency::EVENTUAL,
    'Online payout list uses eventual consistency');
$payoutService->findForUser('Q2026091612345', 7);
checkFoundation($capturingPayoutRepository->arguments[2] === Consistency::STRONG,
    'Exact payout lookup defaults to Primary');
$payoutService->findForAdmin('Q2026091612345');
checkFoundation($capturingPayoutRepository->arguments[1] === null
    && $capturingPayoutRepository->arguments[2] === Consistency::STRONG,
    'Admin exact payout lookup uses Primary without tenant injection');
$pendingPayouts = $payoutService->findPendingQueryCandidatesForAdmin($payoutCriteria, 100);
checkFoundation($capturingPayoutRepository->method === 'findPendingQueryCandidates'
    && $capturingPayoutRepository->arguments === array($payoutCriteria, 100)
    && $pendingPayouts[0]['id'] === 1,
    'Background payout query candidates delegate to the Primary repository path');
$automaticTotals = $payoutService->getAutomaticSubmissionTotalsForUser(7, '2026-09-16');
checkFoundation($capturingPayoutRepository->method === 'getAutomaticSubmissionTotals'
    && $capturingPayoutRepository->arguments === array(7, '2026-09-16')
    && $automaticTotals['amount'] === '30.00',
    'Automatic payout totals inject the authenticated user');
$dailyTotals = $payoutService->getDailyTotalsForUser(
    7,
    '2026-09-16',
    array('banknumber' => array('eq', '6222000000000000'))
);
checkFoundation($capturingPayoutRepository->method === 'getDailyTotals'
    && $capturingPayoutRepository->arguments === array(
        7,
        '2026-09-16',
        array('banknumber' => array('eq', '6222000000000000')),
    )
    && $dailyTotals === array('count' => 4, 'amount' => '50.00'),
    'Daily payout totals inject the authenticated user');
$datedPayout = $payoutService->findForUserByMerchantOrderIdOnDate(
    'merchant-123',
    '2026-09-16',
    7
);
checkFoundation($capturingPayoutRepository->method === 'findByMerchantOrderIdOnDate'
    && $capturingPayoutRepository->arguments === array(
        7, 'merchant-123', '2026-09-16', Consistency::STRONG,
    ) && $datedPayout['id'] === 2,
    'Dated merchant payout lookup injects the authenticated user and selects Primary');
$recentPayout = $payoutService->findRecentForUserByReference('merchant-payout', 7);
checkFoundation($capturingPayoutRepository->method === 'findRecentByMerchantReference'
    && $capturingPayoutRepository->arguments[0] === 7
    && $capturingPayoutRepository->arguments[1] === 'merchant-payout'
    && $capturingPayoutRepository->arguments[4] === Consistency::STRONG
    && $recentPayout['id'] === 5,
    'Recent merchant payout reference lookup is tenant-scoped and selects Primary');
$payoutApplicationService = new PayoutApplicationService($capturingPayoutRepository, 'legacy');
checkFoundation($payoutApplicationService->create(array('sqdatetime' => '2026-09-16 10:00:00')) === 12
    && $capturingPayoutRepository->method === 'create',
    'Payout application service delegates legacy creation');
checkFoundation($payoutApplicationService->createMany(array(
    array('sqdatetime' => '2026-09-16 10:00:00'),
    array('sqdatetime' => '2026-09-16 10:01:00'),
)) === 13 && $capturingPayoutRepository->method === 'createMany',
    'Payout application service delegates legacy batch creation');
$payoutApplicationService->recordThirdPartyOrderId('Q2026091612345', 'provider-123');
checkFoundation($capturingPayoutRepository->method === 'updateThirdPartyOrderId'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 'provider-123'),
    'Payout application service delegates third-party order id recording');
$payoutApplicationService->acquireSubmissionLock('Q2026091612345', 123456);
checkFoundation($capturingPayoutRepository->method === 'acquireSubmissionLock'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 123456),
    'Payout application service delegates the submission lock CAS');
$payoutApplicationService->finishSubmissionAttempt('Q2026091612345', true, 123457);
checkFoundation($capturingPayoutRepository->method === 'finishSubmissionAttempt'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', true, 123457),
    'Payout application service records a completed submission attempt');
$payoutApplicationService->releaseSubmissionLock('Q2026091612345');
checkFoundation($capturingPayoutRepository->method === 'releaseSubmissionLock',
    'Payout application service delegates submission lock release');
$payoutApplicationService->releaseExpiredSubmissionLock('Q2026091612345', 123000);
checkFoundation($capturingPayoutRepository->method === 'releaseExpiredSubmissionLock'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 123000),
    'Payout application service delegates conditional expired lock release');
$payoutApplicationService->recordQueryAttempt('Q2026091612345', 2);
checkFoundation($capturingPayoutRepository->method === 'recordQueryAttempt'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 2),
    'Payout application service delegates the bounded query-attempt increment');
$payoutApplicationService->recordReissueAttempt('Q2026091612345', 3, 123400);
checkFoundation($capturingPayoutRepository->method === 'recordReissueAttempt'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 3, 123400),
    'Payout application service delegates the conditional reissue attempt');
$payoutApplicationService->recordSkippedSubmissionAttempt('Q2026091612345', 123458);
checkFoundation($capturingPayoutRepository->method === 'recordSkippedSubmissionAttempt'
    && $capturingPayoutRepository->arguments === array('Q2026091612345', 123458),
    'Payout application service records a skipped submission attempt');
$lockedPayout = $payoutApplicationService->lockForStatusChange('Q2026091612345', array(0, 1));
checkFoundation($capturingPayoutRepository->method === 'findBySystemOrderIdForUpdate'
    && $lockedPayout['status'] === 0,
    'Payout application service delegates the locking status read');
$payoutApplicationService->transitionStatusFromAllowed(
    'Q2026091612345',
    array(0, 1),
    4,
    array('memo' => 'failed')
);
checkFoundation($capturingPayoutRepository->method === 'updateStatusFromAllowed'
    && $capturingPayoutRepository->arguments[2] === 4,
    'Payout application service delegates an allowed-status transition');
expectFoundationException(LogicException::class, function () use ($capturingPayoutRepository) {
    (new PayoutApplicationService($capturingPayoutRepository, 'v2'))
        ->transitionStatus('Q2026091612345', 0, 1);
}, 'V2 payout writes stay disabled before migration gates pass');

$legacyOrderModel = new FakeLegacyModel();
$legacyOrderRepository = new LegacyDailyOrderRepository($legacyOrderModel);
$legacyOrderRepository->findBySystemOrderId('2026091612345', 10023, Consistency::STRONG);
checkFoundation($legacyOrderModel->masterValue === true, 'Strong legacy order read selects Primary');
checkFoundation($legacyOrderModel->findArguments[2]['pay_memberid'] === array('eq', 10023),
    'Legacy exact order read keeps merchant isolation');
checkFoundation(strpos($legacyOrderModel->findArguments[1], '*') === false,
    'Legacy exact order read uses explicit fields');
checkFoundation(strpos($legacyOrderModel->findArguments[1], 'memberid') !== false
    && strpos($legacyOrderModel->findArguments[1], 'key') !== false
    && strpos($legacyOrderModel->findArguments[1], 'pay_tongdao') !== false
    && strpos($legacyOrderModel->findArguments[1], 'pay_callbackurl') !== false,
    'Legacy exact order read includes callback verification and settlement fields');
$legacyOrderModel->findRow = array('id' => 7, 'pay_orderid' => '2026091612345');
$datedOrder = $legacyOrderRepository->findByMerchantOrderIdOnDate(
    10023,
    'merchant-order',
    '2026-09-16'
);
checkFoundation($legacyOrderModel->masterValue === true
    && $legacyOrderModel->tableName === 'resolved_20260916',
    'Dated merchant order lookup routes to one daily table on Primary');
checkFoundation($legacyOrderModel->whereValue['pay_memberid'] === array('eq', 10023)
    && $legacyOrderModel->whereValue['out_trade_id'] === array('eq', 'merchant-order')
    && $legacyOrderModel->whereValue['pay_applydate'] === array('between', array(
        strtotime('2026-09-16 00:00:00'), strtotime('2026-09-16 23:59:59'),
    )) && $datedOrder['id'] === 7,
    'Dated merchant order lookup enforces tenant, merchant order id, and day bounds');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyOrderRepository) {
    $legacyOrderRepository->findByMerchantOrderIdOnDate(10023, 'merchant-order', '2026-02-30');
}, 'Dated merchant order lookup rejects an invalid calendar date');

$legacyOrderModel->rows = array(
    array('id' => 5, 'pay_applydate' => 300),
    array('id' => 4, 'pay_applydate' => 200),
    array('id' => 3, 'pay_applydate' => 100),
);
$page = $legacyOrderRepository->search($criteria, null, 2, Consistency::EVENTUAL);
checkFoundation($legacyOrderModel->masterValue === false, 'Legacy order list selects read replica');
checkFoundation($legacyOrderModel->rangeArguments[2] === '0,3', 'Legacy order list reads limit plus one');
checkFoundation($legacyOrderModel->rangeArguments[3] === 'pay_applydate desc,id desc',
    'Legacy order list uses stable descending order');
checkFoundation($legacyOrderModel->rangeArguments[5] === array('max_days' => 7, 'max_execution_time' => 30000),
    'Legacy order list applies range and SQL timeout guards');
checkFoundation(count($page['items']) === 2 && $page['has_more'] === true,
    'Limit-plus-one result exposes has_more without COUNT');
checkFoundation($page['next_cursor'] === array('time' => 200, 'id' => 4),
    'Order page emits the last visible row cursor');
$legacyOrderRepository->search($criteria, array('time' => 200, 'id' => 4), 2);
checkFoundation(
    $legacyOrderModel->rangeArguments[5]['cursor'] === array('time' => 200, 'id' => 4),
    'Legacy order repository forwards a validated cursor to the model gateway'
);
expectFoundationException(UnsupportedQueryException::class, function () use ($legacyOrderRepository) {
    $legacyOrderRepository->findByMerchantOrderId(10023, 'merchant-order');
}, 'Merchant order lookup never scans all partitions without locator');

$legacyOrderRepository->updateStatus('2026091612345', 0, 1, array('pay_successdate' => 123));
checkFoundation($legacyOrderModel->masterValue === true, 'Legacy order status writes select Primary');
checkFoundation($legacyOrderModel->tableName === 'resolved_20260916', 'Order status update routes by order date');
checkFoundation($legacyOrderModel->whereValue['pay_status'] === array('eq', 0),
    'Order status update includes expected status');
checkFoundation($legacyOrderModel->savedData['pay_status'] === 1,
    'Order status update writes target status');
$legacyOrderModel->findRow = array('id' => 7, 'pay_orderid' => '2026091612345', 'lock_status' => 0);
$lockedOrder = $legacyOrderRepository->findBySystemOrderIdForUpdate('2026091612345', array(1, 2), 0);
checkFoundation($legacyOrderModel->tableName === 'resolved_20260916'
    && $legacyOrderModel->locked === true,
    'Locking order read routes to one daily table on Primary');
checkFoundation($legacyOrderModel->whereValue['pay_status'] === array('in', '1,2')
    && $lockedOrder['lock_status'] === 0,
    'Locking order read requires allowed payment and expected lock status');
$legacyOrderRepository->updateLockStatus('2026091612345', array(1, 2), 0, 1);
checkFoundation($legacyOrderModel->whereValue['lock_status'] === array('eq', 0)
    && $legacyOrderModel->savedData === array('lock_status' => 1),
    'Lock status update uses compare-and-set conditions');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyOrderRepository) {
    $legacyOrderRepository->updateLockStatus('2026091612345', array(), 0, 1);
}, 'Lock status update rejects an empty payment status set');

$legacyPayoutModel = new FakeLegacyModel();
$legacyPayoutModel->rows = array(
    array('id' => 9, 'sqdatetime' => '2026-09-16 10:00:00'),
    array('id' => 8, 'sqdatetime' => '2026-09-16 09:00:00'),
);
$legacyPayoutRepository = new LegacyDailyPayoutRepository($legacyPayoutModel);
$payoutPage = $legacyPayoutRepository->search($payoutCriteria, null, 1, Consistency::EVENTUAL);
checkFoundation($legacyPayoutModel->rangeArguments[2] === '0,2', 'Legacy payout list reads limit plus one');
checkFoundation($payoutPage['next_cursor'] === array('time' => '2026-09-16 10:00:00', 'id' => 9),
    'Payout page emits the last visible row cursor');
$payoutCursor = CursorCodec::decode(
    CursorCodec::encode($payoutPage['next_cursor']),
    CursorCodec::DATETIME_TIME
);
$legacyPayoutRepository->search($payoutCriteria, $payoutCursor, 1, Consistency::EVENTUAL);
checkFoundation($legacyPayoutModel->rangeArguments[5]['cursor'] === $payoutCursor,
    'Legacy payout repository forwards a validated datetime cursor');
$legacyPayoutRepository->updateStatus('Q2026091612345', 1, 2, array('cldatetime' => '2026-09-16 10:01:00'));
checkFoundation($legacyPayoutModel->masterValue === true, 'Legacy payout status writes select Primary');
checkFoundation($legacyPayoutModel->whereValue['status'] === array('eq', 1),
    'Payout status update includes expected status');
checkFoundation($legacyPayoutModel->savedData['status'] === 2,
    'Payout status update writes target status');
$legacyPayoutRepository->updateThirdPartyOrderId('Q2026091612345', 'provider-123');
checkFoundation($legacyPayoutModel->masterValue === true
    && $legacyPayoutModel->tableName === 'resolved_20260916',
    'Third-party payout order id write routes to one daily table on Primary');
checkFoundation($legacyPayoutModel->whereValue === array(
        'orderid' => array('eq', 'Q2026091612345'),
    ) && $legacyPayoutModel->savedData === array('three_orderid' => 'provider-123'),
    'Third-party payout order id write uses the system order id');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyPayoutRepository) {
    $legacyPayoutRepository->updateThirdPartyOrderId('Q2026091612345', '');
}, 'Third-party payout order id write rejects an empty provider id');
$legacyPayoutModel->findRow = array('id' => 9, 'orderid' => 'Q2026091612345');
$datedPayout = $legacyPayoutRepository->findByMerchantOrderIdOnDate(
    7,
    'merchant-123',
    '2026-09-16'
);
checkFoundation($legacyPayoutModel->masterValue === true
    && $legacyPayoutModel->tableName === 'resolved_20260916',
    'Dated merchant payout lookup routes to one daily table on Primary');
checkFoundation($legacyPayoutModel->whereValue['userid'] === array('eq', 7)
    && $legacyPayoutModel->whereValue['out_trade_no'] === array('eq', 'merchant-123')
    && $legacyPayoutModel->whereValue['sqdatetime'] === array('between', array(
        '2026-09-16 00:00:00', '2026-09-16 23:59:59',
    )) && $datedPayout['id'] === 9,
    'Dated merchant payout lookup enforces tenant, merchant order id, and day bounds');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyPayoutRepository) {
    $legacyPayoutRepository->findByMerchantOrderIdOnDate(7, 'merchant-123', '2026-02-30');
}, 'Dated merchant payout lookup rejects an invalid calendar date');
$legacyPayoutModel->findRow = array('id' => 9, 'orderid' => 'Q2026091612345', 'status' => 1);
$lockedPayout = $legacyPayoutRepository->findBySystemOrderIdForUpdate(
    'Q2026091612345',
    array(0, 1)
);
checkFoundation($legacyPayoutModel->tableName === 'resolved_20260916'
    && $legacyPayoutModel->locked === true,
    'Locking payout read routes to one daily table on Primary');
checkFoundation($legacyPayoutModel->whereValue['status'] === array('in', '0,1')
    && $lockedPayout['status'] === 1,
    'Locking payout read requires an allowed current status');
$legacyPayoutRepository->updateStatusFromAllowed(
    'Q2026091612345',
    array(0, 1),
    4,
    array('memo' => 'failed')
);
checkFoundation($legacyPayoutModel->whereValue['status'] === array('in', '0,1')
    && $legacyPayoutModel->savedData['status'] === 4,
    'Payout allowed-status update uses compare-and-set conditions');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyPayoutRepository) {
    $legacyPayoutRepository->findBySystemOrderIdForUpdate('Q2026091612345', array());
}, 'Locking payout read rejects an empty status set');
$batchRows = array(
    array('sqdatetime' => '2026-09-16 10:00:00', 'orderid' => 'Q202609160001'),
    array('sqdatetime' => '2026-09-16 11:00:00', 'orderid' => 'Q202609160002'),
);
checkFoundation($legacyPayoutRepository->createMany($batchRows) === 12
    && $legacyPayoutModel->masterValue === true,
    'Legacy payout batch creation writes to Primary');
checkFoundation($legacyPayoutModel->tableName === 'resolved_20260916'
    && $legacyPayoutModel->savedData === $batchRows,
    'Legacy payout batch creation groups rows by application date');
expectFoundationException(InvalidArgumentException::class, function () use ($legacyPayoutRepository) {
    $legacyPayoutRepository->createMany(array());
}, 'Legacy payout batch creation rejects an empty batch');

echo 'order storage foundation tests passed: ' . $checks . " checks\n";

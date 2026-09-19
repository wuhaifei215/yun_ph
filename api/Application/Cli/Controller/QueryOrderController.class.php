<?php

namespace Cli\Controller;

use \think\Controller;
use OrderStorage\Repository\LegacyDailyOrderRepository;
use OrderStorage\Service\OrderApplicationService;
use OrderStorage\Service\OrderQueryService;
use OrderStorage\ValueObject\OrderQueryCriteria;

class QueryOrderController extends Controller
{
    private $code = '';

    public function __construct()
    {
        parent::__construct();
        $matches = array();
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }

    public function index()
    {
        echo '[' . date('Y-m-d H:i:s') . "] 自动查询任务触发\r\n";
        $this->do_index();
        echo '[' . date('Y-m-d H:i:s') . "] 自动查询任务结束\r\n\r\n";
    }

    public function do_index()
    {
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new LegacyDailyOrderRepository(D('Order'));
        $queryService = new OrderQueryService($repository);
        $applicationService = new OrderApplicationService($repository);
        $startTime = time() - 3600 * 12;
        $endTime = time() - 300;
        $criteria = new OrderQueryCriteria(
            date('Y-m-d', $startTime),
            date('Y-m-d', $endTime),
            null,
            array(
                'pay_status' => array('eq', 0),
                'num' => array('eq', 0),
                'pay_bankcode' => array('between', array(927, 928)),
                'pay_applydate' => array('between', array($startTime, $endTime)),
            )
        );
        $lists = $queryService->findPendingQueryCandidatesForAdmin($criteria, 100);
        $success = $fail = 0;
        log_place_order($this->code, '开始处理',
            '本次计划任务处理' . count($lists) . '个订单');
        echo '本次计划任务处理' . count($lists) . "个订单\r\n";

        foreach ($lists as $candidate) {
            $orderId = $candidate['pay_orderid'];
            log_place_order($this->code, $orderId, '开始处理');
            $order = $queryService->findForAdmin($orderId);
            if (!$order) {
                log_place_order($this->code, $orderId, '未查询到该订单');
                $fail++;
                continue;
            }
            if ((int) $order['pay_status'] !== 0 || (int) $order['num'] !== 0) {
                log_place_order($this->code, $orderId, '订单状态或查询锁异常');
                $fail++;
                continue;
            }
            $file = APP_PATH . 'Pay/Controller/' . $order['pay_tongdao'] . 'Controller.class.php';
            if (!file_exists($file)) {
                log_place_order($this->code, $orderId,
                    '通道文件不存在--' . $order['pay_tongdao']);
                $fail++;
                continue;
            }
            if (!$applicationService->transitionQueryLock($orderId, 0, 1)) {
                log_place_order($this->code, $orderId, '加锁失败');
                $fail++;
                continue;
            }
            try {
                $result = R('Pay/' . $order['pay_tongdao'] . '/queryOrder', array($orderId));
                if ($result === false) {
                    $applicationService->transitionQueryLock($orderId, 1, 0);
                    log_place_order($this->code, $orderId,
                        '捕获异常：' . json_encode($result, JSON_UNESCAPED_UNICODE));
                    $fail++;
                } elseif ($result === 'ok') {
                    $success++;
                }
            } catch (\Exception $e) {
                $applicationService->transitionQueryLock($orderId, 1, 0);
                log_place_order($this->code, $orderId, '捕获异常：' . $e->getMessage());
                $fail++;
            }
        }
        log_place_order($this->code, date('Y-m-d H:i:s'),
            ' 成功：' . $success . '，失败：' . $fail);
        echo '成功提交：' . $success . '，失败：' . $fail . "\r\n";
        exit;
    }
}

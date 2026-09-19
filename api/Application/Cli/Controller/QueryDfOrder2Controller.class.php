<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;
use OrderStorage\Repository\LegacyDailyPayoutRepository;
use OrderStorage\Service\PayoutApplicationService;
use OrderStorage\Service\PayoutQueryService;
use OrderStorage\ValueObject\PayoutQueryCriteria;

class QueryDfOrder2Controller extends Controller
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
        $repository = new LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new PayoutQueryService($repository);
        $applicationService = new PayoutApplicationService($repository);
        $startTime = date('Y-m-d H:i:s', time() - 3600 * 12);
        $endTime = date('Y-m-d H:i:s', time() - 120);
        $criteria = new PayoutQueryCriteria(
            date('Y-m-d', strtotime($startTime)),
            date('Y-m-d', strtotime($endTime)),
            null,
            array(
                'status' => array('eq', 1),
                'df_id' => array('eq', 39),
                'auto_query_num' => array('eq', 1),
                'sqdatetime' => array('between', array($startTime, $endTime)),
            )
        );
        $lists = $queryService->findPendingQueryCandidatesForAdmin($criteria, 100);

        Log::record("本次计划任务查询\n" . count($lists) . '个订单', Log::INFO);
        echo '本次计划任务查询' . count($lists) . "个订单\r\n";
        $success = $fail = 0;
        foreach ($lists as $candidate) {
            $order = $queryService->findForAdmin($candidate['orderid']);
            if (!$order || (int) $order['status'] !== 1) {
                log_place_order($this->code, $candidate['orderid'], '订单状态异常');
                $fail++;
                continue;
            }
            if ((int) $order['auto_query_num'] > 1) {
                log_place_order($this->code, $order['orderid'],
                    '该订单已处理过:' . $order['auto_query_num']);
                $fail++;
                continue;
            }

            $file = APP_PATH . 'Payment/Controller/' . $order['code'] . 'Controller.class.php';
            if (!file_exists($file)) {
                continue;
            }
            $channel = M('PayForAnother')->where(array('id' => $order['df_id']))->find();
            if (empty($channel)) {
                continue;
            }
            $result = R('Payment/' . $order['code'] . '/PaymentQuery', array($order, $channel));
            if (is_array($result)) {
                $success++;
                $data = array(
                    'memo' => $result['msg'],
                    'df_id' => $channel['id'],
                    'code' => $channel['code'],
                    'df_name' => $channel['title'],
                );
                R('Payment/Payment/changeStatus', array(
                    $order['id'], $result['status'], $data, '', $order['orderid']
                ));
            }
            $applicationService->recordQueryAttempt($order['orderid'], 2);
        }
        Log::record('[' . date('Y-m-d H:i:s') . '] 成功查询：' . $success . "个订单\n", Log::INFO);
        echo '成功查询：' . $success . "个订单\r\n";
        exit;
    }
}

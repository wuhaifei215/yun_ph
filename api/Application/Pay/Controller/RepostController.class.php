<?php
/**
 * Created by PhpStorm.
 * User: gaoxi
 * Date: 2017-09-12
 * Time: 14:20
 */
namespace Pay\Controller;
use Think\Log;

class RepostController extends PayController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        echo json_encode(['code'=>500,'msg'=>'走错道了哦.']);
    }

    /**
     *  补单机制
     */
    public function postUrl()
    {
        Log::record("自动补发任务触发", Log::INFO);
        log_place_order('sh', "自动补发任务触发", '开始');    //日志
        $configs = C('PLANNING');
        $nums = !empty($configs['postnum']) ? (int) $configs['postnum'] : 5;
        $minimumLastAttempt = time() - 10;
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new \OrderStorage\Repository\LegacyDailyOrderRepository(D('Order'));
        $queryService = new \OrderStorage\Service\OrderQueryService($repository);
        $applicationService = new \OrderStorage\Service\OrderApplicationService($repository);
        $criteria = new \OrderStorage\ValueObject\OrderQueryCriteria(
            date('Y-m-d', strtotime('-6 days')),
            date('Y-m-d'),
            null,
            array(
                'pay_status' => array('eq', 1),
                'num' => array('lt', $nums),
                'last_reissue_time' => array('lt', $minimumLastAttempt),
            )
        );
        $candidates = $queryService->findPendingQueryCandidatesForAdmin($criteria, 50);
        foreach ($candidates as $candidate) {
            $orderId = $candidate['pay_orderid'];
            $order = $queryService->findForAdmin($orderId);
            if (!$order || (int) $order['pay_status'] !== 1) {
                continue;
            }
            if ($applicationService->recordReissueAttempt(
                $orderId,
                $nums,
                $minimumLastAttempt
            )) {
                $this->EditMoney($orderId, $order['pay_ytongdao'], 0);
            }
        }
    }
}

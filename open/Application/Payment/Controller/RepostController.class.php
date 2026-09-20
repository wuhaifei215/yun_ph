<?php
/**
 * Created by PhpStorm.
 * User: gaoxi
 * Date: 2017-09-12
 * Time: 14:20
 */
namespace Payment\Controller;

use Think\Log;

class RepostController extends PaymentController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        echo json_encode(['code' => 500, 'msg' => '走错道了哦.']);
    }

    /**
     *  补单机制
     */
    public function postUrl()
    {
        Log::record("自动补发任务触发", Log::INFO);
        echo "自动补发任务触发:" . date('Y-m-d H:i:s', time()) ."\n";
        log_place_order('dfsh', "自动补发任务触发", date('Y-m-d H:i:s', time()));    //日志
        $configs = C('PLANNING');
        $nums = !empty($configs['postnum']) ? (int) $configs['postnum'] : 5;
        $minimumLastAttempt = time() - 10;
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new \OrderStorage\Repository\LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new \OrderStorage\Service\PayoutQueryService($repository);
        $applicationService = new \OrderStorage\Service\PayoutApplicationService($repository);
        $criteria = new \OrderStorage\ValueObject\PayoutQueryCriteria(
            date('Y-m-d', strtotime('-6 days')),
            date('Y-m-d'),
            null,
            array(
                'userid' => array('neq', 2),
                'notifyurl' => array('neq', ''),
                'status' => array('in', array(2, 4)),
                'num' => array('lt', $nums),
                'last_reissue_time' => array('lt', $minimumLastAttempt),
            )
        );
        $candidates = $queryService->findPendingQueryCandidatesForAdmin($criteria, 100);
        log_place_order('dfsh', "处理条数", count($candidates));
        if ($candidates) {
            $redis = redis_connect();
            foreach ($candidates as $candidate) {
                $orderId = $candidate['orderid'];
                $payout = $queryService->findForAdmin($orderId);
                if (!$payout
                    || !in_array((int) $payout['status'], array(2, 4), true)
                    || $payout['notifyurl'] === '') {
                    continue;
                }
                if ($applicationService->recordReissueAttempt(
                    $orderId,
                    $nums,
                    $minimumLastAttempt
                )) {
                    $redis->rPush('notifyList_DF_BuFa', $orderId);
                }
            }
        }
        echo "自动补发任务结束:" . date('Y-m-d H:i:s', time())."\n";
        log_place_order('dfsh', "自动补发任务结束", date('Y-m-d H:i:s', time()));    //日志
    }
}
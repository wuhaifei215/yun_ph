<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;
use OrderStorage\Repository\LegacyDailyPayoutRepository;
use OrderStorage\Service\PayoutApplicationService;
use OrderStorage\Service\PayoutQueryService;

/**
 * @author mapeijian
 * @date   2018-06-06
 */
class PaymentExecController extends Controller
{
    private $code = '';
    public function __construct()
    {
        parent::__construct();
        
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }
    public function index(){
        echo "[" . date('Y-m-d H:i:s'). "] 自动代付任务触发\r\n";
        for ($i=1; $i<=10; $i++)
        {
            $this->do_index();
        }
        echo "[" . date('Y-m-d H:i:s'). "] 自动代付任务结束\r\n\n";
    }
    public function do_index(){
        $time = time();
        $redis = redis_connect();
        //取出第一个
        $orderKey = $redis->lPop('PaymentExec_List');
        // $orderKey = 'P2025071617342058460527760';
        if($orderKey === false ||  $orderKey ==''){
            // echo "[" . date('Y-m-d H:i:s'). "] 没有需要处理\n";
            return false;
        }
        echo $time . "orderId_" . $orderKey . "\n";
        log_place_order($this->code, '开始处理', $orderKey);    //日志
        
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $payoutRepository = new LegacyDailyPayoutRepository(D('Wttklist'));
        $payoutQueryService = new PayoutQueryService($payoutRepository);
        $payoutApplicationService = new PayoutApplicationService($payoutRepository);

        $wttklist = $payoutQueryService->findForAdmin($orderKey);
        if(!$wttklist || $wttklist == '' || empty($wttklist)){
            log_place_order($this->code, $orderKey, '不需要处理1' . json_encode($wttklist));    //日志
            echo "[" . date('Y-m-d H:i:s'). "] 不需要处理\n";
            return false;
        }
        if ((int) $wttklist['status'] !== 0) {
            log_place_order($this->code, $orderKey, '订单状态不允许自动提交');
            return false;
        }
        try {
            //加锁防止重复提交
            $res = $payoutApplicationService->acquireSubmissionLock($orderKey);
            if(!$res) {
                //加锁失败
                log_place_order($this->code, $orderKey, '加锁失败');    //日志
                return false;
            }
            //默认代付通道
            $channel_where['status'] = 1;
            $channel_where['id']= $wttklist['df_id'];
            
            $channel = M('PayForAnother')->where($channel_where)->find();
            if(empty($channel) || $channel == '') {
                $payoutApplicationService->releaseSubmissionLock($orderKey);
                log_place_order($this->code, $orderKey, '绑定的代付通道不存在');    //日志
                return false;
            }
            
            $wttklist['money'] = round($wttklist['money'],2);
            $result = R('Payment/' . $channel['code'] . '/PaymentExec', [$wttklist, $channel]);
            if (FALSE === $result) {
                $payoutApplicationService->finishSubmissionAttempt($orderKey, false);
                log_place_order($this->code, $orderKey, '提交失败');    //日志
                return false;
            } else {
                if (is_array($result)) {
                    $cost = $channel['rate_type'] ? bcmul($wttklist['tkmoney'], $channel['cost_rate'], 4) : $channel['cost_rate'];
                    $data = [
                        'memo' => $result['msg'],
                        'df_id' => $channel['id'],
                        'code' => $channel['code'],
                        'df_name' => $channel['title'],
                        'channel_mch_id' => $channel['mch_id'],
                        'cost_rate' => $channel['cost_rate'],
                        'cost' => $cost,
                        'rate_type' => $channel['rate_type'],
                    ];
                    $re = R('Payment/Payment/changeStatus', [
                        $wttklist['id'], $result['status'], $data, '', $orderKey
                    ]);
                    // var_dump($re);
                    // echo "<br>";

                    $payoutApplicationService->finishSubmissionAttempt($orderKey, true);
                } else {
                    $payoutApplicationService->releaseSubmissionLock($orderKey);
                    log_place_order($this->code, $orderKey, '返回值异常' . json_encode($result));    //日志
                    return false;
                }
            }
        } catch (\Exception $e) {
            $payoutApplicationService->releaseSubmissionLock($orderKey);
            log_place_order($this->code, $orderKey, '捕获异常' . $e->getMessage());    //日志
            return false;
        }
    }
}

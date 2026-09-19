<?php

namespace Cli\Controller;

use \think\Controller;
use Think\Log;
use OrderStorage\Repository\LegacyDailyPayoutRepository;
use OrderStorage\Service\PayoutApplicationService;
use OrderStorage\Service\PayoutQueryService;

/**
 * 机器人代付审核后提交程序
 */
class AutodfTelController extends Controller
{
    protected $redis;

    public function __construct()
    {
        parent::__construct();
        $filePath = './Runtime/Logs/Cli/';
        if (@mkdirs($filePath)) {
            @chmod($filePath, 0777);
            $destination = $filePath . 'cli_autoTELsubmitdf.log';
            if (!file_exists($destination)) {
                $handle = @fopen($destination, 'wb ');
                @chmod($destination, 0777);
                @fclose($handle);
            }
        }
        $this->redis = $this->redis_connect();
    }

    public function index()
    {
        $time = time();
        echo '[' . date('Y-m-d H:i:s') . "] 自动代付任务触发\n";
        Log::record("自动代付任务触发\n", Log::INFO);
        $config = M('tikuanconfig')->where(array('issystem' => 1))->find();
        if (!$config['auto_df_switch']) {
            echo '[' . date('Y-m-d H:i:s') . "] 自动代付已关闭\n";
            Log::record("自动代付已关闭\n", Log::INFO);
            exit;
        }
        $startTime = strtotime($config['auto_df_stime']);
        $endTime = strtotime($config['auto_df_etime']) + 59;
        if ($time < $startTime || $time > $endTime) {
            echo '[' . date('Y-m-d H:i:s') . "] 不在自动代付时间\n";
            Log::record("不在自动代付时间\n", Log::INFO);
            exit;
        }

        $lists = M('TelegramApiDforderAutodf')
            ->where(array('status' => 0))
            ->order('id asc')
            ->limit(0, 10)
            ->select();
        echo '[' . date('Y-m-d H:i:s') . '] 要处理 ' . count($lists) . " 条订单\n";
        if ($lists) {
            $this->doDf2($lists);
        }
        echo '[' . date('Y-m-d H:i:s') . "] 自动重新提交任务结束\n";
    }

    protected function doDf2($lists)
    {
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new PayoutQueryService($repository);
        $applicationService = new PayoutApplicationService($repository);

        foreach ($lists as $request) {
            $orderId = $request['orderid'];
            if ($this->redis->get('autodfTEL' . $request['callback'] . $orderId)) {
                continue;
            }
            $this->redis->set('autodfTEL' . $request['callback'] . $orderId, '1', 120);
            log_place_order('autodfTEL', '订单号：', $orderId);
            M('TelegramApiDforderAutodf')
                ->where(array('id' => $request['id']))
                ->setField('status', 1);

            $payout = $queryService->findForAdmin($orderId);
            if (!$payout || (int) $payout['status'] !== 0
                || (int) $payout['df_lock'] !== 0 || (int) $payout['lock_time'] !== 0) {
                log_place_order('autodfTEL', '订单不可处理', $orderId);
                continue;
            }
            if (!$applicationService->acquireSubmissionLock($orderId)) {
                log_place_order('autodfTEL', '订单加锁失败', $orderId);
                continue;
            }

            if ((int) $request['callback'] === 1) {
                $this->submitPayout($payout, $applicationService);
            } elseif ((int) $request['callback'] === 2) {
                R('Payment/Payment/changeStatus', array(
                    $payout['id'], 3, array('memo' => '审核驳回'), '', $orderId
                ));
                $applicationService->releaseSubmissionLock($orderId);
            } else {
                $applicationService->releaseSubmissionLock($orderId);
            }
        }
    }

    private function submitPayout(array $payout, PayoutApplicationService $applicationService)
    {
        $orderId = $payout['orderid'];
        try {
            $channel = M('pay_for_another')->where(array(
                'id' => $payout['df_id'],
                'status' => 1,
            ))->find();
            if (!$channel) {
                $applicationService->releaseSubmissionLock($orderId);
                return;
            }
            $payout['money'] = round($payout['money'], 2);
            $result = R(
                'Payment/' . $channel['code'] . '/PaymentExec',
                array($payout, $channel)
            );
            if ($result === false) {
                $applicationService->finishSubmissionAttempt($orderId, false);
                return;
            }
            if (!is_array($result)) {
                $applicationService->releaseSubmissionLock($orderId);
                return;
            }
            R('Payment/Payment/changeStatus', array(
                $payout['id'],
                $result['status'],
                array('memo' => $result['msg']),
                '',
                $orderId,
            ));
            $applicationService->finishSubmissionAttempt($orderId, true);
        } catch (\Exception $e) {
            $applicationService->releaseSubmissionLock($orderId);
            log_place_order('autodfTEL', '订单号：' . $orderId, '捕获异常：' . $e->getMessage());
        }
    }

    private function logAutoDf($dfId, $type, $status, $msg)
    {
        return M('auto_df_log')->add(array(
            'status' => $status,
            'msg' => $msg,
            'df_id' => $dfId,
            'type' => $type,
            'ctime' => time(),
        ));
    }

    protected function redis_connect()
    {
        $redis = new \Redis();
        $redis->connect(C('REDIS_HOST'), C('REDIS_PORT'));
        $redis->auth(C('REDIS_PWD'));
        return $redis;
    }
}

<?php
/**
 * Created by PhpStorm.
 * User: gaoxi
 * Date: 2017-08-22
 * Time: 14:34
 */
namespace Payment\Controller;
use Think\Log;

/**
 * 用户中心首页控制器
 * Class IndexController
 * @package User\Controller
 */
class IndexController extends PaymentController{



    public function __construct(){
        parent::__construct();
    }

    public function index(){
        isLogin();
        $post_data = verifyData($this->verify_data_);
        $orderIds = array_values(array_filter(array_map('trim', explode(',', rtrim($post_data['id'], ',')))));
        if (!$orderIds) {
            showError('请选择代付订单！');
        }
        if (count($orderIds) > 15) {
            if ($post_data['opt'] === 'exec') {
                session('admin_submit_df', null);
            }
            showError('只能同时请求15条代付数据！');
        }

        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new \OrderStorage\Repository\LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new \OrderStorage\Service\PayoutQueryService($repository);
        $applicationService = new \OrderStorage\Service\PayoutApplicationService($repository);
        $opt = ucfirst($post_data['opt']);
        $fixedPaymentType = $opt === 'Exec' ? $this->findPaymentType($post_data['code']) : null;
        $lastMessage = '';

        foreach ($orderIds as $orderId) {
            $v = $queryService->findForAdmin($orderId);
            $allowedStatuses = $opt === 'Exec' ? array(0) : array(1, 4);
            if (!$v || !in_array((int) $v['status'], $allowedStatuses, true)) {
                continue;
            }
            $pfa_list = $fixedPaymentType ?: $this->findPaymentType($v['df_id']);
            $code = $pfa_list['code'];
            $file = APP_PATH . 'Payment/Controller/' . $code . 'Controller.class.php';
            if (!$code || !is_file($file)) {
                Log::record("ID：".$v['id']."代付渠道不存在", Log::INFO);
                continue;
            }
            if ($opt === 'Exec') {
                $applicationService->releaseExpiredSubmissionLock($orderId, time() - 300);
                if (!$applicationService->acquireSubmissionLock($orderId)) {
                    Log::record("ID：".$v['id']."加锁失败", Log::INFO);
                    continue;
                }
            }
            try {
                $v['money'] = round($v['money'], 2);
                $result = R('Payment/' . $code . '/Payment' . $opt, [$v, $pfa_list]);
                if (!is_array($result)) {
                    Log::record("ID：".$v['id']."服务器返回异常", Log::INFO);
                    continue;
                }
                $lastMessage = isset($result['msg']) ? $result['msg'] : '';
                $cost = $pfa_list['rate_type']
                    ? bcmul($v['tkmoney'], $pfa_list['cost_rate'], 4)
                    : $pfa_list['cost_rate'];
                $data = array(
                    'memo' => $lastMessage,
                    'df_id' => $pfa_list['id'],
                    'code' => $pfa_list['code'],
                    'df_name' => $pfa_list['title'],
                    'channel_mch_id' => $pfa_list['mch_id'],
                    'cost_rate' => $pfa_list['cost_rate'],
                    'cost' => $cost,
                    'rate_type' => $pfa_list['rate_type'],
                );
                $this->changeStatus($v['id'], $result['status'], $data, '', $orderId);
            } catch (\Exception $e) {
                Log::record("ID：".$v['id']."捕获异常：".$e->getMessage(), Log::INFO);
            } finally {
                if ($opt === 'Exec') {
                    $applicationService->releaseSubmissionLock($orderId);
                }
            }
        }
        if($opt === 'Exec') {
            session('admin_submit_df', null);
        }
        if($opt === 'Query' && $lastMessage !== '') {
            showSuccess($lastMessage);
        }
        showSuccess('请求成功！');
    }

    //定时任务-查询上游代付订单
    public function evenQuery(){
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new \OrderStorage\Repository\LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new \OrderStorage\Service\PayoutQueryService($repository);
        $applicationService = new \OrderStorage\Service\PayoutApplicationService($repository);
        $criteria = new \OrderStorage\ValueObject\PayoutQueryCriteria(
            date('Y-m-d', strtotime('-6 days')),
            date('Y-m-d'),
            null,
            array('status' => array('eq', 1), 'auto_query_num' => array('lt', 100))
        );
        $candidates = $queryService->findPendingQueryCandidatesForAdmin($criteria, 100);
        foreach($candidates as $candidate){
            $v = $queryService->findForAdmin($candidate['orderid']);
            if (!$v || (int) $v['status'] !== 1 || (int) $v['auto_query_num'] >= 100) {
                continue;
            }
            $file = APP_PATH . 'Payment/Controller/' . $v['code'] . 'Controller.class.php';
            if( is_file($file) ){
                $pfa_list = $this->findPaymentType($v['df_id']);
                $result = R('Payment/'.$v['code'].'/PaymentQuery', [$v, $pfa_list]);
                if(is_array($result)){
                    $data = [
                        'memo'      => $result['msg'],
                        'df_id'     => $pfa_list['id'],
                        'code'      => $pfa_list['code'],
                        'df_name'   => $pfa_list['title'],
                    ];
                    $this->changeStatus($v['id'], $result['status'], $data, '', $v['orderid']);
                }
                $applicationService->recordQueryAttempt($v['orderid'], 100);
            }
        }
    }

    //批量查询代付订单状态
    public function batchQuery(){
        isLogin();
        $orderIds = array_values(array_filter(array_map(
            'trim',
            explode(',', rtrim(I('post.id', ''), ','))
        )));
        if(!$orderIds) {
            showError('请选择订单！');
        }
        if (count($orderIds) > 15) {
            showError('只能同时查询15条代付数据！');
        }
        require_once dirname(__DIR__, 4) . '/packages/order-storage/bootstrap.php';
        $repository = new \OrderStorage\Repository\LegacyDailyPayoutRepository(D('Wttklist'));
        $queryService = new \OrderStorage\Service\PayoutQueryService($repository);
        $success = 0;
        foreach($orderIds as $orderId){
            $v = $queryService->findForAdmin($orderId);
            if(!$v || !in_array((int) $v['status'], array(1, 4), true)) {
                continue;
            }
            $file = APP_PATH . 'Payment/Controller/' . $v['code'] . 'Controller.class.php';
            if( file_exists($file) ){
                $pfa_list = $this->findPaymentType($v['df_id']);
                if($v['additional']) {
                    $v['additional'] = json_decode($v['additional'],true);
                }
                $result = R('Payment/'.$v['code'].'/PaymentQuery', [$v, $pfa_list]);
                if(is_array($result)){
                    $success++;
                    $data = [
                        'memo'      => $result['msg'],
                        'df_id'     => $pfa_list['id'],
                        'code'      => $pfa_list['code'],
                        'df_name'   => $pfa_list['title'],
                    ];
                    $this->changeStatus($v['id'], $result['status'], $data, '', $orderId);
                }
            }
        }
        if($success == 0) {
            showError('查询失败！');
        } else {
            showSuccess('查询成功,请在页面刷新后查看订单状态！');
        }
    }

    //凭证查询
    public function voucher(){
        //https://popen.yunpay.me/Payment_Index_voucher.html?casOrdNo=P2025042311495780197695882
        $orderid = I('request.casOrdNo', '', 'string');
        if (!$orderid) {
            $this->showmessage("缺少参数");
        }
        $info = $this->findPayoutBySystemOrderId($orderid);
        // if(!$info['three_orderid']){
        //     echo '请联系客服获取!';
        //     return;
        // } 
        if($info['status'] == 2 || $info['status'] == 3){
            if($info['df_id'] == 37){
                if(strtotime($info['cldatetime']) > strtotime('2025-10-09 19:00:00')){
                    $voucherrData = [
                        'status'=>'Successful',
                        'amount'=>sprintf('%.2f', $info['tkmoney']),
                        'channel_name'=>$info['additional'],
                        'accountName'=>$info['bankfullname'],
                        'accountNumber'=>$info['banknumber'],
                        'type'=>$info['type'],
                        'reference_no'=>$info['billno'],
                        'cldatetime'=>$info['cldatetime'],
                    ];
                }else{
                    echo '请联系客服获取!';
                    return;
                }
            }else{
                $where['id'] = $info['df_id'];
                $pfa_list = M('PayForAnother')->where($where)->find();
                
                $voucherrData = R('Payment/'.$pfa_list['code'].'/PaymentVoucher', [$info, $pfa_list]);
            }
            if($voucherrData === false){
                echo '请联系客服获取!';
                return;
            } 
            $this->assign('list', $voucherrData);
		    $this->display("Public/form");
        }
    }
}

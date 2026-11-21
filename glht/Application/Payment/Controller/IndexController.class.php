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
        //判断是否登录
        isLogin();
        //验证传来的数据
        $post_data = verifyData($this->verify_data_);
        //获取要操作的订单id
        $post_data['id'] = explode(',', rtrim($post_data['id'], ',') );

        //根据操作查询不同状态的订单
        if ($post_data['opt'] == 'exec') {
            // status 是 ENUM，按字符串匹配状态值。
            $status = ['eq', '0'];
        } else {
            $status = ['in', ['1', '4']];
        }
        $where = ['id'=>['in', $post_data['id']], 'status'=>$status];

        $wttk_lists = [];
        $Wttklistmodel = D('Wttklist');
        $tables = $Wttklistmodel->getTables();
        foreach ($tables as $v){
            $wttk_lists = $Wttklistmodel->table($v)->master(true)->where($where)->select();
            if(!empty($wttk_lists)){
                $tableName = $v;
                break;
            }
        }
        if (empty($wttk_lists)) {
            $message = '未找到符合当前操作状态的代付订单，请刷新列表并核对订单状态。';
            if ($post_data['opt'] == 'exec') {
                session('admin_submit_df', null);
                $this->ajaxReturn(['status' => 0, 'msg' => $message]);
            }
            showError($message);
        }

        $post_data['code'] = $post_data['opt'] == 'exec'?$post_data['code']:$wttk_lists[0]['df_id'];
        //获取要代付的通道信息
        $pfa_list = $this->findPaymentType($post_data['code']);

        //检查代付金额与用户金额是否相同
        //$this->checkMoney($wttk_lists['userid'] , $wttk_lists['money']);

        //判断代付通道的文件是否存在
        $code = $pfa_list['code'];
//        echo $code;die;
        $code || showError('代付渠道不存在！');
        $file = APP_PATH . 'Payment/Controller/' . $code . 'Controller.class.php';
        is_file($file) || showError('代付渠道不存在！');
        //循环存在代付通道的文件限制一次只能操作15条数据
        $opt = ucfirst( $post_data['opt']);
        //解锁锁定时间超过5分钟的代付（提交失败导致不解锁的）
        $expire_time = time()-300;

        $Wttklistmodel->table($tableName)
            ->where(['df_lock' => 1, 'status' => ['eq', '0'], 'lock_time' => [['gt', 0], ['lt', $expire_time]]])
            ->setField('df_lock', 0);
        if( count($wttk_lists)<= 15){
            $fp = fopen($file, "r");
            $attemptedChannelRequest = false;
            $requiresChannelCheck = false;
            foreach($wttk_lists as $k => $v){
                try {
                    //开启文件锁防止多人操作重复提交
                    if (flock($fp, LOCK_EX)) {
                        if ($opt == 'Exec') {
                            //加锁防止重复提交
                            $res = $Wttklistmodel->table($tableName)
                                ->where(['id' => $v['id'], 'status' => ['eq', '0'], 'df_lock' => 0])
                                ->save(['df_lock' => 1, 'lock_time' => time()]);
                            if (!$res) {
                                Log::record("ID：".$v['id']."加锁失败", Log::INFO);
                                continue;
                            }
                        }
                        $v['money'] = round($v['money'], 2);
                        $attemptedChannelRequest = true;
                        $result = R('Payment/' . $code . '/Payment' . $opt, [$v, $pfa_list]);
                        if ($result == FALSE) {
                            if ($opt == 'Exec') {
                                $Wttklistmodel->table($tableName)->where(['id' => $v['id']])->setField('df_lock', 0);
                            }
                            Log::record("ID：".$v['id']."服务器请求失败", Log::INFO);
                        }
                        if (is_array($result) && in_array((string) ($result['status'] ?? ''), ['1', '2', '3'], true)) {
                            $cost = $pfa_list['rate_type'] ? bcmul($v['tkmoney'], $pfa_list['cost_rate'], 4) : $pfa_list['cost_rate'];
                            $data = [
                                'memo' => $result['msg'] ?? '',
                                'df_id' => $pfa_list['id'],
                                'code' => $pfa_list['code'],
                                'df_name' => $pfa_list['title'],
                                'channel_mch_id' => $pfa_list['mch_id'],
                                'cost_rate' => $pfa_list['cost_rate'],
                                'cost' => $cost,
                                'rate_type' => $pfa_list['rate_type'],
                            ];
                            if (!$this->changeStatus($v['id'], $result['status'], $data, $tableName)) {
                                $requiresChannelCheck = true;
                                Log::record("ID：" . $v['id'] . "上游结果未写入订单", Log::INFO);
                            }
                        } else {
                            $requiresChannelCheck = true;
                            Log::record("ID：" . $v['id'] . "上游结果未确认", Log::INFO);
                        }
                    }
                    if ($opt == 'Exec') {
                        $Wttklistmodel->table($tableName)->where(['id' => $v['id']])->setField('df_lock', 0);
                    }
                    flock($fp, LOCK_UN);
                } catch (\Exception $e) {
                    $requiresChannelCheck = true;
                    if ($opt == 'Exec') {
                        $Wttklistmodel->table($tableName)->where(['id' => $v['id']])->setField('df_lock', 0);
                    }
                    Log::record("ID：".$v['id']."捕获异常：".$e->getMessage(), Log::INFO);
                }
            }
            fclose($fp);
            if ($requiresChannelCheck) {
                $message = '部分订单结果未确认，请先在原渠道查单，避免重复提交。';
                if ($opt == 'Exec') {
                    session('admin_submit_df', null);
                    $this->ajaxReturn(['status' => 0, 'msg' => $message]);
                }
                showError($message);
            }
            if($opt == 'Query') {
                showSuccess($result['msg']);
            } else {
                if (!$attemptedChannelRequest) {
                    session('admin_submit_df', null);
                    $this->ajaxReturn(['status' => 0, 'msg' => '未提交代付，请刷新列表并核对订单状态。']);
                }
                showSuccess('请求已处理，请刷新查看代付状态。');
            }
            exit;
        }
        if($opt == 'Exec') {
            session('admin_submit_df', null);
        }
        showError('只能同时请求15条代付数据！');
    }

    //定时任务-查询上游代付订单
    public function evenQuery(){
        $where = ['status' => ['eq', '1']];
        $tableName ='';
        $Wttklistmodel = D('Wttklist');
        $tables = $Wttklistmodel->getTables();
        foreach ($tables as $v){
            $wttk_lists = $Wttklistmodel->table($v)->where($where)->select();
            if(!empty($wttk_lists)){
                $tableName = $v;
                break;
            }
        }
        if (empty($wttk_lists)) {
            return;
        }
        foreach($wttk_lists as $k => $v){
            $file = APP_PATH . 'Payment/Controller/' . $v['code'] . 'Controller.class.php';
            if( is_file($file) ){
                $pfa_list = $this->findPaymentType($v['df_id']);
                $result = R('Payment/'.$v['code'].'/PaymentQuery', [$v, $pfa_list]);
                $result!==FALSE || showError('服务器请求失败！');
                if (is_array($result) && in_array((string) ($result['status'] ?? ''), ['1', '2', '3'], true)) {
                    $data = [
                        'memo'      => $result['msg'] ?? '',
                        'df_id'     => $pfa_list['id'],
                        'code'      => $pfa_list['code'],
                        'df_name'   => $pfa_list['title'],
                    ];
                    $this->changeStatus($v['id'], $result['status'], $data, $tableName);
                }
            }
            sleep(3);
        }
    }

    //批量查询代付订单状态
    public function batchQuery(){
        //判断是否登录
        isLogin();
        $id = I('post.id', '');
        //获取要查询的订单id
        $id = explode(',', rtrim($id, ',') );
        if(empty($id)) {
            showError('请选择订单！');
        }
        $where['id'] = ['in', $id];

        $tableName ='';
        $Wttklistmodel = D('Wttklist');
        $tables = $Wttklistmodel->getTables();
        foreach ($tables as $v){
            $wttk_lists = $Wttklistmodel->table($v)->where($where)->select();
            if(!empty($wttk_lists)){
                $tableName = $v;
                break;
            }
        }
        if (empty($wttk_lists)) {
            showError('未找到可查询的代付订单！');
        }
        $success = 0;
        foreach($wttk_lists as $k => $v){
            if($v['status'] != 1 && $v['status'] != 4) {
                continue;
            }
            $file = APP_PATH . 'Payment/Controller/' . $v['code'] . 'Controller.class.php';
            if( file_exists($file) ){
                $pfa_list = M('PayForAnother')->where(['id'=>$v['df_id']])->find();
                if(empty($pfa_list)) {
                    continue;
                }
                if($v['additional']) {
                    $v['additional'] = json_decode($v['additional'],true);
                }
                $result = R('Payment/'.$v['code'].'/PaymentQuery', [$v, $pfa_list]);
                if(FALSE === $result) {
                    continue;
                } else {
                    if (is_array($result) && in_array((string) ($result['status'] ?? ''), ['1', '2', '3'], true)) {
                        $data = [
                            'memo'      => $result['msg'] ?? '',
                            'df_id'     => $pfa_list['id'],
                            'code'      => $pfa_list['code'],
                            'df_name'   => $pfa_list['title'],
                        ];
                        if ($this->changeStatus($v['id'], $result['status'], $data, $tableName)) {
                            $success++;
                        }
                    }
                }
            } else {
                continue;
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
        $Wttklistmodel = D('Wttklist');
        $date = date('Ymd',strtotime(substr($orderid, 1, 8)));  //获取订单日期
        $tableName = $Wttklistmodel->getRealTableName($date);
        $info = $Wttklistmodel->table($tableName)->where(['orderid' => $orderid])->find();
        // if(!$info['three_orderid']){
        //     echo '请联系客服获取!';
        //     return;
        // }
        if($info['status'] == 2 || $info['status'] == 3){
            if($info['billno'] && $info['additional']){
                $voucherrData = [
                    'status'=>'Successful',
                    "amount" => sprintf("%.2f", $info['tkmoney']),
                    "channelName" => $info['additional'],
                    "accountName" => $info['bankfullname'],
                    "accountNumber" => $info['banknumber'],
                    "type" => $info['type'],
                    "referenceNo" => $info['billno'],
                    "cldatetime" => $info['cldatetime'],
                ];
            }else{
                $where['id'] = $info['df_id'];
                $pfa_list = M('PayForAnother')->where($where)->find();

                $voucherrData = R('Payment/'.$pfa_list['code'].'/PaymentVoucher', [$info, $pfa_list]);
            }
            if(empty($voucherrData)){
                echo '请联系客服获取!';
                return;
            }
            $this->assign('list', $voucherrData);
            $this->display("Public/form");
        }else{
            echo '订单状态异常，请联系客服!';
            return;
        }
    }
}

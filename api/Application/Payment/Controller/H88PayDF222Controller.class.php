<?php

namespace Payment\Controller;

class H88PayDF222Controller extends PaymentController
{
    private $code = '';
    
    private $bankCode = [
        'lazada' => 'ALIP',
        'allbank' => 'ALB',
        'aub' => 'AUB',
        'bangkomabuhay' => 'BMB',
        'bankofchina' => 'BC',
        'bankofcommerce' => 'BOC',
        'bpi' => 'BPI',
        'bpibanko' => 'BPIS',
        'bdo' => 'BDONP',
        'binangonan' => 'BRB',
        'camalig' => 'CGB',
        'cantilan' => 'CLB',
        'cardbank' => 'CB',
        'sme' => 'ISO',
        'cebuanal' => 'CBLB',
        'chinabanksavings' => 'CBS',
        'chinabank' => 'CBP',
        'cimb.' => 'CPI',
        'cisbayad' => 'CCI',
        'cisbayad' => 'CSB',
        'ctbc' => 'CTBC',
        'dbp' => 'DBP',
        'dumaguetebankx' => 'DCI',
        'dungganon' => 'DBI',
        'eastwest' => 'EWB',
        'eastwest_rural' => 'EWR',
        'easypay' => 'EPGM',
        'equicom' => 'EQB',
        'gcash' => 'GCash',
        'gotyme' => 'GTB',
        'grabpay' => 'GOTY',
        'iremit' => 'IRE',
        'infoserve' => 'ISNL',
        'isla' => 'ISL',
        'landbank' => 'LAND',
        'legazpi' => 'LSB',
        'malayan' => 'MBS',
        'marcopay' => 'MCP',
        'maybank' => 'MPI',
        'mcb' => 'MCC',
        'netbank' => 'NET',
        'omnipay' => 'OP',
        'ownb' => 'OBT',
        'palawanpay' => 'PP',
        'partnerrb' => 'PAR',
        'PayMongo' => 'PMP',
        'veterans' => 'PVB',
        'philtrust' => 'PTB',
        'producers' => 'PB',
        'queenbank' => 'QCB',
        'quezonbank' => 'QRB',
        'rcbc' => 'RCBC',
        'robinsons' => 'RBN',
        'speedypay' => 'SPP',
        'standard_chartered' => 'SCB',
        'sterling' => 'SBA',
        'sunsavings' => 'SSB',
        'tayocash' => 'TYC',
        'tonik' => 'TDB',
        'traxionpay' => 'TPI',
        'ucpb' => 'USB',
        'unionbank' => 'UBP',
        'uniondigital' => 'UDB',
        'UNO' => 'UNOB',
        'ussc' => 'USS',
        'wealth' => 'WEB',
        'mayabank' => 'MBI',
        // 'Maya / Paymaya Philippines, Inc.' => 'PAPH',
    ];

    public function __construct()
    {
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }

    //代付提交
    public function PaymentExec($data, $config)
    {
        if($data['type']=='Gcash'){
            $bank_code = 'GCASH';
        } elseif ($data['type']=='Maya'){
            $bank_code = 'MAYA';
        } elseif ($data['type'] == 'Bank'){
            foreach ($this->bankCode as $k => $v) {
                if ($k == $data['bankname']) {
                    $bank_code = $v;
                }
            }
            if (!$bank_code) {
                return ['status' => 3, 'msg' => '该银行不支持！'];
            }
            
            // if($data['bankname'] === 'gotyme'){
            //     $bank_code = 'GTB';
            // }elseif($data['bankname'] === 'bdo'){
            //     $bank_code = 'BDONP';
            // }else {
            //     $return = ['status' => 3, 'msg' => '支付类型错误'];
            //     return $return;
            // }
        } else {
            $return = ['status' => 3, 'msg' => '支付类型错误'];
            return $return;
        }
        $post_data = array(
            "merchant_id" => $config['mch_id'], //商户号
            "order_no" => $data['orderid'], //订单号
            'bank_code' =>$bank_code,
            "bank_number" => $data['banknumber'],    //账号
            "amount" => $data['money'],  //提现金额
            "notify_url" => 'https://' . C('NOTIFY_DOMAIN') . "/Payment_" . $this->code . "_notifyurl.html",      //异步通知地址
            "realname" => $data['bankfullname'],  //户名
        );
        $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
        log_place_order($this->code, $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $data['orderid'] . "----提交地址", $config['exec_gateway']);    //日志
        
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_data($config['exec_gateway'], $post_data);
        $result = json_decode($returnContent, true);
        // if($data['userid'] == 2){
            try{
                
                $redis = $this->redis_connect();
                $userdfpost = $redis->get('userdfpost_' . $data['out_trade_no']);
                $userdfpost = json_decode($userdfpost,true);
                
                logApiAddPayment('下游商户提交YunPay', __METHOD__, $data['orderid'], $data['out_trade_no'], '/', $userdfpost, [], '0', '0', '1', '2');
                
                // 结束并输出执行时间
                $endTime = microtime(TRUE);
                $doTime = floor(($endTime-$beginTime)*1000);
                logApiAddPayment('YunPay订单提交三方H88Pay', __METHOD__, $data['orderid'], $data['out_trade_no'], $config['exec_gateway'], $post_data, $result, $doTime, '0', '1', '2');
            }catch (\Exception $e) {
                // var_dump($e);
            }
        // }
        log_place_order($this->code, $data['orderid'] . "----返回", json_encode($result, JSON_UNESCAPED_UNICODE));    //日志

        // log_place_order($this->code, $data['orderid'] . "----状态：", $result['status']);    //日志
        if($result['status'] === 1){
            //保存第三方订单号
            // $orderid = $data['orderid'];
            // $Wttklistmodel = D('Wttklist');
            // $date = date('Ymd',strtotime(substr($orderid, 1, 8)));  //获取订单日期
            // $tableName = $Wttklistmodel->getRealTableName($date);
            // $re_save = $Wttklistmodel->table($tableName)->where(['orderid' => $orderid])->save(['three_orderid'=>$result['order_no']]);
            // $return = ['status' => 2, 'msg' => '代付成功'];
            $return = ['status' => 1, 'msg' => '申请正常'];
        }elseif($result['status'] === 0){
            $return = ['status' => 3, 'msg' => $result['info']];
        }else{
            $return = ['status' => 0, 'msg' => $result['info']];
        }
        return $return;
    }

    public function notifyurl()
    {
        $re_data = $_REQUEST;
        //获取报文信息
        $orderid = $re_data['order_no'];
        //log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", json_encode($_REQUEST, JSON_UNESCAPED_UNICODE));    //日志
        
        $tableName ='';
        $Wttklistmodel = D('Wttklist');
        $date = date('Ymd',strtotime(substr($orderid, 1, 8)));  //获取订单日期
        $tableName = $Wttklistmodel->getRealTableName($date);
        $Order = $Wttklistmodel->table($tableName)->where(['orderid' => $orderid])->find();
        
        // $Order = $this->selectOrder(['orderid' => $orderid]);
        if (!$Order) {
            log_place_order($this->code . '_notifyurl', $orderid . '----没有查询到Order！ ', $orderid);
            exit;
        }
        
        $config = M('pay_for_another')->where(['code' => $this->code,'id'=>$Order['df_id']])->find();
        //验证IP白名单
        if (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR']) {
            $ip = $_SERVER['REMOTE_ADDR'];
        } else {
            $ip = getRealIp();
        }
        $check_re = checkNotifyurlIp($ip, $config['notifyip']);
        if ($check_re !== true) {
            log_place_order($this->code . '_notifyurl', $orderid . "----IP异常", $ip.'==='.$config['notifyip']);    //日志
            $json_result = "IP异常:" . $ip.'==='.$config['notifyip'];
            try{
                logApiAddNotify($orderid, 1, $re_data, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }

        $sign = $this->get_sign($re_data, $config['signkey']);
        if ($sign === $re_data["sign"]) {
            if ($re_data['state'] == "2") {     //订单状态 0审核中，1出款中，2出款成功，-1出款确认中，-2出款失败，-3冲正
                //代付成功 更改代付状态 完善代付逻辑
                $data = [
                    'memo' => '代付成功',
                ];
                $this->changeStatus($Order['id'], 2, $data, $tableName);
                // $this->handle($Order['id'], 2, $data, $tableName);
                log_place_order($this->code . '_notifyurl', $orderid, "----代付成功");    //日志
                $json_result = "success";
            } elseif ($re_data['state'] == "-2" || $re_data['state'] == "-3") {
                //代付失败
                $data = [
                    'memo' => '代付失败-' . $re_data['remark'],
                ];
                $this->changeStatus($Order['id'], 3, $data, $tableName);
                // $this->handle($Order['id'], 3, $data, $tableName);
                log_place_order($this->code . '_notifyurl', $orderid, "----代付失败");    //日志
                $json_result = "success";
            }
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . '----签名错误: ', $sign);
            $json_result = "签名错误";
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 1, $re_data, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }

    //代付订单查询
    public function PaymentQuery($data, $config)
    {
        $post_data = [
            'merchant_id' => $config['mch_id'],
            'order_no' => $data['orderid'],
        ];
        $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        $returnContent = $this->http_post_data($config['query_gateway'], $post_data);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----返回", $returnContent);    //日志
        $result = json_decode($returnContent, true);
        if ($result['status'] === 1) {
            switch ($result['data']['state']) {       //0待审核，1出款中，2出款成功，-1出款确认中，-2出款失败  
                case 0:
                case 1:
                    $return = ['status' => 1, 'msg' => '处理中'];
                    break;
                case 2:
                    $return = ['status' => 2, 'msg' => '成功'];
                    break;
                case -2:
                    $return = ['status' => 3, 'msg' => $result['info'],'remark' => $result['info']];
                    break;
            }
        } else {
            $return = ['status' => 7, 'msg' => "查询接口失败:".$result['code']];
        }
        return $return;
    }
    
    
    //账户余额查询
    public function queryBalance()
    {
        if (IS_AJAX) {
            $config = M('pay_for_another')->where(['code' => $this->code])->find();
            $post_data = array(
                "merchant_id" => $config['mch_id'], //商户号
                "time" => time(),
            );
            $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
            log_place_order($this->code . '_queryBalance', "提交", json_encode($post_data));    //日志
            $returnContent = $this->http_post_data($config['serverreturn'], $post_data);
            log_place_order($this->code . '_queryBalance', "返回", $returnContent);    //日志
            $result = json_decode($returnContent, true);
            if($result['status'] === 1){
                $balance = $result['data']['balance'];  //总金额
                $html = <<<AAA
    <!-- CSS goes in the document HEAD or added to your external stylesheet -->
    <style type="text/css">
    table.hovertable {width: 200px;font-family: verdana,arial,sans-serif;font-size:11px;color:#333333;border-width: 1px;border-color: #999999;border-collapse: collapse;}
    table.hovertable th {background-color:#c3dde0;border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
    table.hovertable tr {background-color:#f5f5f5;}
    table.hovertable td {border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
    </style>
    <table class="hovertable">
    <tr><th>说明</th><th>值</th></tr>
    <tr onmouseout="this.style.backgroundColor='#f5f5f5';" onmouseover="this.style.backgroundColor='#009688';"><td>可用金额</td><td><b>$balance </b></td></tr>
    </table>
AAA;
                $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
            }
            
        }
    }
    
    //账户余额查询
    public function queryBalance2($config)
    {
        $post_data = array(
                "merchant_id" => $config['mch_id'], //商户号
                "time" => time(),
            );
        $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
        log_place_order($this->code . '_queryBalance2', "提交", json_encode($post_data));    //日志
        $returnContent = $this->http_post_data($config['serverreturn'], $post_data);
        log_place_order($this->code . '_queryBalance2', "返回", $returnContent);    //日志
        $result = json_decode($returnContent, true);
        if($result['status'] === 1){
            $result_data['resultCode'] = "0";
            $result_data['balance'] = $result['data']['balance'];
        }
        return $result_data;
    }
    
    // public function PaymentVoucher($data, $config){
    //     if(isset($data['three_orderid'])){
    //         $post_data = [
    //             'custId' => $config['mch_id'],
    //             'appId' => $config['appid'],
    //             // 'order' => $data['three_orderid'],
    //             'order' => $data['orderid'],
    //         ];
    //         $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
    //         log_place_order($this->code . '_PaymentVoucher', $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
    //         $returnContent = $this->http_post_data('https://phlapi.newwinpay.site/br/voucherData.json', $post_data);
    //         log_place_order($this->code . '_PaymentVoucher', $data['orderid'] . "----返回", $returnContent);    //日志
    //         $result = json_decode($returnContent, true);
        
    //         // $redata = json_decode(file_get_contents('https://api.winpay.site/payment/br/voucherData.webapp?casOrdNo=' . $data['three_orderid']),true);
    //         log_place_order($this->code . '_PaymentVoucher', $data['three_orderid'] . "----返回",  json_encode($result, JSON_UNESCAPED_UNICODE));    //日志
    //         if(!empty($result) && $result['code'] === '000000'){
    //             return  $result;
    //         }else{
    //             return false;
    //         }
    //     }else{
    //         return false;
    //     }
        
    // }

    //发送post请求，提交data字符串
    private function http_post_data($url, $postData)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        $response = curl_exec($ch);
//        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $response;
    }


    /**
     * 签名算法
     * @param $data         请求数据
     * @param $md5Key       md5秘钥
     */
    private function get_sign($param, $key)
    {
        $signPars = "";
        ksort($param);
        $param['key'] = $key;
        foreach ($param as $k => $v) {
            if ("" != $v && "sign" != $k) {
                $signPars .= $k . "=" . $v . "&";
            }
        }
        $sign =md5(rtrim($signPars,'&'));
        // log_place_order($this->code, $orderid . "----签名", rtrim($signPars,'&'));    //日志
        return $sign; //最终的签名

    }
}

<?php

namespace Payment\Controller;

class ShiJiePayDFController extends PaymentController
{
    private $code = '';
    private $bankCodeArr = [
        'allbank' => 'GW_ALB',          // AllBank (A Thrift Bank), Inc.
        'bangkomabuhay' => 'GW_BMB',    // Bangko Mabuhay
        'bankofchina' => 'GW_BCH',      // Bank of China
        'bankofcommerce' => 'GW_BOC',    // Bank of Commerce
        'bpibanko' => 'GW_BGB',         // BanKo, A subsidiary of BPI
        'bdo' => 'GW_ONB',              // BDO Network Bank
        'binangonan' => 'BIU',          // Binangonan Rural Bank (BRBDigital)
        'camalig' => 'GW_CMG',          // Camalig Bank
        'cantilan' => 'GW_CBI',         // Cantilan Bank
        'sme' => 'GW_SME',              // CARD SME Bank
        'cebuanal' => 'GW_CLB',         // Cebuana Lhuillier Bank/ Cebuana Xpress
        'chinabanksavings' => 'cbs',    // China Bank Savings
        'cisbayad' => 'GW_CIS',         // CIS Bayad Center/ Bayad
        'dbp' => 'GW_DBP',              // Development Bank of the Philippines
        'gotyme' => 'GW_GOT',           // GoTyme Bank
        'grabpay' => 'GW_GBY',          // GrabPay
        'iremit' => 'GW_IRI',           // I-Remit/iCASH
        'infoserve' => 'GW_IEM',        // Infoserve / Nationlink
        'legazpi' => 'GW_LSB',          // Legazpi Savings Bank
        'metrobank' => 'mb',            // Metrobank
        'mcb' => 'GW_MCB',              // Mindanao Consolidated CoopBank
        'netbank' => 'GW_NBK',          // NetBank
        'omnipay' => 'GW_OPI',          // Omnipay, Inc.
        'ownb' => 'OWNB',               // Own Bank
        'palawanpay' => 'GW_PPS',       // PalawanPay
        'partnerrb' => 'GW_PAR',        // Partner Rural Bank (Cotabato), Inc.
        'pdax' => 'GW_PDX',             // PDAX
        'queenbank' => 'GW_QCB',        // Queenbank
        'quezonbank' => 'GW_QRB',       // Quezon Capital Rural Bank
        'rcbc' => 'GW_RCI',             // RCBC / Diskartech
        'seabank' => 'GW_SEA',          // Seabank
        'shopeepay' => 'GW_SPP',        // ShopeePay
        'standard_chartered' => 'GW_SCB', // Standard Chartered Bank
        'starpay' => 'GW_SPY',          // Starpay
        'tayocash' => 'GW_TCI',         // TayoCash
        'tonik' => 'GW_TDB',            // Tonik Bank
        'traxionpay' => 'GW_TPI',      // TraxionPay/ DigiCOOP/ COOPNET
        'ucpb' => 'GW_USB',             // UCPB Savings Bank
        'unionbank' => 'GW_UBP',        // Union Bank of the Philippines
        'uniondigital' => 'GW_UDB',     // UnionDigital Bank
        'UNO' => 'GW_UNO',              // UNOBank
        'mayabank' => 'GW_MYA',         // Maya Bank
        'philtrust' => 'GW_PTC',        // PhilTrust Bank
        'psbank' => 'GW_PSB',           // PSBank
        'veterans' => 'GW_PVB',         // Philippine Veterans Bank
        'pnb' => 'GW_PNB',              // PNB
        'cimb' => 'GW_CPI',             // CIMB Bank Philippines
        'chinabank' => 'GW_CBC',        // China Bank
        'eastwest' => 'GW_EWB',         // EastWest Bank
        'eastwest_rural' => 'GW_EWR',   // Komo/ EastWest Rural Bank
        'security' => 'GW_SEC',         // Security Bank
        'sterling' => 'GW_SBA',         // Sterling Bank of Asia
        'robinsons' => 'GW_RBN',        // Robinsons Bank
        'pbcom' => 'GW_PBC',            // PBCOM
        'sunsavings' => 'GW_SSB',       // Sun Savings Bank
        'speedypay' => 'GW_SPI',        // SpeedyPay
        'malayan' => 'GW_MSB',          // Malayan Bank Savings
        'maybank' => 'GW_MPI',          // Maybank
        'dumaguetebankx' => 'DCDE',     // Dumaguete Bank
        'dungganon' => 'GW_DBI',        // Dungganon Bank
        'landbank' => 'GW_LBP',         // LANDBANK / OFBank
        'guinobatan' => 'GW_RBG',       // Asenso
        'ctbc' => 'GW_CCB',             // CTBC Bank (Philippines) Corp.
        'equicom' => 'GW_EQB',          // Equicom Savings Bank
        'isla' => 'GW_IBI',             // ISLABANK
        'zybi' => 'GW_ZTI',             // JuanCash
        'cardbank' => 'GW_CRD',         // CARD Bank
        'bpi' => 'GW_BPI',              // BPI
        'bdouni' => 'GW_BDO',           // BDO Bank
        'wealth' => 'GW_WDB',           // Wealth Bank
        'ussc' => 'GW_UMS',             // USSC
        'lazada' => 'GW_APY',           // Lazada Wallet (Alipay Ph.)
        'bananapay' => 'BFB',           // BananaPay
        'producers' => 'GW_PRB',        // Producers Savings Bank Corporation
        'aub' => 'GW_AUB',              // Asia United Bank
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
            $bank_code = 'GCash';
        } elseif ($data['type']=='Maya'){
            $bank_code = 'maya';
        } elseif ($data['type'] == 'Bank'){
            foreach ($this->bankCodeArr as $k => $v) {
                if ($k == $data['bankname']) {
                    $bank_code = $v;
                }
            }
            if (!$bank_code) {
                return ['status' => 3, 'msg' => '该银行不支持！'];
            }
        } else {
            $return = ['status' => 3, 'msg' => '支付类型错误'];
            return $return;
        }
        $post_data = array(
            "mchId" => $config['mch_id'], //商户号
            "mchOrderId" => $data['orderid'], //订单号
            "walletType" => "APY001",
            "bankCode" => $bank_code,  //户名
            "bankOwner" => $data['bankfullname'],  //户名
            "bankAccount" => $data['banknumber'],    //账号
            "amount" => sprintf('%.2f', $data['money']),  //提现金额
            "notifyUrl" => 'https://' . C('NOTIFY_DOMAIN') . "/Payment_" . $this->code . "_notifyurl.html",      //异步通知地址
        );
        $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
        log_place_order($this->code, $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $data['orderid'] . "----提交地址", $config['exec_gateway']);    //日志
        
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_json($config['exec_gateway'], $post_data);
        $result = json_decode($returnContent, true);
        // if($data['userid'] == 2){
            try{
                
                $redis = $this->redis_connect();
                $userdfpost = $redis->get('userdfpost_' . $data['out_trade_no']);
                $userdfpost = json_decode($userdfpost,true);
                
                logApiAddPayment('商户提交', __METHOD__, $data['orderid'], $data['out_trade_no'], '/', $userdfpost, [], '0', '0', '1', '2');
                
                // 结束并输出执行时间
                $endTime = microtime(TRUE);
                $doTime = floor(($endTime-$beginTime)*1000);
                logApiAddPayment('订单提交三方', __METHOD__, $data['orderid'], $data['out_trade_no'], $config['exec_gateway'], $post_data, $result, $doTime, '0', '1', '2');
            }catch (\Exception $e) {
                // var_dump($e);
            }
        // }
        log_place_order($this->code, $data['orderid'] . "----返回", json_encode($result, JSON_UNESCAPED_UNICODE));    //日志

        // log_place_order($this->code, $data['orderid'] . "----状态：", $result['status']);    //日志
        $failArr = [401,402,403,405,406,407,408,409,410,411,412];

        if($result['code'] === 200){
            //保存第三方订单号
//            $orderid = $data['orderid'];
//            $Wttklistmodel = D('Wttklist');
//            $date = date('Ymd',strtotime(substr($orderid, 1, 8)));  //获取订单日期
//            $tableName = $Wttklistmodel->getRealTableName($date);
//            $re_save = $Wttklistmodel->table($tableName)->where(['orderid' => $orderid])->save(['three_orderid'=>$result['order']]);
            $return = ['status' => 1, 'msg' => '申请正常'];
        }elseif(in_array($result['code'], $failArr)){
            $return = ['status' => 3, 'msg' => $result['message']];
        }else{
            $return = ['status' => 0, 'msg' => $result['message']];
        }
        return $return;
    }

    public function notifyurl()
    {
        $re_data = $_REQUEST;
        //获取报文信息
        $orderid = $re_data['mchOrderId'];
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
        if ($this->verifyNotifyIp($config['notifyip'], $orderid) !== true) {
            log_place_order($this->code . '_notifyurl', $orderid . "----IP异常", $this->getClientIp().'==='.$config['notifyip']);    //日志
            $json_result = "IP异常:" . $this->getClientIp().'==='.$config['notifyip'];
            try{
                logApiAddNotify($orderid, 1, $re_data, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }

        $sign = $this->get_sign($re_data, $config['signkey']);
        if ($sign === $re_data["sign"]) {
            if ($re_data['isPaid'] === 1) {     //支付状态，0=未支付，1=已支付，2=支付失败
                //代付成功 更改代付状态 完善代付逻辑
                $data = [
                    'memo' => '代付成功',
                ];
                $this->changeStatus($Order['id'], 2, $data, $tableName);
                // $this->handle($Order['id'], 2, $data, $tableName);
                log_place_order($this->code . '_notifyurl', $orderid, "----代付成功");    //日志
            } elseif ($re_data['isPaid'] === 2) {
                //代付失败
                $data = [
                    'memo' => '代付失败-' . $re_data['msg'],
                ];
                $this->changeStatus($Order['id'], 3, $data, $tableName);
                // $this->handle($Order['id'], 3, $data, $tableName);
                log_place_order($this->code . '_notifyurl', $orderid, "----代付失败");    //日志
            }
            $json_result = "success";
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . '----签名错误: ', $sign);
            $json_result = "fail";
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 1, $_REQUEST, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }
    
    //账户余额查询
    public function queryBalance()
    {
        if (IS_AJAX) {
            $config = M('pay_for_another')->where(['code' => $this->code])->find();
            $post_data = array(
                "mchId" => $config['mch_id'], //商户号
            );
            $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
            log_place_order($this->code . '_queryBalance', "提交", json_encode($post_data));    //日志
            $returnContent = $this->http_post_json($config['serverreturn'], $post_data);
            log_place_order($this->code . '_queryBalance', "返回", $returnContent);    //日志
            $result = json_decode($returnContent, true);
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

    //代付订单查询
    public function PaymentQuery($data, $config)
    {
        $post_data = [
            'mchId' => $config['mch_id'],
            'mchOrderId' => $data['orderid'],
        ];
        $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        $returnContent = $this->http_post_json($config['query_gateway'], $post_data);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----返回", $returnContent);    //日志
        $result = json_decode($returnContent, true);
        if ($result['code'] === 200) {
            switch ($result['data']['isPaid']) {       //支付状态：0=未支付，1=已支付，2=支付失败
                case 0:
                    $return = ['status' => 1, 'msg' => '处理中'];
                    break;
                case 1:
                    $return = ['status' => 2, 'msg' => '成功'];
                    break;
                case 2:
                    $return = ['status' => 3, 'msg' => '失败','remark' => $result['message']];
                    break;
            }
        } else {
            $return = ['status' => 7, 'msg' => "查询接口失败:".$result['code']];
        }
        return $return;
    }
    
//    public function PaymentVoucher($data, $config){
//        if(isset($data['three_orderid'])){
//            $post_data = [
//                'custId' => $config['mch_id'],
//                'appId' => $config['appid'],
//                // 'order' => $data['three_orderid'],
//                'order' => $data['orderid'],
//            ];
//            $post_data["sign"] = $this->get_sign($post_data, $config['signkey']);
//            log_place_order($this->code . '_PaymentVoucher', $data['orderid'] . "----提交", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
//            $returnContent = $this->http_post_json('https://phlapi.newwinpay.site/br/voucherData.json', $post_data);
//            log_place_order($this->code . '_PaymentVoucher', $data['orderid'] . "----返回", $returnContent);    //日志
//            $result = json_decode($returnContent, true);
//
//            // $redata = json_decode(file_get_contents('https://api.winpay.site/payment/br/voucherData.webapp?casOrdNo=' . $data['three_orderid']),true);
//            log_place_order($this->code . '_PaymentVoucher', $data['three_orderid'] . "----返回",  json_encode($result, JSON_UNESCAPED_UNICODE));    //日志
//            if(!empty($result) && $result['code'] === '000000'){
//                return  $result;
//            }else{
//                return false;
//            }
//        }else{
//            return false;
//        }
//
//    }

    //发送post请求，提交json字符串
    private function http_post_json($url, $postData, $options = array())
    {
        
        $json = json_encode($postData, JSON_UNESCAPED_UNICODE);
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'Content-Length:'.strlen($json)
            ),
        ));
        $response = curl_exec($curl);
        curl_close($curl);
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
            if ("" != $v && "sign" != $k && "pay_md5sign" != $k) {
                $signPars .= $k . "=" . $v . "&";
            }
        }
        $sign =strtoupper(md5(rtrim($signPars,'&')));
        // log_place_order($this->code, $orderid . "----签名", rtrim($signPars,'&'));    //日志
        return $sign; //最终的签名

    }
}

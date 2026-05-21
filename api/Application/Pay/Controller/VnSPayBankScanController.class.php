<?php

namespace Pay\Controller;

class VnSPayBankScanController extends PayController
{
    private $code = '';

    public function __construct()
    {
        parent::__construct();
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }

    //jazzcash支付
    public function Pay($array)
    {
        $orderid = I("request.pay_orderid", '');
        $body = I('request.pay_productname', '');
        $pay_callbackurl = I('request.pay_callbackurl', '');
        $pay_userName = I('request.pay_userName', '');
        $pay_phone = I('request.pay_phone', '');
        $parameter = [
            'code' => $this->code,
            'title' => '银行扫码--VnSPay',
            'exchange' => 1, // 金额比例
            'gateway' => "",
            'orderid' => '',
            'out_trade_id' => $orderid, //外部订单号
            'channel' => $array,
            'body' => $body,
        ];
        // 订单号，可以为空，如果为空，由系统统一的生成
        $return = $this->orderadd($parameter);
        //如果生成错误，自动跳转错误页面
        $return["status"] == "error" && $this->showmessage($return["errorcontent"]);
        //跳转页面，优先取数据库中的跳转页面
        $_site = ((is_https()) ? 'https' : 'http') . '://' . C("DOMAIN") . '/';
        $site = trim($return['unlockdomain']) ? $return['unlockdomain'] . '/' : $_site;
        
        $native = array(
            'merchantOrderNo' => $return['orderid'],
            'merchantNo' => $return['mch_id'],
            'orderAmount' => sprintf('%.2f', $return['amount']),
            'notifyUrl' => $return["notifyurl"],
            'phone' => $pay_phone?:self::generateVietnamPhoneNumbers(),
            'transactionType' => "0301",
            'bankCode' => "PAY ",
            'payCardNo' => '123456',
            'payName' => $pay_userName?:'U'.randpw(8,'CHAR'),
            'isCashier' => false,
            'timestamp' => time(),
        );
        $native['sign'] = $this->get_sign($native, $return['signkey']);
        
        log_place_order($this->code, $return['orderid'] . "----提交", json_encode($native, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----提交地址", $return['gateway']);    //日志
                
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_json($return['gateway'], $native);
        log_place_order($this->code, $return['orderid'] . "----返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);
        if($ans['code'] === 200){
            $payurl = $site . 'PayPage.html?sid=' . $return['orderid'] . '&amount=' . $return['amount']. '&qrcode=' . $ans['result']['qrCode'];
            $return_arr = [
                'status' => 'success',
                'H5_url' => $payurl,
                'QRcode' => $ans['result']['qrCode'],
                'pay_orderid' => $orderid,
                'out_trade_id' => $return['orderid'],
                'amount' => sprintf('%.2f', $return['amount']),
                'datetime' => date('Y-m-d')
            ];
        }else{
            $return_arr = [
                'status' => 'error',
                'msg' => $ans['message'],
            ];
        }
        if($array['userid'] == 2){
            echo '<script type="text/javascript">window.location.href="' . $payurl . '"</script>';
        }else{
            echo json_encode($return_arr);
        }
        try{
            $redis = $this->redis_connect();
            $userpost = $redis->get('userpost_' . $return['out_trade_id']);
            $userpost = json_decode($userpost,true);
            $forTime = floor((microtime(TRUE)-$userpost['get_time'])*1000);
            logApiAddReceipt('下游商户提交', __METHOD__, $return['orderid'], $return['out_trade_id'], '/', $userpost, $return_arr, $forTime, '0', '1', '2');

            // 结束并输出执行时间
            $endTime = microtime(TRUE);
            $doTime = floor(($endTime-$beginTime)*1000);
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $return['orderid'], $return['out_trade_id'], $return['gateway'], $native, $ans, $doTime, '0', '1', '2');
        }catch (\Exception $e) {
            // var_dump($e);
        }
        exit;
    }

    //异步通知
    public function notifyurl()
    {
        $arrayData = json_decode(file_get_contents('php://input'), true);
        //获取报文信息
        $orderid = $arrayData['data']['merchOrderNo'];
        // log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", json_encode($arrayData, JSON_UNESCAPED_UNICODE));    //日志
        if (!$orderid) return;
        
        
        $result = $arrayData['data'];
        $OrderModel = D('Order');
        $date = date('Ymd',strtotime(substr($orderid, 0, 8)));  //获取订单日期
        $tablename = $OrderModel->getRealTableName($date);

        $orderList = $OrderModel->table($tablename)->where(['pay_orderid' => $orderid])->find();
        if (!$orderList) return;

        //验证IP白名单
        if ($this->verifyIpWhitelist($orderList['channel_id'], $orderid) !== true) {
            log_place_order($this->code . '_notifyurl', $orderid . "----IP异常", $this->getClientIp());    //日志
            $json_result = "IP异常:" . $this->getClientIp();
            try{
                logApiAddNotify($orderid, 0, $arrayData, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }

        $sign = $this->get_sign($result, $orderList['key']);
        if ($sign == $result["sign"]) {
            if($result['orderState'] === "1"){     //订单状态
                $re = $this->EditMoney($orderList['pay_orderid'], $this->code, 0);
                if ($re !== false) {
                    log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "成功");    //日志
                }else{
                    log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "失败");    //日志
                }
            }elseif($result['orderState'] === "8"){     //订单状态
                log_place_order($this->code . '_notifyurl_realPrice', $orderid . "----订单金额异常",$orderList['pay_amount'] . '==' . $result['realPrice']);    //日志
                $json_result = "PriceError:" . $result['realPrice'];
                try{
                    logApiAddNotify($orderid, 0, $arrayData, $json_result);
                }catch (\Exception $e) {
                    // var_dump($e);
                }
            }else{
                log_place_order($this->code . '_notifyurl', $orderid . "----订单状态异常", $result['orderState']);    //日志
            }
            $json_result = 'success';
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . "----签名错误，加密后", $sign);    //日志
            
            $json_result = 'sign error';
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 0, $arrayData, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }

    //发送post请求，提交json字符串
    private function http_post_json($url, $postData)
    {
        $sign = $postData['sign'];
        unset($postData['sign']);
        
        $json = json_encode($postData, JSON_UNESCAPED_UNICODE);
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => array(
                'X-Authorization-Signature:' . $sign,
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
        foreach ($param as $k => $v) {
            if ("" != $v && "sign" != $k) {
                $signPars .= $k . "=" . $v . "&";
            }
        }
        $sign = strtoupper(md5(rtrim($signPars,'&') . $key));
         log_place_order($this->code, "----签名", rtrim($signPars,'&'));    //日志
        return $sign; //最终的签名
    }

    /**
     * 生成随机越南手机号码
     * 越南手机号格式：以 03x, 05x, 07x, 08x, 09x 开头，共10位
     *
     * @param int $count 生成数量
     * @return array
     */
    private function generateVietnamPhoneNumbers($count = 10): array
    {
        $prefixes = ['03', '05', '07', '08', '09'];
        $numbers = [];
        for ($i = 0; $i < $count; $i++) {
            $prefix = $prefixes[array_rand($prefixes)];
            $randomPart = '';
            for ($j = 0; $j < 8; $j++) {
                $randomPart .= random_int(0, 9);
            }
            $numbers[] = $prefix . $randomPart;
        }
        return $numbers;
    }
}

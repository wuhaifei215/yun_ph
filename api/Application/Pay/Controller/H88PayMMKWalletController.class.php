<?php

namespace Pay\Controller;

abstract class H88PayMMKWalletController extends PayController
{
    // 由缅甸钱包通道指定上游类型和显示名称。
    protected const PAY_TYPE = 0;
    protected const CHANNEL_TITLE = '';

    private $code = '';
    private $query_url='https://pay.h88pay.com/pay/order/trade';

    public function __construct()
    {
        parent::__construct();
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', get_class($this), $matches);
        $this->code = $matches[1];
    }

    //支付
    public function Pay($array)
    {
        $orderid = I("request.pay_orderid", '');
        $body = I('request.pay_productname', '');
        $pay_callbackurl = I('request.pay_callbackurl', '');
        $parameter = [
            'code' => $this->code,
            'title' => static::CHANNEL_TITLE,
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
            'merchant_id' => $return['mch_id'],
            'order_no' => $return['orderid'],
            'pay_type' => static::PAY_TYPE,
            'amount' => sprintf('%.2f', $return['amount']), 
            'notify_url' => $return["notifyurl"],
            'return_type' => "json",        //返回类型，默认为表单提交，传值json,接口返回pay_url,传info,系统将返回支付信息，商户需自行处理(如需使用info请联系平台管理员)  
        );
        $native['sign'] = $this->sign($native, $return['signkey']);
        log_place_order($this->code, $return['orderid'] . "----提交", json_encode($native, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----提交地址", $return['gateway']);    //日志
                
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_data($return['gateway'], $native);
        log_place_order($this->code, $return['orderid'] . "----返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);
        if($ans['status'] === 1){
            if($array['userid'] == 2){
                echo '<script type="text/javascript">window.location.href="' . $ans['data']['pay_url'] . '"</script>';
            }else{
                $return_arr = [
                    'status' => 'success',
                    'H5_url' => $ans['data']['pay_url'],
                    'pay_orderid' => $orderid,
                    'out_trade_id' => $return['orderid'],
                    'amount' => sprintf('%.2f', $return['amount']),
                    'datetime' => date('Y-m-d')
                ];
            }
        }else{
            $return_arr = [
                'status' => 'error',
                'msg' => $ans['info'], 
            ];
        }
        echo json_encode($return_arr);
        
        // if($array['userid'] == 2){
            try{
                $redis = $this->redis_connect();
                $userpost = $redis->get('userpost_' . $return['out_trade_id']);
                $userpost = json_decode($userpost,true);
                
                logApiAddReceipt('下游商户提交', __METHOD__, $return['orderid'], $return['out_trade_id'], '/', $userpost, $return_arr, '0', '0', '1', '2');
                
                // 结束并输出执行时间
                $endTime = microtime(TRUE);
                $doTime = floor(($endTime-$beginTime)*1000);
                logApiAddReceipt('订单提交上游'. $this->code, __METHOD__, $return['orderid'], $return['out_trade_id'], $return['gateway'], $native, $ans, $doTime, '0', '1', '2');
            }catch (\Exception $e) {
                // var_dump($e);
            }
        // }
        exit;
    }

    //异步通知
    public function notifyurl()
    {
        $result = $_REQUEST;
        //获取报文信息
        $orderid = $result['order_no'];
        //log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", json_encode($_REQUEST, JSON_UNESCAPED_UNICODE));    //日志
        if (!$orderid) return;

        //过滤数据，防SQL注入
        // $check_data = sqlInj($result);
        // if ($check_data === false) return;
        $OrderModel = D('Order');
        $date = date('Ymd',strtotime(substr($orderid, 0, 8)));  //获取订单日期
        $tablename = $OrderModel->getRealTableName($date);

        $orderList = $OrderModel->table($tablename)->where(['pay_orderid' => $orderid])->find();
        if (!$orderList) return;

        //验证IP白名单
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && $_SERVER['HTTP_X_FORWARDED_FOR']) {
            $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR']) {
            $ip = $_SERVER['REMOTE_ADDR'];
        } else {
            $ip = getRealIp();
        }

        $check_re = check_IP($orderList['channel_id'], $ip, $orderid);
        if ($check_re !== true) {
            log_place_order($this->code . '_notifyurl', $orderid . "----IP异常", $ip);    //日志
            $json_result = "IP异常:" . $ip;
            try{
                logApiAddNotify($orderid, 0, $_REQUEST, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }

        $sign = $this->sign($result, $orderList['key']);
        if ($sign == $result["sign"]) {
            if($result['state'] == 1){     //订单状态 1支付成功，其他失败
                $money = $result['money'] ?? null;
                if (!is_numeric($money)
                    || !preg_match('/^\d+(?:\.\d{1,4})?\z/', (string) $money)
                    || bccomp((string) $money, (string) $orderList['pay_amount'], 4) != 0) {
                    log_place_order($this->code . '_notifyurl', $orderid . "----实际到账金额异常", json_encode([
                        'money' => $money,
                        'pay_amount' => $orderList['pay_amount'],
                    ], JSON_UNESCAPED_UNICODE));    //日志
                    $json_result = "amount error";
                } else {
                    $re = $this->EditMoney($orderList['pay_orderid'], $this->code, 0);
                    if ($re !== false) {
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "成功");    //日志
                    }else{
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "失败");    //日志
                    }
                    $json_result = "success";
                }
            }else{
                log_place_order($this->code . '_notifyurl', $orderid . "----订单状态异常", $result['state']);    //日志
                $json_result = "success";
            }
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . "----签名错误，加密后", $sign);    //日志
            $json_result = "签名错误";
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 0, $result, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }

    //订单查询
    // public function queryOrder($orderid, $memberid, $key)
    // {
    //     $native = [
    //         'merchant_id' => $memberid,
    //         'order_no' => $orderid,
    //     ];
    //     $native['sign'] = $this->sign($native, $key);
    //     // log_place_order($this->code. '_queryOrder', $orderid . "----查单提交", json_encode($native));    //日志
    //     $returnContent = $this->http_post_data($this->query_url, $native);
    //     log_place_order($this->code. '_queryOrder', $orderid . "----查单返回", $returnContent);    //日志
    //     $ans = json_decode($returnContent, true);
    //     if ($ans['code'] === 1 && $ans['data']['state']===1) {      //1为成功，0待支付，其余为失败  
    //         return 1;
    //     } else {
    //         return $returnContent;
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
     * 签名验证
     * $param 数据数组
     * $key 密钥
     */
    private function sign($param, $key)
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

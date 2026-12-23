<?php

namespace Pay\Controller;

class Pak196PayController extends PayController
{
    private $code = '';
    private $query_url='';

    public function __construct()
    {
        parent::__construct();
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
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
            'title' => '196Pay',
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

        $walletType = strtolower(trim((string)($return['appid'] ?? '')));
        if ($walletType === '' || $walletType === 'jazz') {
            $walletType = 'Jazz';
        } elseif ($walletType !== 'easypaisa') {
            $this->showmessage('钱包类型配置错误，请填写 Jazz 或 easypaisa');
            return;
        }

        $native = array(
            'merId' => $return['mch_id'],
            'merNo' => $return['orderid'],
            'amount' => $return['amount'],
            'notifyUrl' => $return["notifyurl"],
            'timestamp' => time(),
            'walletType' => $walletType, // 使用通道绑定的钱包类型
            'channelCategory' =>'1',        //通道分类 1：个码 2：原生
        );
        $native['sign'] = $this->sign($native, $return['signkey']);
        log_place_order($this->code, $return['orderid'] . "----提交", json_encode($native, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----提交地址", $return['gateway']);    //日志

        // 记录初始执行时间
        $beginTime = microtime(TRUE);

        $returnContent = $this->http_post_json($return['gateway'], $native);
        log_place_order($this->code, $return['orderid'] . "----返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);


        if($ans['code'] === 0){
            // if($array['userid'] == 2){
            //     echo '<script type="text/javascript">window.location.href="' . $ans['data']['payUrl'] . '"</script>';
            // }else{
            $return_arr = [
                'status' => 'success',
                'H5_url' => $ans['data']['payUrl'],
                'pay_orderid' => $orderid,
                'out_trade_id' => $return['orderid'],
                'amount' => sprintf('%.2f', $return['amount']),
                'datetime' => date('Y-m-d')
            ];
            // }
        }else{
            $return_arr = [
                'status' => 'error',
                'msg' => $ans['msg'],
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
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $return['orderid'], $return['out_trade_id'], $return['gateway'], $native, $ans, $doTime, '0', '1', '2');
        }catch (\Exception $e) {
            // var_dump($e);
        }
        // }
        exit;
    }

    //异步通知
    public function notifyurl()
    {
        //获取报文信息
        $json = file_get_contents("php://input");
        $re_data = json_decode($json, true);
        $orderid = $re_data['mer_no'];
        //log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", $json);    //日志
        if (!$orderid) return;
        $result = $re_data;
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

        $json_result = "OK";
        $sign = $this->sign($result, $orderList['key']);
        if ($sign == $result["sign"]) {
            if($result['returncode'] == '00'){     //状态 00成功 01失败
                $applyAmount = $result['applyamount'] ?? null;
                if (!is_numeric($applyAmount)
                    || !preg_match('/^\d+(?:\.\d{1,4}0*)?\z/', (string) $applyAmount)
                    || bccomp((string) $applyAmount, '0', 4) <= 0
                    || bccomp((string) $applyAmount, (string) $orderList['pay_amount'], 4) != 0) {
                    log_place_order($this->code . '_notifyurl', $orderid . "----实际到账金额异常", json_encode([
                        'applyamount' => $applyAmount,
                        'pay_amount' => $orderList['pay_amount'],
                    ], JSON_UNESCAPED_UNICODE));    //日志
                    $json_result = "fail";
                } else {
                    $re = $this->EditMoney($orderList['pay_orderid'], $this->code, 0);
                    if ($re !== false) {
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "成功");    //日志
                    }else{
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "失败");    //日志
                    }
                }
            }else{
                log_place_order($this->code . '_notifyurl', $orderid . "----订单状态异常", $result['returncode']);    //日志
            }
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . "----签名错误，加密后", $sign);    //日志
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 0, $re_data, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }

    // //订单查询
    // public function queryOrder($orderid, $memberid, $key)
    // {
    //     $native = [
    //         'custId' => $memberid,
    //         'merchantOrderId' => $orderid,
    //     ];
    //     $native['sign'] = $this->sign($native, $key);
    //     // log_place_order($this->code. '_queryOrder', $orderid . "----查单提交", json_encode($native));    //日志
    //     $returnContent = $this->http_post_json($this->query_url, $native);
    //     log_place_order($this->code. '_queryOrder', $orderid . "----查单返回", $returnContent);    //日志
    //     $ans = json_decode($returnContent, true);
    //     if ($ans['code'] == "200") {
    //         return 1;
    //     } else {
    //         return $returnContent;
    //     }
    // }

    //发送post请求，提交json字符串
    private function http_post_json($url, $postData)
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
        $sign =strtoupper(md5(rtrim($signPars,'&')));
        // log_place_order($this->code, $orderid . "----签名", rtrim($signPars,'&'));    //日志
        return $sign; //最终的签名
    }
}

<?php
//墨西哥
namespace Pay\Controller;

class WinPayPakController extends PayController
{
    private $code = '';
    private $query_url='https://api.newwinpay.com/br/query.json';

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
            'title' => 'PAK-WinPay',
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
            'amount' => intval($return['amount'] * 100), 
            'appId' => $return['appid'],
            'backUrl' => $return["notifyurl"],
            'countryCode' =>'PAK',
            'currencyCode' =>'PKR',
            'merchantOrderId' => $return['orderid'],
            'remark' => $return['subappid']?$return['subappid']:'Jazzcash1',
            'custId' => $return['mch_id'],
            'type' => '0101',       //0101返回url收银台，0502返回支付信息
            'userName' => randpw(8,'CHAR'),
            'userPhone' => randpw(10,'NUMBER'),
        );
        $native['sign'] = $this->sign($native, $return['signkey']);
        log_place_order($this->code, $return['orderid'] . "----提交", json_encode($native, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----提交地址", $return['gateway']);    //日志
                
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_json($return['gateway'], $native);
        log_place_order($this->code, $return['orderid'] . "----返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);
        if($ans['code'] === '000000' && $ans['orderStatus'] ==='04'){
            $return_arr = [
                'status' => 'success',
                'H5_url' => $ans['payContent'],
                'pay_orderid' => $orderid,
                'out_trade_id' => $return['orderid'],
                'amount' => $return['amount'],
                'datetime' => date('Y-m-d')
            ];
        }else{
            $return_arr = [
                'status' => 'error',
                'msg' => $ans['payContent'], 
            ];
        }
        echo json_encode($return_arr);
        
        // if($array['userid'] == 2){
            try{
                $redis = $this->redis_connect();
                $userpost = $redis->get('userpost_' . $return['out_trade_id']);
                $userpost = json_decode($userpost,true);
                
                logApiAddReceipt('下游商户提交YunPay', __METHOD__, $return['orderid'], $return['out_trade_id'], '/', $userpost, $return_arr, '0', '0', '1', '2');
                
                // 结束并输出执行时间
                $endTime = microtime(TRUE);
                $doTime = floor(($endTime-$beginTime)*1000);
                logApiAddReceipt('YunPay订单提交上游WinPay', __METHOD__, $return['orderid'], $return['out_trade_id'], $return['gateway'], $native, $ans, $doTime, '0', '1', '2');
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
        $orderid = $_REQUEST['merchantOrderId'];
        //log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", json_encode($_REQUEST, JSON_UNESCAPED_UNICODE));    //日志
        if (!$orderid) return;
        
        
        $result = $_REQUEST;
        //过滤数据，防SQL注入
        // $check_data = sqlInj($result);
        // if ($check_data === false) return;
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
                logApiAddNotify($orderid, 0, $result, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }

        $json_result = "000000";
        $sign = $this->sign($result, $orderList['key']);
        if ($sign == $result["sign"]) {
            if($result['orderStatus'] == '01'){     //订单状态 01:成功 02:失败 04:处理中07:已退款
                $payAmt = $result['payAmt'] ?? null;
                $expectedPayAmt = bcmul((string) $orderList['pay_amount'], '100', 2);
                if (!is_numeric($payAmt)
                    || !preg_match('/^\d+(?:\.\d{1,2})?\z/', (string) $payAmt)
                    || bccomp((string) $payAmt, $expectedPayAmt, 2) != 0) {
                    log_place_order($this->code . '_notifyurl', $orderid . "----实际到账金额异常", json_encode([
                        'payAmt' => $payAmt,
                        'pay_amount' => $orderList['pay_amount'],
                        'expected_payAmt' => $expectedPayAmt,
                    ], JSON_UNESCAPED_UNICODE));    //日志
                    $json_result = "amount error";
                } else {
                    $re = $this->EditMoney($orderList['pay_orderid'], $this->code, 0);
                    if ($re !== false) {
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "成功");    //日志
                    }else{
                        log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "失败");    //日志
                    }
                }
            }else{
                log_place_order($this->code . '_notifyurl', $orderid . "----订单状态异常", $result['orderStatus']);    //日志
            }
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . "----签名错误，加密后", $sign);    //日志
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 0, $_REQUEST, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }

    //订单查询
    public function queryOrder($orderid, $memberid, $key)
    {
        $native = [
            'custId' => $memberid,
            'merchantOrderId' => $orderid,
        ];
        $native['sign'] = $this->sign($native, $key);
        // log_place_order($this->code. '_queryOrder', $orderid . "----查单提交", json_encode($native));    //日志
        $returnContent = $this->http_post_json($this->query_url, $native);
        log_place_order($this->code. '_queryOrder', $orderid . "----查单返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);
        if ($ans['code'] == "200") {
            return 1;
        } else {
            return $returnContent;
        }
    }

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

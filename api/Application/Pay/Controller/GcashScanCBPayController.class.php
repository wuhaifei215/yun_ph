<?php

namespace Pay\Controller;

class GcashCBPayScanController extends PayController
{
    private $code = '';
    private $privateKeyPEM = <<<EOD
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQDKUPQ6NPh0yV6H
LeM6fl9KnTGLz+wMPUI4eeHGP8X7f/V5T72eKbwzqbsScXaY68hj+FpltchxJ2xm
jyOUy1crPWAgRjv2vTAVmy/cilDGAQfW4bftCvyOCe66OhEqxy9G91jSLsKrir/y
MWf3N+UpVLVzcRqPy7a1IybGGFhOEZKbin/EYLnEOLo43iq2nruQxmGdmqk6GDHi
V8Brp2cUVH+/mKzwYJmLm/Ci1iIeH1zlB6oEOo47DkBoGTNLWHlk3ioOUqL77U7G
KDo/Ak8GGnr4csbL4Z8tKog4FSqLryuX6sg7tuC1IsVQZwzb73b1oQ4PBV2URQUG
b5CccZ3fAgMBAAECggEAAqThNDuJ/bi+AAVFAXgyVZ7NTXb3rkdErMlG/pjJxRos
gpvcrgr8ly5CMCEEfEYklc3inI6uInBx9bssK18m8f042uMgGH7reHTRQNAb8yKD
UDcd+L6ag1603IEyxTzaLNLBuel7iNNk48zqf2wfFhWx02LohnWSmzZs5MzfppGF
QHuTTggFZW6rfdSMiJxgVgIumVSH5oH7aDs6p19ChDJiWkgRMwis7qqSMMHj7hfE
WhghzWcSz/4X5d+zcGUrdb3/TWfFdkbS2TeL2HtPyMIWAxtJn1Hn8hvwrd8wbjcp
4M2YiRmqS0o/YZpjToN4nSK9Kgxg7MlcldFbfp0UxQKBgQD5AWzcob09GhOQWgad
mzR2UPZAfK73/1YCnUEMGCuNJOp8rRO6iBvK7j6TMdSxgz59zYHtjrs8LRj862s5
OGHwZ80BQ0AG4YVYqYmyOVCagdU6Te/40WgcMsWUO4IsG9foiW7+Ss0ZROotqEkv
dOLVpLIUYtPg/M6HxI/VlyhYpQKBgQDP/8pPafnjWPn/IQjCaU2Xxw5EPp8beUMI
M2nUk3jlTld3SpXXB1DsGkzRwuCnwWBdaiumx244LkQ0Gp0lPC1sxQmse9g3XNLt
SEntMD01Kxckg0REmx64BtUZs/uqLZvBMs56+aukLsBjGLfSEvpcF0qlJm1F2GLN
Ae2vX2ERMwKBgH2p3HiUH16gtFLbPA957kXvofb1dY+uioeTOOqToBcBFF2LMzOl
0PDevzGlqkNTiswOVI3AxHkgAUZSwLAF5lde6zTB7aQLWDJgjR8mkakH8MYV4w9d
Dv98F/4w8ga0noe6JAutUEh6YPxdu2F5yagsD7r+DRO0Qb5+0l/mgvQJAoGAM7xO
6PPWKPtfq1rfH+QrXZ4waT8eOiouRyLqpupLftW+obhWjtaOBTwBcYdEc9WAj5ux
4djnDGhNpJweDD3smopj/pgLTrHy8PwzDyEZiFkAd5+C4oGm4WUpqiv/Y/PWMvbd
Lu9dBwht5/gk+MapqTBN68gkE+Rfpthc82sI7MsCgYEA2ngrN/o5bTdG1YwRvM9k
yiRYEKkCvvXMp5c9zNW6Su5qPjSXThNfVKAcCYIqYAkwa7P5ecvedRkSchi6IOEm
AHMWQuMQACGQoz9fjoPBC2WMgurldRFrMgQmuYfQ6UNmnUWk4Q3xhmHSkvlPM2to
TtSFmzP5iC93HwU1hqQvOqQ=
-----END PRIVATE KEY-----
EOD;

    private $publicKeyPEM = <<<EOD
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAyzCHDojqiFJlRofgb+Sc
zP4cYla8L6W3zqAGhiwC9PCR/vJy/c85vWgPkJoq2N8pL1d7PzDzd8N2SP7JOjyG
PGDV7dK7pxBKm7HphA1Kf7kHRIkFxwKDDmqKKSnAvYeadvdOrsghqZ7iSsbuymPA
rr2zzcLxi8FhaWCmAywWiL7mQkTNmVX7/onNUkZTLOHEBvnhmRWOZQwV5GXXSRD9
NceoMzaQU2UIRD18KK7mSNeSOhteIj0c5LT8qhhQsqANsJ39Y0pUUAM1wJC5MAgz
+qtceBZ2B17ylg184MYSYTALNQHspq1vFO29iK5FRC3VCnxcWQVzX9FyjpWs2v2Q
iQIDAQAB
-----END PUBLIC KEY-----
EOD;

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
            'title' => 'CBPay',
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
            'mchId' => $return['mch_id'],
            'mchOrderNo' => $return['orderid'],
            'amount' => sprintf('%.2f', $return['amount']), 
            'accountType' => 'GCASH',
            'notifyUrl' => $return["notifyurl"],
            //'callbackUrl' => $pay_callbackurl,
        );
        log_place_order($this->code, $return['orderid'] . "----提交", json_encode($native, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----提交地址", $return['gateway']);    //日志
                
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        
        $returnContent = $this->http_post_data($this->privateKeyPEM,json_encode($native), $return['gateway']);
        log_place_order($this->code, $return['orderid'] . "----返回", json_encode($returnContent, JSON_UNESCAPED_UNICODE));    //日志
        $ans = json_decode($returnContent['body'], true);
        if($ans['code'] === 0){
            $payurl = $ans['data']['payUrl'];
            $return_arr = [
                'status' => 'success',
                'H5_url' => $payurl,
                'QRcode' => $payurl,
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
        $result = json_decode(file_get_contents('php://input'),true);
        //获取报文信息
        $orderid = $result['mchOrderNo'];
        //log_place_order($this->code . '_notifyserver', $orderid . "----异步回调报文头", json_encode($_SERVER));    //日志
        log_place_order($this->code . '_notifyurl', $orderid . "----异步回调", json_encode($result, JSON_UNESCAPED_UNICODE));    //日志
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
        if (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR']) {
            $ip = $_SERVER['REMOTE_ADDR'];
        } else {
            $ip = getRealIp();
        }
        $check_re = check_IP($orderList['channel_id'], $ip, $orderid);
        if ($check_re !== true) {
            log_place_order($this->code . '_notifyurl', $orderid . "----IP异常", $ip);    //日志
            $json_result = "IP异常:" . $ip;
            try{
                logApiAddNotify($orderid, 1, $result, $json_result);
            }catch (\Exception $e) {
                // var_dump($e);
            }
            return;
        }
        
        $sign = $_SERVER['HTTP_SIGNATURE'] ?? "";
        $verify = $this->RSAVerifyPKCS8(file_get_contents('php://input'), $sign, $this->publicKeyPEM);
        if ($verify) {
            if($result['status'] === 'PAID'){     //订单状态枚举值:CREATED订单创建成功,PAYING等待用户支付,PAID订单支付成功,FAILED订单创建失败
                $re = $this->EditMoney($orderList['pay_orderid'], $this->code, 0);
                if ($re !== false) {
                    log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "成功");    //日志
                }else{
                    log_place_order($this->code . '_notifyurl', $orderid . "----回调上游", "失败");    //日志
                }
            }else{
                log_place_order($this->code . '_notifyurl', $orderid . "----订单状态异常", $result['status']);    //日志
            }
            $json_result = "success";
        } else {
            log_place_order($this->code . '_notifyurl', $orderid . "----签名错误，加密后", $sign);    //日志
            $json_result = "sign error";
        }
        echo $json_result;
        try{
            logApiAddNotify($orderid, 0, $result, $json_result);
        }catch (\Exception $e) {
            // var_dump($e);
        }
    }
    
        
    //签名
    function RSASignaturePKCS8($priKey, $message){
        $privateKey = openssl_pkey_get_private($priKey);
        if (!$privateKey) {
            die('Failed to get private key');
        }
    
        $signature = '';
        openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        openssl_free_key($privateKey);
    
        return base64_encode($signature);
    }
    
    //验签
    function RSAVerifyPKCS8($message, $sign, $pubKey){
        $sign = base64_decode($sign);
        // 验证签名
        $publicKey = openssl_pkey_get_public($pubKey);
        if (!$publicKey) {
            die('Failed to get public key');
        }
    
        $verified = openssl_verify($message, $sign, $publicKey, OPENSSL_ALGO_SHA256);
        openssl_free_key($publicKey);
    
        return $verified === 1;
    }
    
    //发送post
    function http_post_data($priKey, $message, $url) {
        $sign = $this->RSASignaturePKCS8($priKey, $message);
    
        $header[] = 'Content-Type: application/json';
        $header[] = 'Signature: '.$sign;
    
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $message,
            CURLOPT_HTTPHEADER => $header,
            CURLOPT_HEADER => true, //设置获取header
        ));
    
        $response = curl_exec($curl);
    
        // 检查是否有错误发生
        if(curl_errno($curl)){
            echo 'Curl error: ' . curl_error($curl);
            return [];
        }
        
        curl_close($curl);
    
        // 分割header和body
        list($header, $body) = explode("\r\n\r\n", $response, 2);
    
        return ['header' => $header, 'body' => $body];
    }
    

}

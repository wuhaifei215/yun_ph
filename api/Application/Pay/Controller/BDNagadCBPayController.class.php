<?php

namespace Pay\Controller;

class BDNagadCBPayController extends PayController
{
    private $code = '';
    private $privateKeyPEM = <<<EOD
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC768+qp1iRw8HR
xk2bMO6WAerpd+6YlXAd/jIUqlnW7UZ9+0M4QFqowVZAntkolqU8KoqvZmH1/m4o
buFETxBBcufv0cYXDcz3GW8EtJMWSIyoUU5w0hSF9ANdvjIcEeiNgFKjSw/cs8wa
gOlf3oxKFs4/TSzDibaCwInOcO9j5eIiy68Htq4obPNVdAMkdnrbxUpbZP9MnwOw
EG0J0bRr+GOhTSXVcRd/VY/k0ulSa7WiUODk73s4GawtgHbzZxYjFCaqwc4ANhO/
K40NHmP4j/68jpsULuOqbzWfeekwtlSZUKOrlMIsgwRGWkeaqM0a2URwSIiCFvOu
vT6Pxrs/AgMBAAECggEARR7H3AvAmqDnxgqMGgSGBTwAVU6NPqdcvVN1xT8hW1ob
/xOv1l1pWz/9wzgKRREgBsDZEQn2Bz7F8u5RwkfYgVJL+Fxu4aTsWokK2i63GU+n
GPQLB5ll/h1SLaVbFhMKOB3Wh4SA+ZtSe/8ll+MqM8gupX7z85pQPMioB3xnuRS/
iU1DFiy4BgL6i2iSY5ARAE2i927My5XdqGbX8BbhwGXi9Rd6vgrLCBPMbIlpwVGT
j44ratxI3qh2haQJlq7XUHCcs0C/YQsPSGOsT6fEuWgIrrKIrAMmBRUIMv4h5z6g
rL1/IH7NpXQudOEtrgE3JUXOv6cCk30rD5o1TUVfTQKBgQDywgCvd+QQdUca2jB/
PHfmkrthxdImSvwA4LjMxLQonEkvl1/2/ofAu61yX7L5vAuOVPgiYpy4q9yuEgzN
ZFGX6tWmGfE/+uMJ9B2iHFRatxgeDWt8lnWnPM4RRgonGAIz0LnrMBBMcXWoz6pk
SNdawSdV0AxLPp6qi7873L9jZQKBgQDGLApTkQkUGB9jWX8K27UljVhQINzMKalp
iMBRzhE75JaemvAOtATm/Ybb28DxPd151Xyxb4ClffzuUyiGBamA96CtWgFnwQBY
/KfMlc6VMYJOOLNqCS6J6hxtJ4ZAnnTofQlPyRTKDPSPgZZIVb5MGOnk1wwv0Dge
hWj53R0j0wKBgQDAPagDTMM70VP0zNLY/87Htm1TmS+5iWoVW+CcsC0nd9RxLsQd
OiXRGA7b4zM9l4/jMCCsQkFv8RG6e6rNwGLpFlwIxMSK8Sh4imwpI5wdlp8vtVro
d9JGFN3vSfLiUJ314JZKzG4ryzHs9D8wWYrJYOrAhxglQjquPiq7wi2CDQKBgACf
dtDYbdzgTojzaRDRq/oYPaTS1Z7Wqq+oPGKFcUxs5YROHF8Pdcx8E4ZxZGPdu+p8
H043eYILqVXecQwqzGOZY6nn1IVM+AFPmf9soR+a7jvstbOpn7nTQI+fRi7B0MBC
VFsp2KTh8YrZ72z+yABZO7L6chFcaDDAXpoaddL9AoGAPj/HqlesBzxFwbFg+MFN
eYZbcQqvg8noOsby+5CibNnYH7Vnk9KdFhtfvZVesohlQnGt8fj5WzEmtFgEe3i8
MrRnTARPcBMhMmwSQzjvj6UGPOCAUCubiRdtZOxsmTKwzkHMu2i3bFJTiv+1k0s4
CKmfhHnjc1t94qZQuyFAfvs=
-----END PRIVATE KEY-----
EOD;

    private $publicKeyPEM = <<<EOD
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAps1LhzQtERuVLTMeyiZa
f1pp9oJQb+cvlUXzvDGN/fN5hQ3Xtil8uAcZ0UJ9QeWQ2P2D3Q5qZ6bfRcxYlNKn
Zi7U5F5vKH4zahrcIEQliH58TBKcDV3vWtu4trj0zenA14Knxa1FVkSAhsmvunRB
5gRokVVornsnwaZwRriUNzy5W5bH74aEB+7h5Nsm87Pi9leCBQ78rSFwPsgMdqAW
Te5qyqiucaABsiWCyPMULHadKwsJOzqAFPNVGsZDtuoNAw6RcGfBvXeOo/QcaBKA
M4cyzHcMJJHyaEuzDt+jrwylqfmOLlPIDBEr86uS5YsNvynedpSP3faWTEoQjhNQ
JQIDAQAB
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
            'title' => 'BD-Nagad',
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
            'accountType' => 'NAGAD',
            'amount' => sprintf('%.2f', $return['amount']), 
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
            $payurl = $ans['data']['url'];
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

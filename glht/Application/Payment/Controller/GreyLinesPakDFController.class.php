<?php

namespace Payment\Controller;

class GreyLinesPakDFController extends PaymentController
{
    private $code = '';

    public function __construct()
    {
        $matches = [];
        preg_match('/([\da-zA-Z\_]+)Controller$/', __CLASS__, $matches);
        $this->code = $matches[1];
    }

    //代付提交
    public function PaymentExec($data, $config)
    {
        try{
            $redis = $this->redis_connect();
            $userdfpost = $redis->get('userdfpost_' . $data['out_trade_no']);
            $userdfpost = json_decode($userdfpost,true);
            logApiAddPayment('下游商户提交', __METHOD__, $data['orderid'], $data['out_trade_no'], '/', $userdfpost, [], '0', '0', '1', '2');
        }catch (\Exception $e) {
            // var_dump($e);
        }
        
        if( $data['bankname'] === 'JAZZCASH'){
            $postUrl = $config['exec_gateway'] . 'jz/payout/mw/init-transaction';
        }elseif( $data['bankname'] === 'EASYPAISA'){
            $postUrl = $config['exec_gateway'] . 'ep/payout/mw/init-transaction';
        }else {
            $return = ['status' => 3, 'msg' => '银行类型错误'];
            return $return;
        }
        
        $authorization = $this->getOAuth($config);
        // log_place_order($this->code, $data['orderid'] . "----token", $authorization['token']);    //日志
        if(!isset($authorization['token'])){
            $return = ['status' => 0, 'msg' => 'login error'];
            log_place_order($this->code, $data['orderid'] ,  "token error");    //日志
            return $return;
        }
        
        $header = [
            'authorization: Bearer '.$authorization['token'],
        ];
        
        $post_data = array(
            "amount" => sprintf('%.2f', $data['money']),  //提现金额
            "orderNumber" => $data['orderid'], //订单号
            "mobileNumber" => $data['banknumber'],    //账号
            'appHash' => $config['appsecret'],
        );
        log_place_order($this->code, $data['orderid'] . "----body", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $data['orderid'] . "----url", $postUrl);    //日志
        
        // 记录初始执行时间
        $beginTime = microtime(TRUE);
        $returnContent = $this->http_post_data($postUrl, $post_data, $header);
        $result = json_decode($returnContent, true);
        try{
            // 结束并输出执行时间
            $endTime = microtime(TRUE);
            $doTime = floor(($endTime-$beginTime)*1000);
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $data['orderid'], $data['out_trade_no'], $postUrl, $post_data, $result, $doTime, '0', '1', '2');
        }catch (\Exception $e) {
            // var_dump($e);
        }
        log_place_order($this->code, $data['orderid'] . "----return", json_encode($result, JSON_UNESCAPED_UNICODE));    //日志

        // log_place_order($this->code, $data['orderid'] . "----状态：", $result['status']);    //日志
        // if($result['status'] ==='success'){
            $return = ['status' => 1, 'msg' => '申请正常'];
        // }elseif($result['status'] === 'error'){
        //     $return = ['status' => 0, 'msg' => $result['message']];
        // }else{
        //     $return = ['status' => 0, 'msg' => 'tjcs'];
        // }
        return $return;
    }


    //代付订单查询
    public function PaymentQuery($data, $config)
    {
        if( $data['bankname'] === 'JAZZCASH'){
            $postUrl = $config['exec_gateway'] . 'jz/payout/mw/inquire-transaction';
        }elseif( $data['bankname'] === 'EASYPAISA'){
            $postUrl = $config['exec_gateway'] . 'ep/payout/mw/status';
        }else {
            $return = ['status' => 1, 'msg' => '银行类型错误'];
            return $return;
        }
        
        $authorization = $this->getOAuth($config);
            // log_place_order($this->code, $data['orderid'] . "----token", $authorization['token']);    //日志
        if(!isset($authorization['token'])){
            $return = ['status' => 1, 'msg' => 'login error'];
            log_place_order($this->code, $data['orderid'] . "----body", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
            return $return;
        }
        
        $header = [
            'authorization: Bearer '.$authorization['token'],
        ];
        $post_data = [
            'orderNumber' => $data['orderid'],
        ];
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----body", json_encode($post_data, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----url", $postUrl);    //日志
        
        $returnContent = $this->http_post_data($postUrl, $post_data, $header);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'] . "----return", $returnContent);    //日志
        $result = json_decode($returnContent, true);
        // if ($result['code'] === 200) {
            switch ($result['status']) {       //0待审核，1出款中，2出款成功，-1出款确认中，-2出款失败  
                case 'success':
                    $return = ['status' => 2, 'msg' => '成功'];
                    break;
                case 'pending':
                    $return = ['status' => 1, 'msg' => '出款中'];
                    break;
                case 'error':
                    $return = ['status' => 3, 'msg' => $result['message']];
                    break;
            }
        // } else {
        //     $return = ['status' => 7, 'msg' => "查询接口失败:".$result['code']];
        // }
        return $return;
    }
    
    public function getOAuth($client){
        $redis = $this->redis_connect();
        $authorization_redis = $redis->get('GreyLinesOAuth');
        $author_arr = json_decode($authorization_redis,true);
        if(!$authorization_redis || empty($author_arr)) {
            $url = 'https://api.greylinetechnology.com/api/auth/login';
            $params = [
                'email'=> $client['mch_id'],
                'password' => $client['signkey'],
            ];
            log_place_order($this->code, "OAuth----body", json_encode($params, JSON_UNESCAPED_UNICODE));    //日志
            log_place_order($this->code, "OAuth----url", $url);    //日志
            $authorization = $this->http_post_json($url, $params);
            log_place_order($this->code, "OAuth----return", $authorization);    //日志
            $author_arr = json_decode($authorization,true);
            $expire = $author_arr['expire_in'] -10;
            $redis->set('GreyLinesOAuth', json_encode($author_arr, JSON_UNESCAPED_UNICODE));
            $redis->expire('GreyLinesOAuth' , $expire);
        };

        return $author_arr;
    }
    
    //发送post请求，提交data字符串
    private function http_post_data($url, $postData, $header=[])
    {
        if(!empty($header)){
            $headers = $header;
        }
        
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_HTTPHEADER => $headers,
        ));
        $response = curl_exec($curl);
        curl_close($curl);
        return $response;
    }
        //发送post请求
    private function http_post_json($url, $postData, $header=[])
    {
        $json = json_encode($postData, JSON_UNESCAPED_UNICODE);
        if(!empty($header)){
            $headers = $header;
        }else{
            $headers = array(
                'Content-Type: application/json',
                'Content-Length:'.strlen($json),
            );
        }
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 20,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
        ));
        $response = curl_exec($curl);
        curl_close($curl);
        return $response;
    }
}

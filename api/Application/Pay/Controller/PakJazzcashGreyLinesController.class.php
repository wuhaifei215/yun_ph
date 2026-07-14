<?php

namespace Pay\Controller;

class PakJazzcashGreyLinesController extends PayController
{
    private $code = '';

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
        $extends = json_decode(base64_decode(I("request.pay_extends", '')),true);
        $parameter = [
            'code' => $this->code,
            'title' => 'Jazzcash-GreyLines',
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
        $_site = 'http://' . C("DOMAIN") . '/';
        $site = trim($return['unlockdomain']) ? $return['unlockdomain'] . '/' : $_site;

        /*********************************引入支付方类*********************************/
        $authorization = $this->getOAuth($return);
        if(!isset($authorization['token'])){
            $return = ['status' => 0, 'msg' => 'login error'];
            log_place_order($this->code, $return['orderid'], "token error");    //日志
            return $return;
        }
        
        $header = [
            'authorization: Bearer '.$authorization['token'],
        ];

        $params = [
            "orderNumber" => $return['orderid'],
            'amount' => sprintf('%.2f', $return['amount']), 
            'mobileNumber' => $extends['phone'],
            'appHash' => $return['appsecret'],
            'email' => randpw(11,'CHAR') . '@gmail.com',
        ];

//        log_place_order($this->code, $return['orderid'] . "----header", json_encode($header, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----body", json_encode($params, JSON_UNESCAPED_UNICODE));    //日志
        log_place_order($this->code, $return['orderid'] . "----url", $return['gateway']);    //日志

        // 记录初始执行时间
        $beginTime = microtime(TRUE);

        $returnContent = $this->http_post_data($return['gateway'], $params, $header);
        log_place_order($this->code, $return['orderid'] . "----return", $returnContent);    //日志
        $ans = json_decode($returnContent, true);

        // if($ans['status'] ==='success'){
        //     if($array['userid'] == 2){
        //         $payurl = $ans['data']['pay_url'] ;
        //     }else{
                $return_arr = [
                    'status' => 'success',
                    // 'H5_url' => $ans['data']['pay_url'],
                    'pay_orderid' => $orderid,
                    'out_trade_id' => $return['orderid'],
                    'amount' => sprintf('%.2f', $return['amount']),
                    'datetime' => date('Y-m-d')
                ];
        //     }
        // }elseif($ans['status'] === 'error'){
        //     $return_arr = [
        //         'status' => 'error',
        //         'msg' => $ans['message']?$ans['message']:'fail',
        //     ];
        // }
        // if($array['userid'] == 2) {
        //     echo '<script type="text/javascript">window.location.href="' . $payurl . '"</script>';
        // }else{
            echo json_encode($return_arr);
        // }

        // if($array['userid'] == 2){
        try{
            $redis = $this->redis_connect();
            $userpost = $redis->get('userpost_' . $return['out_trade_id']);
            $userpost = json_decode($userpost,true);

            logApiAddReceipt('下游商户提交', __METHOD__, $return['orderid'], $return['out_trade_id'], '/', $userpost, $return_arr, '0', '0', '1', '2');

            // 结束并输出执行时间
            $endTime = microtime(TRUE);
            $doTime = floor(($endTime-$beginTime)*1000);
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $return['orderid'], $return['out_trade_id'], $return['gateway'], $params, $ans, $doTime, '0', '1', '2');
        }catch (\Exception $e) {
            // var_dump($e);
        }
        // }
        exit;
    }

    public function queryOrder($orderid)
    {
        // $orderid = I("request.orderid", '');
        
        $query_url = 'https://api.greylinetechnology.com/api/v1/jz/inquire-transaction';
        
        $OrderModel = D('Order');
        $date = date('Ymd',strtotime(substr($orderid, 0, 8)));  //获取订单日期
        $tablename = $OrderModel->getRealTableName($date);

        $Order = $OrderModel->table($tablename)->where(['pay_orderid' => $orderid])->find();
        if (!$Order) {
            log_place_order($this->code . '_queryOrder', $orderid , '----没有查询到Order！');
            echo '没有查询到Order';
            exit;
        }
        $config = M('ChannelAccount')->where(['id' => $Order['account_id']])->find();
        if (!$config) {
            log_place_order($this->code . '_queryOrder', $orderid . '----通道异常' , json_encode($config, JSON_UNESCAPED_UNICODE));
            echo '通道异常';
            exit;
        }
        
        $authorization = $this->getOAuth($config);
        if(!isset($authorization['token'])){
            $return = ['status' => 0, 'msg' => 'login error'];
            log_place_order($this->code, $return['orderid'], "token error");    //日志
            echo $return;
            exit;
        }
        
        $header = [
            'authorization: Bearer '.$authorization['token'],
        ];
        
        $params = [
            'orderNumber' => $orderid,
        ];
        log_place_order($this->code. '_queryOrder', $orderid . "----查单提交", json_encode($params));    //日志
        log_place_order($this->code. '_queryOrder', $orderid . "----查单地址", $query_url);    //日志
        $returnContent = $this->http_post_data($query_url, $params, $header);
        log_place_order($this->code. '_queryOrder', $orderid . "----查单返回", $returnContent);    //日志
        $ans = json_decode($returnContent, true);
        if($ans['status'] ==='success'){
            $re = $this->EditMoney($Order['pay_orderid'], $this->code, 0);
            if ($re !== false) {
                log_place_order($this->code . '_queryOrder', $orderid . "----修改状态", "成功");    //日志
            }else{
                log_place_order($this->code . '_queryOrder', $orderid . "----修改状态", "失败");    //日志
            }
            echo 'OK';
        }
    }

    public function getOAuth($client){
        $redis = $this->redis_connect();
        $authorization_redis = $redis->get('GreyLinesOAuth');
        $authorization = json_decode($authorization_redis,true);
        if(!$authorization_redis || empty($authorization)) {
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

        return $authorization;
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

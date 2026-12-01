<?php

namespace Pay\Controller;

class PakEasypaisaPKRPayController extends PayController
{
    private const CREATE_PATH = '/api/optimized/payin/order/create';
    private $code = 'PakEasypaisaPKRPay';
    private $tradeType = 'EASYPAISA';

    public function __construct()
    {
        parent::__construct();
    }

    // 沿用 H88Pay 的下单和返回格式，PKRPAY 金额为 PKR 原单位。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $order = $this->orderadd([
            'code' => $this->code,
            'title' => 'Easypaisa-PKRPay',
            'exchange' => 1,
            'gateway' => '',
            'orderid' => '',
            'out_trade_id' => $orderid,
            'channel' => $array,
            'body' => I('request.pay_productname', ''),
        ]);
        if (isset($order['status']) && $order['status'] === 'error') {
            $this->showmessage($order['errorcontent']);
            return;
        }
        $gateway = $this->resolveEndpoint($order['gateway'], self::CREATE_PATH);
        $amount = $this->amountNumber($order['amount']);
        $request = [];
        $response = [];
        $beginTime = microtime(true);
        $return_arr = ['status' => 'error', 'msg' => '代收配置或金额错误'];
        if ($gateway !== '' && $amount !== null && !empty($order['mch_id']) && !empty($order['signkey'])) {
            $request = [
                'merchantNo' => (string)$order['mch_id'],
                'merchantOrderNo' => (string)$order['orderid'],
                'amount' => $amount,
                'tradeType' => $this->tradeType,
                'timestamp' => $this->timestamp(),
                'callbackUrl' => (string)$order['notifyurl'],
            ];
            $request['signature'] = $this->sign($request, $order['signkey']);
            log_place_order($this->code, $order['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            log_place_order($this->code, $order['orderid'] . '----提交地址', $gateway);
            $http = $this->postJson($gateway, $request);
            log_place_order($this->code, $order['orderid'] . '----返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $response = json_decode($http['body'], true);
            $result = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
            if ($this->successful($http, $response) && isset($result['merchantOrderNo'], $result['sysOrderNo'], $result['orderAmount'], $result['cashierUrl'])
                && (string)$result['merchantOrderNo'] === (string)$order['orderid']
                && is_string($result['sysOrderNo']) && $result['sysOrderNo'] !== ''
                && $this->sameAmount($result['orderAmount'], $order['amount'])
                && is_string($result['cashierUrl']) && preg_match('#^https?://[^/\s]+#i', $result['cashierUrl'])) {
                $this->savePlatformOrder($order['orderid'], $result['sysOrderNo']);
                // 必须原样返回完整收银台地址，包括 #access；realAmount 仅记日志，不改原订单账务。
                $return_arr = [
                    'status' => 'success', 'H5_url' => $result['cashierUrl'],
                    'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid'],
                    'amount' => sprintf('%.2f', $order['amount']), 'datetime' => date('Y-m-d'),
                ];
            } else {
                $return_arr = ['status' => 'error', 'msg' => isset($response['message']) && is_string($response['message']) && $response['message'] !== ''
                    ? $response['message'] : '下单结果未知，请联系上游确认'];
            }
        }
        try {
            $redis = $this->redis_connect();
            $userpost = json_decode($redis->get('userpost_' . $order['out_trade_id']), true);
            logApiAddReceipt('下游商户提交', __METHOD__, $order['orderid'], $order['out_trade_id'], '/', $userpost, $return_arr, '0', '0', '1', '2');
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $order['orderid'], $order['out_trade_id'], $gateway,
                $request, $response, floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $order['orderid'] . '----日志异常', $exception->getMessage());
        }
        if (isset($array['userid']) && (string)$array['userid'] === '2' && $return_arr['status'] === 'success') {
            echo '<script type="text/javascript">window.location.href='
                . json_encode($return_arr['H5_url'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
        } else {
            echo json_encode($return_arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['merchantOrderNo']) && is_string($data['merchantOrderNo']) ? $data['merchantOrderNo'] : '';
        log_place_order($this->code . '_notifyurl', $orderid, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $order = $this->findOrder($orderid);
        $reply = 'fail';
        $message = '';
        if (!$order) {
            $message = '订单不存在或通道不匹配';
        } elseif ($this->verifyIpWhitelist($order['channel_id'], $orderid) !== true) {
            $message = '回调IP校验失败';
        } elseif (!$this->verifySign($data, $order['key'])) {
            $message = '回调验签失败';
        } elseif (!isset($data['merchantNo'], $data['orderType'], $data['orderNo'], $data['amount'])
            || (string)$data['merchantNo'] !== (string)$order['memberid'] || $data['orderType'] !== 'DS'
            || !is_string($data['orderNo']) || $data['orderNo'] === ''
            || (!empty($order['three_orderid']) && $data['orderNo'] !== $order['three_orderid'])
            || !$this->sameAmount($data['amount'], $order['pay_amount'])) {
            $message = '回调订单信息不匹配';
        } else {
            $state = isset($data['orderStatus']) ? $data['orderStatus'] : '';
            if ($state === 'SUCCESS') {
                $this->savePlatformOrder($orderid, $data['orderNo']);
                if (!in_array((string)$order['pay_status'], ['1', '2'], true)) {
                    $this->EditMoney($orderid, $this->code, 0, $data['orderNo']);
                    $order = $this->findOrder($orderid);
                }
                if ($order && in_array((string)$order['pay_status'], ['1', '2'], true)) {
                    $reply = 'success';
                } else {
                    $message = '本地订单入账未完成，等待重试';
                }
            } elseif (in_array($state, ['INIT', 'PENDING_APPROVAL', 'PROCESSING', 'PAYING'], true)) {
                $reply = 'success';
            } elseif (in_array($state, ['FAIL', 'CLOSE'], true)) {
                if (in_array((string)$order['pay_status'], ['1', '2'], true)) {
                    $message = '终态冲突，请人工核账';
                } else {
                    // 代收失败不入账，仍允许之后的有效成功通知补账。
                    $reply = 'success';
                }
            } else {
                $message = '未知订单状态，保留原状态';
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    // 上游当前没有独立商户订单查询，不能把创建订单或 TID 绑定当成查单成功。
    public function queryOrder($orderid, $memberid, $key)
    {
        return '上游暂未提供独立代收订单查询接口，请使用回调或联系上游确认';
    }

    // 补单 V2 会触发上游匹配；只返回补单结果，本地入账仍由验签回调处理。
    public function supplementOrder($orderid, $tid)
    {
        if (!is_string($tid) || strlen($tid) > 48 || trim($tid) === '') {
            return ['success' => false, 'message' => 'TID参数错误'];
        }
        $order = $this->findOrder($orderid);
        if (!$order) return ['success' => false, 'message' => '本地订单不存在或通道不匹配'];
        $timestamp = $this->timestamp();
        $signed = ['merchantNo' => (string)$order['memberid'], 'merchantOrderNo' => $orderid, 'tid' => $tid, 'timestamp' => $timestamp];
        return $this->payinRequest($order, '/api/optimized/payin/order/supplement/v2',
            ['merchantOrderNo' => $orderid, 'tid' => $tid], [
                'X-Merchant-No: ' . $order['memberid'], 'X-Merchant-Timestamp: ' . $timestamp,
                'X-Merchant-Signature: ' . $this->sign($signed, $order['key']),
            ]);
    }

    // 查询交易号，bind=1 不代表本地订单已付款。只有显式传 true 才请求上游关联本订单。
    public function queryUtr($orderid, $utr, $bindToOrder = false)
    {
        if (!is_string($utr) || strlen($utr) > 32 || strlen(trim($utr)) < 6) {
            return ['success' => false, 'message' => '交易号参数错误'];
        }
        $order = $this->findOrder($orderid);
        if (!$order) return ['success' => false, 'message' => '本地订单不存在或通道不匹配'];
        $request = ['merchantNo' => (string)$order['memberid'], 'utr' => $utr, 'timestamp' => $this->timestamp()];
        if ($bindToOrder === true) {
            if (strlen($orderid) > 50) return ['success' => false, 'message' => '订单号长度超限'];
            $request['orderNo'] = $orderid;
        }
        $request['signature'] = $this->sign($request, $order['key']);
        return $this->payinRequest($order, '/api/optimized/payin/utr/check', $request);
    }

    // 仅查询收款账号是否存在，不代表账号在线或可用。
    public function queryPayeeAccount($orderid, $upi)
    {
        if (!is_string($upi) || trim($upi) === '' || strlen($upi) > 50) {
            return ['success' => false, 'message' => '收款账号参数错误'];
        }
        $order = $this->findOrder($orderid);
        if (!$order) return ['success' => false, 'message' => '本地订单不存在或通道不匹配'];
        $request = ['merchantNo' => (string)$order['memberid'], 'upi' => $upi, 'timestamp' => $this->timestamp()];
        $request['signature'] = $this->sign($request, $order['key']);
        return $this->payinRequest($order, '/api/optimized/payin/upi/check', $request);
    }

    private function payinRequest(array $order, $path, array $request, array $headers = [])
    {
        $channel = M('Channel')->where(['id' => $order['channel_id'], 'code' => $this->code])->find();
        $http = $this->postJson($this->resolveEndpoint(isset($channel['gateway']) ? $channel['gateway'] : '', $path), $request, $headers);
        log_place_order($this->code . '_query', $order['pay_orderid'], json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($response)) {
            return ['success' => false, 'message' => '上游响应异常，结果未知'];
        }
        return $response;
    }

    private function findOrder($orderid)
    {
        if (!is_string($orderid) || !preg_match('/^\d{8}[a-zA-Z0-9_-]*$/D', $orderid)) return [];
        $model = D('Order');
        return (array)$model->table($model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8)))))
            ->where(['pay_orderid' => $orderid, 'pay_tongdao' => $this->code])->find();
    }

    private function savePlatformOrder($orderid, $platformOrder)
    {
        $model = D('Order');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8))));
        $order = $this->findOrder($orderid);
        if ($order && empty($order['three_orderid'])) {
            $saved = $model->table($table)->where(['pay_orderid' => $orderid, 'pay_tongdao' => $this->code,
                '_string' => "(three_orderid IS NULL OR three_orderid = '')"])->save(['three_orderid' => $platformOrder]);
            if ($saved === false) log_place_order($this->code, $orderid . '----保存三方订单号失败', $platformOrder);
        }
    }

    private function sign(array $data, $key)
    {
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if (in_array(strtolower($name), ['sign', 'signature'], true) || $value === null) continue;
            if (!is_scalar($value)) return '';
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
            if (trim($value) === '') continue;
            $parts[] = $name . '=' . $value;
        }
        return base64_encode(hash_hmac('sha256', implode('&', $parts), $key, true));
    }

    private function verifySign(array $data, $key)
    {
        if (!isset($data['signature']) || !is_string($data['signature']) || $data['signature'] === '') return false;
        $expected = $this->sign($data, $key);
        return $expected !== '' && hash_equals($expected, $data['signature']);
    }

    private function amountNumber($amount)
    {
        // 账务库为 decimal(15,4)，允许两位之后的补零，但拒绝实际超过两位的小数。
        if (!is_scalar($amount) || !preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$amount)
            || bccomp((string)$amount, '0', 2) <= 0) return null;
        $normal = bcadd((string)$amount, '0', 2);
        $normal = rtrim(rtrim($normal, '0'), '.');
        $number = strpos($normal, '.') === false ? (int)$normal : (float)$normal;
        // 数字的 JSON 序列化及签名必须一致，不能静默丢失大额精度。
        if ((string)$number !== $normal || json_encode($number) !== $normal) return null;
        return $number;
    }

    private function sameAmount($left, $right)
    {
        return is_scalar($left) && is_scalar($right)
            && preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$left)
            && preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$right)
            && bccomp((string)$left, (string)$right, 2) === 0;
    }

    private function timestamp()
    {
        static $previous = 0;
        $previous = max((int)floor(microtime(true) * 1000), $previous + 1);
        return (string)$previous;
    }

    private function successful(array $http, $response)
    {
        return $http['error'] === '' && $http['http'] === 200 && is_array($response)
            && isset($response['success'], $response['code']) && $response['success'] === true && (string)$response['code'] === '0';
    }

    private function resolveEndpoint($gateway, $path)
    {
        $parts = parse_url(trim((string)$gateway));
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return '';
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data, array $headers = [])
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($url === '' || $json === false) return ['body' => '', 'error' => '请求地址或参数无效', 'http' => 0];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json; charset=utf-8'], $headers),
            CURLOPT_USERAGENT => 'PKRPay/1.0', CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $result = ['body' => $body === false ? '' : $body, 'error' => curl_error($curl), 'http' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE)];
        curl_close($curl);
        return $result;
    }

    private function writeNotifyLog($orderid, array $data, $message)
    {
        log_place_order($this->code . '_notifyurl', $orderid . '----处理结果', $message);
        try {
            logApiAddNotify($orderid, 0, $data, $message);
        } catch (\Exception $exception) {
        }
    }
}

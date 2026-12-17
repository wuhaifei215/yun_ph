<?php

namespace Pay\Controller;

class ShiJiePayController extends PayController
{
    private const CREATE_PATH = '/api/PH/pay/create';
    private const QUERY_PATH = '/api/PH/pay/order/Query';

    private $code = 'ShiJiePay';

    public function __construct()
    {
        parent::__construct();
    }

    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $body = I('request.pay_productname', '');
        $order = $this->orderadd([
            'code' => $this->code,
            'title' => 'ShiJiePay',
            'exchange' => 1,
            'gateway' => '',
            'orderid' => '',
            'out_trade_id' => $orderid,
            'channel' => $array,
            'body' => $body,
        ]);
        if ($order['status'] === 'error') {
            $this->showmessage($order['errorcontent']);
            return;
        }
        $payMethod = isset($order['appid']) && is_scalar($order['appid']) ? trim((string)$order['appid']) : '';
        if ($payMethod === '') {
            $this->showmessage('请在通道APPID配置代收通道编码');
            return;
        }
        $site = !empty($order['unlockdomain']) ? rtrim($order['unlockdomain'], '/') . '/' : $this->_site;
        $request = [
            'mchId' => (string)$order['mch_id'],
            'mchOrderId' => (string)$order['orderid'],
            'amount' => sprintf('%.2f', $order['amount']),
            'payMethod' => $payMethod,
            'notifyUrl' => !empty($order['notifyurl']) ? $order['notifyurl'] : $site . 'Pay_' . $this->code . '_notifyurl.html',
        ];
        if (!empty($order['callbackurl'])) $request['backUrl'] = $order['callbackurl'];
        $request['sign'] = $this->get_sign($request, $order['signkey']);
        $gateway = $this->resolveEndpoint($order['gateway'], self::CREATE_PATH);
        log_place_order($this->code, $order['orderid'] . '----提交地址', $gateway);
        log_place_order($this->code, $order['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        log_place_order($this->code, $order['orderid'] . '----返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $payUrl = isset($response['data']['payUrl']) && is_string($response['data']['payUrl']) ? $response['data']['payUrl'] : '';
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($response)) {
            $result = ['status' => 'error', 'msg' => '响应异常，请使用原订单号查单确认'];
        } elseif (!isset($response['code']) || (string)$response['code'] !== '200') {
            $result = ['status' => 'error', 'msg' => isset($response['message']) && is_string($response['message']) ? $response['message'] : '下单失败'];
        } elseif (!preg_match('#^https?://[^\s]+$#iD', $payUrl)) {
            $result = ['status' => 'error', 'msg' => '未返回有效支付链接'];
        } else {
            $result = ['status' => 'success', 'H5_url' => $payUrl, 'pay_orderid' => $orderid,
                'out_trade_id' => $order['orderid'], 'amount' => sprintf('%.2f', $order['amount']), 'datetime' => date('Y-m-d')];
        }

        try {
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $order['orderid'], $order['out_trade_id'],
                $gateway, $request, is_array($response) ? $response : $http, floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $order['orderid'] . '----日志异常', $exception->getMessage());
        }

        if (isset($array['userid']) && (int)$array['userid'] === 2 && $result['status'] === 'success') {
            header('Location: ' . $result['H5_url']);
        } else {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['mchOrderId']) && is_string($data['mchOrderId']) ? $data['mchOrderId'] : '';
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
        } else {
            $state = isset($data['isPaid']) ? (string)$data['isPaid'] : '';
            if ($state === '1') {
                if (in_array((string)$order['pay_status'], ['1', '2'], true)) {
                    $reply = 'success';
                } else {
                    $this->EditMoney($orderid, $this->code, 0, isset($data['systemOrderNo']) && is_scalar($data['systemOrderNo']) ? (string)$data['systemOrderNo'] : '');
                    $latest = $this->findOrder($orderid);
                    if ($latest && in_array((string)$latest['pay_status'], ['1', '2'], true)) {
                        $reply = 'success';
                    } else {
                        $message = '本地订单入账未完成，等待重试';
                    }
                }
            } elseif ($state === '0') {
                $reply = 'success';
            } else {
                $message = '未知订单状态，保留原状态';
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    // 兼容代收补单入口：确认成功返回1，其他返回上游结果。
    public function queryOrder($orderid, $memberid, $key)
    {
        $order = $this->findOrder($orderid);
        if (!$order) return '本地订单不存在或通道不匹配';
        $channel = M('Channel')->where(['id' => $order['channel_id']])->find();
        $request = ['mchId' => (string)$order['memberid'], 'mchOrderId' => (string)$orderid];
        $request['sign'] = $this->get_sign($request, $order['key']);
        $http = $this->postJson($this->resolveEndpoint(isset($channel['gateway']) ? $channel['gateway'] : '', self::QUERY_PATH), $request);
        log_place_order($this->code . '_queryOrder', $orderid, json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        if ($http['error'] === '' && $http['http'] === 200 && isset($response['code'], $response['data']['isPaid'])
            && (string)$response['code'] === '200' && (string)$response['data']['isPaid'] === '1') return 1;
        return $http['body'] !== '' ? $http['body'] : '查询失败，订单状态未知';
    }

    private function get_sign(array $data, $key)
    {
        unset($data['sign'], $data['pay_md5sign'], $data['key']);
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if ($value === '' || $value === null) continue;
            if (!is_scalar($value)) return '';
            $parts[] = $name . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string)$value);
        }
        $parts[] = 'key=' . $key;
        return md5(implode('&', $parts));
    }

    private function verifySign(array $data, $key)
    {
        return isset($data['sign']) && is_string($data['sign']) && preg_match('/^[a-fA-F0-9]{32}$/D', $data['sign'])
            && hash_equals($this->get_sign($data, $key), strtolower($data['sign']));
    }

    private function findOrder($orderid)
    {
        if (!preg_match('/^\d{8}[a-zA-Z0-9_-]*$/D', (string)$orderid)) return [];
        $model = D('Order');
        return (array)$model->table($model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8)))))
            ->where(['pay_orderid' => $orderid, 'pay_tongdao' => $this->code])->find();
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    private function resolveEndpoint($gateway, $path)
    {
        $parts = parse_url(trim((string)$gateway));
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return '';
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    protected function postJson($url, array $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($url === '' || $json === false) return ['body' => '', 'error' => '请求地址或参数无效', 'http' => 0];
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($curl);
        $result = ['body' => $body === false ? '' : $body, 'error' => curl_error($curl), 'http' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE)];
        curl_close($curl);
        return $result;
    }

    private function writeNotifyLog($orderid, array $data, $message)
    {
        log_place_order($this->code . '_notifyurl', $orderid . '----处理结果', $message);
        try { logApiAddNotify($orderid, 0, $data, $message); } catch (\Exception $exception) {}
    }
}

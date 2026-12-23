<?php

namespace Pay\Controller;

class MCBPayPakEPController extends PayController
{
    private const CREATE_PATH = '/api/xd/collectionOrder';
    private const QUERY_PATH = '/api/xd/queryDsOrder';
    private const TRANSACTION_TYPE = '0005';

    private $code = 'MCBPayPakEP';

    public function __construct()
    {
        parent::__construct();
    }

    // MCBPAY 巴基斯坦Easypaisa代收，金额使用PKR原单位。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $extends = json_decode(base64_decode(I('request.pay_extends', ''), true), true);
        $extends = is_array($extends) ? $extends : [];

        $phone = $this->normalizePhone(isset($extends['phone']) ? $extends['phone'] : (isset($extends['bank_number']) ? $extends['bank_number'] : ''));
        if ($phone === '') {
            $this->showmessage('需要pay_extends中的有效巴基斯坦手机号phone（03开头11位）');
            return;
        }
        $payName = isset($extends['real_name']) && is_string($extends['real_name']) ? trim($extends['real_name']) : '';
        $parameter = [
            'code' => $this->code,
            'title' => 'Easypaisa-MCBPAY',
            'exchange' => 1,
            'gateway' => '',
            'orderid' => '',
            'out_trade_id' => $orderid,
            'channel' => $array,
            'body' => I('request.pay_productname', ''),
        ];
        $order = $this->orderadd($parameter);
        if ($order['status'] === 'error') {
            $this->showmessage($order['errorcontent']);
            return;
        }
        $site = !empty($order['unlockdomain']) ? rtrim($order['unlockdomain'], '/') . '/' : $this->_site;
        $request = [
            'merchantOrderNo' => (string)$order['orderid'],
            'merchantNo' => (string)$order['mch_id'],
            'orderAmount' => sprintf('%.2f', $order['amount']),
            'notifyUrl' => $site . 'Pay_' . $this->code . '_notifyurl.html',
            'phone' => $phone,
            'transactionType' => self::TRANSACTION_TYPE,
            'bankCode' => 'PAY',
            'payCardNo' => $phone,
            'payName' => $payName !== '' ? $payName : 'Customer',
            'isCashier' => true,
        ];
        $request['sign'] = $this->sign($request, $order['signkey']);
        $gateway = $this->resolveEndpoint($order['gateway'], self::CREATE_PATH);
        log_place_order($this->code, $order['orderid'] . '----提交地址', $gateway);
        log_place_order($this->code, $order['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code, $order['orderid'] . '----返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        $result = $this->buildPayResult($response, $http, $orderid, $order, $site);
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
        $response = $this->readRequestData();
        $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        $orderid = isset($data['merchOrderNo']) && is_string($data['merchOrderNo']) ? $data['merchOrderNo'] : '';
        log_place_order($this->code . '_notifyurl', $orderid . '----异步回调', json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $reply = 'fail';
        $message = '';
        $order = $this->findOrder($orderid);
        if (!$order) {
            $message = '订单不存在或通道不匹配';
        } elseif (!$this->verifySign($data, $order['key'])) {
            $message = '签名校验失败';
        } else {
            $state = isset($data['orderState']) ? (string)$data['orderState'] : '';
            if ($state === '0') {
                if (!$this->sameOrderAmount($data['amount'] ?? null, $order['pay_amount'])) {
                    $message = '回调金额与本地订单不一致：amount=' . json_encode($data['amount'] ?? null)
                        . '，pay_amount=' . $order['pay_amount'];
                } elseif (in_array((string)$order['pay_status'], ['1', '2'], true)) {
                    $reply = 'success';
                } else {
                    $updated = $this->EditMoney($orderid, $this->code, 0, isset($data['refNo']) ? $data['refNo'] : '');
                    $latest = $this->findOrder($orderid);
                    if ($updated !== false || ($latest && in_array((string)$latest['pay_status'], ['1', '2'], true))) {
                        $reply = 'success';
                    } else {
                        $message = '本地订单入账未完成，等待重试';
                    }
                }
            } elseif ($state === '8') {
                $message = '订单金额变动，需人工核账';
            } elseif ($state === '1') {
                $reply = 'success';
            } else {
                $message = '未知订单状态:' . $state;
            }
        }
        $this->writeNotifyLog($orderid, $response, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    // 兼容现有代收补单入口：确认成功返回1，其他返回上游结果。
    public function queryOrder($orderid, $memberid, $key)
    {
        $order = $this->findOrder($orderid);
        if (!$order) {
            return '本地订单不存在或通道不匹配';
        }
        $channel = M('Channel')->where(['id' => $order['channel_id']])->find();
        $request = ['orderNo' => (string)$orderid, 'merchNo' => (string)$order['memberid']];
        $request['sign'] = $this->sign($request, $order['key']);
        $gateway = $this->resolveEndpoint(isset($channel['gateway']) ? $channel['gateway'] : '', self::QUERY_PATH);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_queryOrder', $orderid, json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        $data = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
        if ($http['error'] === '' && $http['http'] === 200 && isset($response['code']) && (string)$response['code'] === '200'
            && $this->verifySign($data, $order['key'])
            && isset($data['orderNo'], $data['merchNo'], $data['orderState'])
            && (string)$data['orderNo'] === (string)$orderid && (string)$data['merchNo'] === (string)$order['memberid']
            && (string)$data['orderState'] === '0'
            && $this->sameOrderAmount($data['amount'] ?? null, $order['pay_amount'])) {
            return 1;
        }
        return $http['body'] !== '' ? $http['body'] : '查询失败，订单状态未知';
    }

    private function sameOrderAmount($received, $expected)
    {
        return is_numeric($received)
            && preg_match('/^\d+(?:\.\d{1,4}0*)?\z/', (string)$received)
            && bccomp((string)$received, (string)$expected, 4) == 0;
    }

    private function buildPayResult($response, array $http, $orderid, array $order, $site)
    {
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($response)) {
            return ['status' => 'error', 'msg' => '响应异常，请使用原订单号查单确认'];
        }
        if (!isset($response['code'], $response['success']) || (string)$response['code'] !== '200' || $response['success'] !== true) {
            return ['status' => 'error', 'msg' => isset($response['message']) && is_string($response['message']) ? trim(str_ireplace('MCBPAY', '', $response['message'])) : '下单失败'];
        }
        $data = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
        $payUrl = isset($data['codeUrl']) && is_string($data['codeUrl']) ? $data['codeUrl'] : '';
        $qrCode = isset($data['qrCode']) && is_string($data['qrCode']) ? $data['qrCode'] : '';
        if ($payUrl === '' && $qrCode !== '') {
            $payUrl = $site . 'PayPage.html?sid=' . rawurlencode($order['orderid'])
                . '&amount=' . rawurlencode($order['amount']) . '&qrcode=' . rawurlencode($qrCode);
        }
        if (!preg_match('#^https?://[^\s]+$#iD', $payUrl)) {
            return ['status' => 'error', 'msg' => '未返回有效支付链接或二维码'];
        }
        return ['status' => 'success', 'H5_url' => $payUrl, 'QRcode' => $qrCode, 'pay_orderid' => $orderid,
            'out_trade_id' => $order['orderid'], 'amount' => sprintf('%.2f', $order['amount']), 'datetime' => date('Y-m-d')];
    }

    // 请求保留布尔值并按true/false签名；通知/查单返回只签非空业务字段，零值不可过滤。
    private function sign(array $data, $key, $nonEmptyOnly = false)
    {
        unset($data['sign']);
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if ($nonEmptyOnly && ($value === '' || $value === null)) {
                continue;
            }
            if ($value !== null && !is_scalar($value)) {
                return '';
            }
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
            $parts[] = $name . '=' . $value;
        }
        return strtoupper(md5(implode('&', $parts) . $key));
    }

    private function verifySign(array $data, $key)
    {
        return isset($data['sign']) && is_string($data['sign']) && preg_match('/^[a-fA-F0-9]{32}$/D', $data['sign'])
            && hash_equals($this->sign($data, $key, true), strtoupper($data['sign']));
    }


    private function normalizePhone($phone)
    {
        if (!is_scalar($phone)) return '';
        $phone = preg_replace('/[\s()-]+/', '', trim((string)$phone));
        if (strpos($phone, '+92') === 0) $phone = '0' . substr($phone, 3);
        elseif (strpos($phone, '0092') === 0) $phone = '0' . substr($phone, 4);
        elseif (strpos($phone, '92') === 0) $phone = '0' . substr($phone, 2);
        return preg_match('/^03\d{9}$/D', $phone) ? $phone : '';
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
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return '';
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    protected function postJson($url, array $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($url === '' || $json === false) return ['body' => '', 'error' => '请求地址或参数无效', 'http' => 0];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $result = ['body' => $body === false ? '' : $body, 'error' => curl_error($curl), 'http' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE)];
        curl_close($curl);
        return $result;
    }

    private function writeNotifyLog($orderid, array $response, $message)
    {
        log_place_order($this->code . '_notifyurl', $orderid . '----处理结果', $message);
        try { logApiAddNotify($orderid, 0, $response, $message); } catch (\Exception $exception) {}
    }
}

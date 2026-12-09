<?php

namespace Pay\Controller;

class LinkPayPakEPController extends PayController
{
    private const CHANNEL_CODE = 'LinkPayPakEP';
    private const CHANNEL_TITLE = 'Easypaisa-Linkpay';
    private const BANK_TYPE = 'ep';
    private const CREATE_PATH = '/api/pay/create/order';
    private const QUERY_PATH = '/api/pay/query/order';

    // Linkpay 巴基斯坦钱包代收，金额使用 PKR 原单位。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $extends = I('request.pay_extends', '');
        $decoded = is_string($extends) ? base64_decode($extends, true) : false;
        $extra = $decoded === false ? [] : json_decode($decoded, true);
        $extra = is_array($extra) ? $extra : [];
        $phone = self::normalizePhone($extra['phone'] ?? $extra['bank_number'] ?? '');
        $accountName = isset($extra['real_name']) && is_string($extra['real_name']) ? trim($extra['real_name']) : '';
        $ip = isset($extra['ip']) && is_string($extra['ip']) ? trim($extra['ip']) : '';
        $returnUrl = I('request.pay_callbackurl', '');

        $order = $this->orderadd([
            'code' => self::CHANNEL_CODE,
            'title' => self::CHANNEL_TITLE,
            'exchange' => 1,
            'gateway' => '',
            'orderid' => '',
            'out_trade_id' => $orderid,
            'channel' => $array,
            'body' => I('request.pay_productname', ''),
        ]);
        if ($order['status'] === 'error') {
            $this->showmessage($order['errorcontent']);
            return;
        }
        $amount = self::formatAmount($order['amount']);
        if ($amount === '') {
            $this->showmessage('代收金额须大于零，最多保留两位小数');
            return;
        }

        $merchantId = self::merchantId($order['mch_id']);
        $gateway = self::endpoint($order['gateway'], self::CREATE_PATH);
        $site = !empty($order['unlockdomain']) ? rtrim($order['unlockdomain'], '/') . '/' : $this->_site;
        $notifyUrl = $site . 'Pay_' . self::CHANNEL_CODE . '_notifyurl.html';
        if ($merchantId === null || trim((string)$order['signkey']) === '' || $gateway === '' || !$this->validHttpUrl($notifyUrl)) {
            $this->showmessage('代收配置不完整');
            return;
        }

        $request = [
            'type' => 0,
            'merchantId' => $merchantId,
            'merchantOrderNo' => (string)$order['orderid'],
            'orderAmount' => $amount,
            'bankType' => self::BANK_TYPE,
            'notifyUrl' => $notifyUrl,
        ];
        if ($phone !== '') {
            $request['phone'] = $phone;
        }
        if ($accountName !== '') {
            $request['accountName'] = $accountName;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $request['ip'] = $ip;
        }
        if ($this->validHttpUrl($returnUrl)) {
            $request['returnUrl'] = $returnUrl;
        }
        if (isset($extra['extra']) && is_string($extra['extra']) && trim($extra['extra']) !== '') {
            $request['extra'] = $extra['extra'];
        }
        $request['sign'] = self::makeSignature($request, $order['signkey']);

        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----提交地址', $gateway);
        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $result = $this->buildPayResult($response, $http, $orderid, $order);
        if ($result['status'] === 'success') {
            try {
                $this->rememberUpstreamOrder($order['orderid'], $response['data']['orderNo']);
            } catch (\Exception $exception) {
                log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----保存上游订单号失败', $exception->getMessage());
            }
        }

        // 日志保留排查所需订单字段，不记录签名和付款人信息。
        unset($request['sign'], $request['phone'], $request['accountName'], $request['ip'], $request['extra']);
        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----返回', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            logApiAddReceipt('订单提交上游' . self::CHANNEL_CODE, __METHOD__, $order['orderid'], $order['out_trade_id'],
                $gateway, $request, $result, floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----日志异常', $exception->getMessage());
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
        $payload = $this->readRequestData();
        $orderid = isset($payload['mchOrderNo']) && is_string($payload['mchOrderNo']) ? $payload['mchOrderNo'] : '';
        try {
            $message = $this->settleNotification($orderid, $payload);
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid . '----处理异常', $exception->getMessage());
            $message = '本地订单入账未完成';
        }
        $logData = array_intersect_key($payload, array_flip(['code', 'mchId', 'mchOrderNo', 'orderNo', 'orderAmount', 'realAmount']));
        log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid, $message);
        try {
            logApiAddNotify($orderid, 0, $logData, $message);
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid . '----日志异常', $exception->getMessage());
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $message === 'success' ? 'success' : 'fail';
    }

    // 兼容现有代收补单入口，确认成功时返回 1。
    public function queryOrder($orderid, $memberid, $key)
    {
        $order = $this->findOrder($orderid);
        if (!$order) {
            return '本地订单不存在或通道不匹配';
        }
        $merchantId = self::merchantId($order['memberid']);
        $channel = M('Channel')->where(['id' => $order['channel_id']])->find();
        $gateway = self::endpoint($channel['gateway'] ?? '', self::QUERY_PATH);
        if ($merchantId === null || trim((string)$order['key']) === '' || $gateway === '') {
            return '查单配置不完整';
        }

        $request = ['type' => 0, 'merchantId' => $merchantId, 'merchantOrderNo' => (string)$orderid];
        $request['sign'] = self::makeSignature($request, $order['key']);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        log_place_order(self::CHANNEL_CODE . '_queryOrder', $orderid, $http['body']);
        $data = $response['data'] ?? [];
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($data)
            || !isset($response['code']) || (string)$response['code'] !== '200') {
            return '查单失败，订单状态未知';
        }
        if (!isset($data['merchantId'], $data['merchantOrderNo'], $data['orderAmount'], $data['status'])
            || self::merchantId($data['merchantId']) !== $merchantId
            || $data['merchantOrderNo'] !== (string)$orderid
            || !self::sameAmount($data['orderAmount'], $order['pay_amount'])) {
            return '查单响应与本地订单不一致';
        }
        if (!in_array($data['status'], [2, 4, '2', '4'], true)) {
            return $http['body'];
        }
        if (!isset($data['realAmount']) || !self::sameAmount($data['realAmount'], $order['pay_amount'])) {
            return '上游实付金额缺失或与本地订单不一致，请核账';
        }
        return 1;
    }

    private function buildPayResult($response, array $http, $orderid, array $order)
    {
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($response)) {
            return ['status' => 'error', 'msg' => '响应异常，请使用原订单号查单确认'];
        }
        if (!isset($response['code']) || (string)$response['code'] !== '200') {
            $message = isset($response['message']) && is_string($response['message']) ? trim($response['message']) : '';
            return ['status' => 'error', 'msg' => $message !== '' ? $message : '下单失败'];
        }
        $data = $response['data'] ?? [];
        if (!is_array($data) || !isset($data['orderNo'], $data['orderAmount'], $data['payUrl'])
            || !is_string($data['orderNo']) || trim($data['orderNo']) === ''
            || !self::sameAmount($data['orderAmount'], $order['amount'])
            || !$this->validHttpUrl($data['payUrl'])) {
            return ['status' => 'error', 'msg' => '上游收银台或订单信息异常，请使用原订单号查单确认'];
        }
        return [
            'status' => 'success',
            'H5_url' => $data['payUrl'],
            'QRcode' => '',
            'pay_orderid' => $orderid,
            'out_trade_id' => $order['orderid'],
            'amount' => self::formatAmount($order['amount']),
            'datetime' => date('Y-m-d'),
        ];
    }

    private function settleNotification($orderid, array $data)
    {
        $order = $this->findOrder($orderid);
        if (!$order) {
            return '本地订单不存在或通道不匹配';
        }
        if (!self::verifySignature($data, $order['key'])) {
            return '回调验签失败';
        }
        $upstreamOrder = $data['orderNo'] ?? '';
        $merchantId = self::merchantId($order['memberid']);
        if (!isset($data['code'], $data['mchId'], $data['orderAmount'])
            || !in_array($data['code'], [1, '1'], true)
            || $merchantId === null || self::merchantId($data['mchId']) !== $merchantId
            || !is_string($upstreamOrder) || trim($upstreamOrder) === ''
            || (!empty($order['three_orderid']) && $upstreamOrder !== (string)$order['three_orderid'])
            || !self::sameAmount($data['orderAmount'], $order['pay_amount'])) {
            return '回调订单信息不匹配';
        }
        if (array_key_exists('realAmount', $data) && !self::sameAmount($data['realAmount'], $order['pay_amount'])) {
            return '上游实付金额与本地订单不一致，请核账';
        }
        if (in_array((string)$order['pay_status'], ['1', '2'], true)) {
            return 'success';
        }
        // 部分回调省略实付金额，先查原单确认金额后再入账。
        if (!array_key_exists('realAmount', $data) && $this->queryOrder($orderid, $order['memberid'], $order['key']) !== 1) {
            return '回调缺少实付金额，查单未能确认，请核账';
        }
        $this->rememberUpstreamOrder($orderid, $upstreamOrder);
        $order = $this->findOrder($orderid);
        if (!$order || (!empty($order['three_orderid']) && (string)$order['three_orderid'] !== $upstreamOrder)) {
            return '回调平台单号不匹配';
        }
        $trxId = isset($data['trxId']) && is_string($data['trxId']) ? $data['trxId'] : '';
        $this->EditMoney($orderid, self::CHANNEL_CODE, 0, $trxId);
        $latest = $this->findOrder($orderid);
        return $latest && in_array((string)$latest['pay_status'], ['1', '2'], true) ? 'success' : '本地订单入账未完成';
    }

    private function findOrder($orderid)
    {
        if (!is_string($orderid) || !preg_match('/^\d{8}[a-zA-Z0-9_-]*$/D', $orderid) || strtotime(substr($orderid, 0, 8)) === false) {
            return [];
        }
        $order = $this->getOrder($orderid);
        return $order && $order['pay_tongdao'] === self::CHANNEL_CODE ? $order : [];
    }

    private function rememberUpstreamOrder($orderid, $upstreamOrder)
    {
        $model = D('Order');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8))));
        $model->table($table)->where([
            'pay_orderid' => $orderid,
            'pay_tongdao' => self::CHANNEL_CODE,
            '_string' => "(three_orderid IS NULL OR three_orderid = '')",
        ])->save(['three_orderid' => $upstreamOrder]);
    }

    private function validHttpUrl($url)
    {
        return is_string($url) && !preg_match('/\s/', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['https', 'http'], true);
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data)
    {
        if ($url === '' || ($json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
            return ['body' => '', 'error' => '请求地址或参数无效', 'http' => 0];
        }
        $curl = curl_init($url);
        if ($curl === false) {
            return ['body' => '', 'error' => 'HTTP 客户端初始化失败', 'http' => 0];
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=UTF-8', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($curl);
        $result = [
            'body' => $body === false ? '' : $body,
            'error' => curl_error($curl),
            'http' => (int) curl_getinfo($curl, CURLINFO_HTTP_CODE),
        ];
        curl_close($curl);
        return $result;
    }

    private static function makeSignature(array $data, $secret): string
    {
        if (!is_string($secret) || trim($secret) === '') {
            return '';
        }

        unset($data['sign']);
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if ($value === null) {
                continue;
            }
            if (!is_scalar($value)) {
                return '';
            }
            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            if (trim($text) !== '') {
                $parts[] = $name . '=' . $text;
            }
        }
        $parts[] = 'secret=' . $secret;
        return md5(implode('&', $parts));
    }

    private static function verifySignature(array $data, $secret): bool
    {
        $signature = $data['sign'] ?? null;
        if (!is_string($signature) || !preg_match('/\A[0-9a-fA-F]{32}\z/', $signature)) {
            return false;
        }
        $expected = self::makeSignature($data, $secret);
        return $expected !== '' && hash_equals($expected, strtolower($signature));
    }

    private static function endpoint($base, $path): string
    {
        $base = is_string($base) ? trim($base) : '';
        if (!filter_var($base, FILTER_VALIDATE_URL)) {
            return '';
        }
        $parts = parse_url($base);
        if (empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['scheme']) !== 'https') {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    private static function merchantId($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', trim($value))) {
            return null;
        }
        $digits = ltrim(trim($value), '0');
        $id = (int) $digits;
        // 平台要求 JSON 整数，避免转换时超出本机整数范围。
        return $id > 0 && (string) $id === $digits ? $id : null;
    }

    private static function normalizePhone($value): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $phone = preg_replace('/[\s()-]+/', '', trim((string) $value));
        $phone = preg_replace('/\A(?:\+92|0092|92)(?=3[0-9]{9}\z)/', '0', $phone);
        return preg_match('/\A03[0-9]{9}\z/', $phone) ? $phone : '';
    }

    private static function formatAmount($value): string
    {
        $amount = self::decimalAmount($value);
        return $amount !== '' && $amount !== '0.00' ? $amount : '';
    }

    private static function sameAmount($left, $right): bool
    {
        $left = self::decimalAmount($left);
        return $left !== '' && $left === self::decimalAmount($right);
    }

    private static function decimalAmount($value): string
    {
        if (is_float($value)) {
            $value = json_encode($value);
        } elseif (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', trim($value), $matches)) {
            return '';
        }
        $integer = ltrim($matches[1], '0');
        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($fraction) > 2) {
            return '';
        }
        return ($integer === '' ? '0' : $integer) . '.' . str_pad($fraction, 2, '0');
    }
}

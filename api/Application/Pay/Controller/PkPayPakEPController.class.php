<?php

namespace Pay\Controller;

class PkPayPakEPController extends PayController
{
    private const CHANNEL_CODE = 'PkPayPakEP';
    private const CHANNEL_TITLE = 'Easypaisa-PkPay';
    private const BANK_TYPE = 'ep';
    private const QUERY_PATH = '/api/payIn/query';
    private const BALANCE_PATH = '/api/balance';

    // PkPay 巴基斯坦钱包代收，金额使用 PKR 原单位。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $extends = I('request.pay_extends', '');
        $decoded = is_string($extends) ? base64_decode($extends, true) : false;
        $extra = $decoded === false ? [] : json_decode($decoded, true);
        $extra = is_array($extra) ? $extra : [];
        $phone = self::normalizePhone($extra['phone'] ?? $extra['bank_number'] ?? '');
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
        $gateway = self::endpoint($order['gateway']);
        if ($merchantId === null || trim((string)$order['signkey']) === '' || $gateway === '') {
            $this->showmessage('代收配置不完整');
            return;
        }

        $request = [
            'merchNo' => $merchantId,
            'orderNo' => (string)$order['orderid'],
            'amount' => $amount,
            'currency' => 'PKR',
            'wallet' => self::BANK_TYPE,
        ];
        if ($phone !== '') {
            $request['payAccount'] = $phone;
        }
        $request['sign'] = self::makeSignature($request, $order['signkey']);

        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----提交地址', $gateway);
        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $result = $this->buildPayResult($response, $http, $orderid, $order);
        if (($result['out_trade_id'] ?? null) === $order['orderid']) {
            try {
                $this->rememberUpstreamOrder($order['orderid'], $response['data']['businessNo']);
            } catch (\Exception $exception) {
                log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----保存上游订单号失败', $exception->getMessage());
            }
        }

        // 日志保留排查所需订单字段，不记录签名和付款人信息。
        unset($request['sign'], $request['payAccount']);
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
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $orderid = isset($data['orderNo']) && is_string($data['orderNo']) ? $data['orderNo'] : '';
        try {
            $message = $this->settleNotification($orderid, $payload);
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid . '----处理异常', $exception->getMessage());
            $message = '本地订单入账未完成';
        }
        $logData = array_intersect_key($data, array_flip(['merchNo', 'orderNo', 'businessNo', 'amount', 'orderState', 'realAmount', 'upiFlag']));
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

        $request = ['merchNo' => $merchantId, 'orderNo' => $orderid];
        $request['sign'] = self::makeSignature($request, $order['key']);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $data = $response['data'] ?? null;
        log_place_order(self::CHANNEL_CODE . '_queryOrder', $orderid, json_encode([
            'http' => $http['http'],
            'orderState' => is_array($data) ? ($data['orderState'] ?? null) : null,
        ], JSON_UNESCAPED_UNICODE));
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($data)
            || !in_array($response['code'] ?? null, [0, '0'], true)
            || !self::verifySignature($data, $order['key'])) {
            return '查单失败，订单状态未知';
        }
        $upstreamOrder = $data['businessNo'] ?? '';
        if (($data['merchNo'] ?? null) !== $merchantId || ($data['orderNo'] ?? null) !== $orderid
            || !is_string($upstreamOrder) || trim($upstreamOrder) === ''
            || (!empty($order['three_orderid']) && $upstreamOrder !== (string)$order['three_orderid'])
            || !self::sameAmount($data['amount'] ?? null, $order['pay_amount'])) {
            return '查单响应与本地订单不一致';
        }
        if (!in_array($data['orderState'] ?? null, [3, '3'], true)) {
            return '上游订单未确认支付成功';
        }
        if (array_key_exists('realAmount', $data) && !self::sameAmount($data['realAmount'], $order['pay_amount'])) {
            return '上游实付金额与本地订单不一致，请核账';
        }
        return 1;
    }

    public function queryBalance2($config)
    {
        // ThinkPHP 会将 URL 参数绑定到公开操作，余额配置只接受内部调用。
        if (PHP_SAPI !== 'cli' && defined('ACTION_NAME') && strcasecmp(ACTION_NAME, __FUNCTION__) === 0) {
            return ['resultCode' => '1', 'msg' => '余额查询配置无效'];
        }
        $merchantId = self::merchantId($config['mch_id'] ?? null);
        $secret = $config['signkey'] ?? null;
        $gateway = self::endpoint($config['gateway'] ?? $config['serverreturn'] ?? '', self::BALANCE_PATH);
        if ($merchantId === null || !is_string($secret) || trim($secret) === '' || $gateway === '') {
            return ['resultCode' => '1', 'msg' => '余额查询配置不完整'];
        }

        $request = ['merchNo' => $merchantId];
        $request['sign'] = self::makeSignature($request, $secret);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $data = $response['data'] ?? null;
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($data)
            || !in_array($response['code'] ?? null, [0, '0'], true)
            || (array_key_exists('sign', $data) && !self::verifySignature($data, $secret))
            || (array_key_exists('merchNo', $data) && $data['merchNo'] !== $merchantId)) {
            return ['resultCode' => '1', 'msg' => '余额查询失败'];
        }
        $balance = $data['balance'] ?? null;
        $frozen = $data['froBal'] ?? null;
        if (!is_numeric($balance) || !is_numeric($frozen)
            || !preg_match('/^\d+(?:\.\d+)?$/D', (string)$balance)
            || !preg_match('/^\d+(?:\.\d+)?$/D', (string)$frozen)) {
            return ['resultCode' => '1', 'msg' => '上游余额数据异常'];
        }
        return ['resultCode' => '0', 'balance' => $balance, 'freezeBalance' => $frozen, 'currency' => 'PKR'];
    }

    public function queryBalance()
    {
        if (!IS_AJAX) {
            return;
        }
        isLogin();

        $where = ['code' => self::CHANNEL_CODE];
        $accountId = I('post.id', 0, 'intval');
        $account = null;
        if ($accountId > 0) {
            $account = M('ChannelAccount')->where(['id' => $accountId])->find();
            if (!$account) {
                $this->ajaxReturn(['status' => 0, 'msg' => '代收通道账号不存在']);
                return;
            }
            $where['id'] = $account['channel_id'];
        }
        $config = M('Channel')->where($where)->find();
        if (!$config) {
            $this->ajaxReturn(['status' => 0, 'msg' => '代收通道配置不存在']);
            return;
        }
        if ($account) {
            $config['mch_id'] = $account['mch_id'];
            $config['signkey'] = $account['signkey'];
        }

        $result = $this->queryBalance2($config);
        if ($result['resultCode'] !== '0') {
            $this->ajaxReturn(['status' => 0, 'msg' => $result['msg']]);
            return;
        }
        $balance = htmlspecialchars((string)$result['balance'], ENT_QUOTES, 'UTF-8');
        $frozen = htmlspecialchars((string)$result['freezeBalance'], ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<table class="hovertable">
    <tr><th>说明</th><th>值</th></tr>
    <tr><td>可用余额</td><td>$balance PKR</td></tr>
    <tr><td>冻结余额</td><td>$frozen PKR</td></tr>
</table>
HTML;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function buildPayResult($response, array $http, $orderid, array $order)
    {
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($response)) {
            return ['status' => 'error', 'msg' => '响应异常，请使用原订单号查单确认'];
        }
        if (!in_array($response['code'] ?? null, [0, '0'], true)) {
            $message = isset($response['msg']) && is_string($response['msg']) ? trim($response['msg']) : '';
            return ['status' => 'error', 'msg' => $message !== '' ? $message : '下单失败'];
        }
        $data = $response['data'] ?? null;
        if (!is_array($data) || !self::verifySignature($data, $order['signkey'])
            || ($data['merchNo'] ?? null) !== self::merchantId($order['mch_id'])
            || ($data['orderNo'] ?? null) !== (string)$order['orderid']
            || !isset($data['businessNo']) || !is_string($data['businessNo']) || trim($data['businessNo']) === ''
            || !self::sameAmount($data['amount'] ?? null, $order['amount'])
            || !in_array($data['orderState'] ?? null, [0, 1, 2, 3, 4, 5, '0', '1', '2', '3', '4', '5'], true)) {
            return ['status' => 'error', 'msg' => '上游订单信息异常，请使用原订单号查单确认'];
        }
        if (in_array($data['orderState'], [4, 5, '4', '5'], true)) {
            return ['status' => 'error', 'msg' => '上游订单关闭或支付失败'];
        }
        if (!$this->validHttpUrl($data['pay_url'] ?? null)) {
            return [
                'status' => 'error',
                'msg' => '上游订单已创建，收银台尚未分配，请查询原订单',
                'pay_orderid' => $orderid,
                'out_trade_id' => $order['orderid'],
            ];
        }
        return [
            'status' => 'success',
            'H5_url' => $data['pay_url'],
            'QRcode' => '',
            'pay_orderid' => $orderid,
            'out_trade_id' => $order['orderid'],
            'amount' => self::formatAmount($order['amount']),
            'datetime' => date('Y-m-d'),
        ];
    }

    private function settleNotification($orderid, array $payload)
    {
        $order = $this->findOrder($orderid);
        if (!$order) {
            return '本地订单不存在或通道不匹配';
        }
        $data = $payload['data'] ?? null;
        if (!in_array($payload['code'] ?? null, [0, '0'], true) || !is_array($data)
            || !self::verifySignature($data, $order['key'])) {
            return '回调验签失败';
        }
        $merchantId = self::merchantId($order['memberid']);
        if ($merchantId === null || ($data['merchNo'] ?? null) !== $merchantId) {
            return '回调商户信息不匹配';
        }

        $upstreamOrder = $data['businessNo'] ?? '';
        $state = $data['orderState'] ?? null;
        $accountOnly = in_array($data['upiFlag'] ?? null, [1, '1'], true);
        if ($accountOnly) {
            if (!isset($data['receiveAccount']) || !is_string($data['receiveAccount']) || trim($data['receiveAccount']) === '') {
                return '回调收款账号缺失';
            }
            if ($upstreamOrder !== '') {
                if (!is_string($upstreamOrder) || trim($upstreamOrder) === ''
                    || (!empty($order['three_orderid']) && $upstreamOrder !== (string)$order['three_orderid'])) {
                    return '回调平台单号不匹配';
                }
                $this->rememberUpstreamOrder($orderid, $upstreamOrder);
            }
            return 'success';
        }

        if (!is_string($upstreamOrder) || trim($upstreamOrder) === ''
            || (!empty($order['three_orderid']) && $upstreamOrder !== (string)$order['three_orderid'])
            || !self::sameAmount($data['amount'] ?? null, $order['pay_amount'])
            || !in_array($state, [0, 1, 2, 3, 4, 5, '0', '1', '2', '3', '4', '5'], true)) {
            return '回调订单信息不匹配';
        }
        if (!in_array($state, [3, '3'], true)) {
            return 'success';
        }
        if (array_key_exists('realAmount', $data) && !self::sameAmount($data['realAmount'], $order['pay_amount'])) {
            return '上游实付金额与本地订单不一致，请核账';
        }
        if (in_array((string)$order['pay_status'], ['1', '2'], true)) {
            return 'success';
        }
        $this->rememberUpstreamOrder($orderid, $upstreamOrder);
        $order = $this->findOrder($orderid);
        if (!$order || (string)$order['three_orderid'] !== $upstreamOrder) {
            return '回调平台单号不匹配';
        }
        $trxId = isset($data['utr']) && is_string($data['utr']) ? $data['utr'] : '';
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
            if ($text !== '') {
                $parts[] = $name . '=' . $text;
            }
        }
        return md5(implode('&', $parts) . $secret);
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

    private static function endpoint($base, $path = ''): string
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

        // 下单使用后台配置的完整地址，查询和余额接口使用指定路径。
        if ($path === '') {
            return $base;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    private static function merchantId($value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string)$value);
        return preg_match('/\A[A-Za-z0-9]+\z/', $value) ? $value : null;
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

<?php

namespace Pay\Controller;

class PkPayPakEPController extends PayController
{
    private const CHANNEL_CODE = 'PkPayPakEP';
    private const CHANNEL_TITLE = 'Easypaisa-PkPay';
    private const BANK_TYPE = 'EASYPAISA';
    private const CREATE_SCOPE = '/gateway/pk/v1/collections';
    private const QUERY_SCOPE = '/gateway/pk/v1/collections/status';
    private const BALANCE_SCOPE = '/gateway/pk/v1/wallet/balance';
    private const QUERY_PATH = '/api/gateway/pk/v1/collections/status';
    private const BALANCE_PATH = '/api/gateway/pk/v1/wallet/balance';

    // PkPay 巴基斯坦钱包代收，金额使用 PKR 原单位。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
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
        if ($amount === '' || !is_string($order['orderid']) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $order['orderid'])) {
            $this->showmessage('代收金额或订单号格式错误');
            return;
        }

        $merchantId = self::merchantId($order['mch_id']);
        $gateway = self::endpoint($order['gateway']);
        $site = !empty($order['unlockdomain']) ? rtrim($order['unlockdomain'], '/') . '/' : $this->_site;
        $notifyUrl = $site . 'Pay_' . self::CHANNEL_CODE . '_notifyurl.html';
        if ($merchantId === null || !is_string($order['signkey']) || $order['signkey'] === ''
            || $gateway === '' || !$this->validHttpUrl($notifyUrl) || strlen($notifyUrl) > 2048
            || parse_url($notifyUrl, PHP_URL_FRAGMENT) !== null) {
            $this->showmessage('代收配置不完整');
            return;
        }

        $request = [
            'merchant_id' => $merchantId,
            'reference' => $order['orderid'],
            'amount_pkr' => $amount,
            'rail' => self::BANK_TYPE,
            'callback_url' => $notifyUrl,
        ];
        $request['auth_tag'] = self::makeSignature($request, $order['signkey'], self::CREATE_SCOPE);

        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----提交地址', $gateway);
        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $signatureDebug = $this->signatureFailureDetails($request, $response, $order['signkey'], self::CREATE_SCOPE);
        $result = $this->buildPayResult($response, $http, $orderid, $order);
        if (($result['out_trade_id'] ?? null) === $order['orderid']) {
            try {
                if (!$this->rememberUpstreamOrder($order['orderid'], $response['transaction_id'])) {
                    $result = ['status' => 'error', 'msg' => '上游订单已受理，平台单号保存待确认，请使用原订单号查单确认',
                        'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid']];
                }
            } catch (\Exception $exception) {
                log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----保存上游订单号失败', $exception->getMessage());
                $result = ['status' => 'error', 'msg' => '上游订单已受理，平台单号保存待确认，请使用原订单号查单确认',
                    'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid']];
            }
        }

        // 日志保留排查所需订单字段，不记录签名和付款人信息。
        unset($request['auth_tag']);
        $logResult = $result;
        if ($signatureDebug !== []) {
            $logResult['signature_debug'] = $signatureDebug;
        }
        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----返回', json_encode($logResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            logApiAddReceipt('订单提交上游' . self::CHANNEL_CODE, __METHOD__, $order['orderid'], $order['out_trade_id'],
                $gateway, $request, $logResult, floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE, $order['orderid'] . '----日志异常', $exception->getMessage());
        }

        if (isset($array['userid']) && (int)$array['userid'] === 2 && $result['status'] === 'success' && $result['H5_url'] !== '') {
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
        $orderid = isset($payload['reference']) && is_string($payload['reference']) ? $payload['reference'] : '';
        try {
            $message = $this->settleNotification($orderid, $payload);
        } catch (\Exception $exception) {
            log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid . '----处理异常', $exception->getMessage());
            $message = '本地订单入账未完成';
        }
        $logData = array_intersect_key($payload, array_flip(['event', 'currency', 'merchant_id', 'reference', 'transaction_id',
            'amount_pkr', 'settled_pkr', 'receipt_id', 'state', 'failure_reason']));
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
        if ($merchantId === null || !is_string($order['key']) || $order['key'] === '' || $gateway === '') {
            return '查单配置不完整';
        }

        $request = ['merchant_id' => $merchantId, 'reference' => $orderid];
        $request['auth_tag'] = self::makeSignature($request, $order['key'], self::QUERY_SCOPE);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $this->signatureFailureDetails($request, $response, $order['key'], self::QUERY_SCOPE, $order);
        log_place_order(self::CHANNEL_CODE . '_queryOrder', $orderid, json_encode([
            'http' => $http['http'],
            'state' => is_array($response) && is_string($response['state'] ?? null) ? $response['state'] : null,
        ], JSON_UNESCAPED_UNICODE));
        if ($http['error'] !== '' || !is_array($response)) {
            return '查单失败，订单状态未知';
        }
        if (($response['outcome'] ?? null) !== 'OK') {
            $message = is_string($response['description'] ?? null) && $response['description'] !== ''
                ? $response['description'] : '查单未确认，请保留原订单';
            return is_string($response['outcome'] ?? null) && $response['outcome'] !== ''
                ? $response['outcome'] . '：' . $message : $message;
        }
        if ($http['http'] !== 200 || !self::verifySignature($response, $order['key'], 'response:' . self::QUERY_SCOPE)) {
            return '查单失败，订单状态未知';
        }
        if (($response['merchant_id'] ?? null) !== $merchantId || ($response['reference'] ?? null) !== $orderid
            || ($response['currency'] ?? null) !== 'PKR'
            || (isset($response['transaction_id']) && ($response['transaction_id'] === ''
                || (!empty($order['three_orderid']) && $response['transaction_id'] !== (string)$order['three_orderid'])))
            || !self::sameAmount($response['amount_pkr'] ?? null, $order['pay_amount'])) {
            return '查单响应与本地订单不一致';
        }
        if (in_array($response['state'] ?? null, ['PARTIAL', 'REVERSED'], true)) {
            return '上游订单需人工核账：' . $response['state'];
        }
        if (($response['state'] ?? null) !== 'SUCCEEDED') {
            return '上游订单未确认支付成功';
        }
        if (array_key_exists('settled_pkr', $response) && !self::sameAmount($response['settled_pkr'], $order['pay_amount'])) {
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
        if ($merchantId === null || !is_string($secret) || $secret === '' || $gateway === '') {
            return ['resultCode' => '1', 'msg' => '余额查询配置不完整'];
        }

        $request = ['merchant_id' => $merchantId];
        $request['auth_tag'] = self::makeSignature($request, $secret, self::BALANCE_SCOPE);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        $this->signatureFailureDetails($request, $response, $secret, self::BALANCE_SCOPE, [
            'channel_id' => $config['id'] ?? null,
            'account_id' => $config['_pkpay_account_id'] ?? null,
        ]);
        if ($http['error'] !== '' || !is_array($response)) {
            return ['resultCode' => '1', 'msg' => '余额查询结果待确认'];
        }
        if (($response['outcome'] ?? null) !== 'OK') {
            $message = is_string($response['description'] ?? null) && $response['description'] !== ''
                ? $response['description'] : '余额查询失败';
            if (is_string($response['outcome'] ?? null) && $response['outcome'] !== '') {
                $message = $response['outcome'] . '：' . $message;
            }
            return ['resultCode' => '1', 'msg' => $message];
        }
        if ($http['http'] !== 200
            || !self::verifySignature($response, $secret, 'response:' . self::BALANCE_SCOPE)
            || ($response['currency'] ?? null) !== 'PKR' || ($response['merchant_id'] ?? null) !== $merchantId) {
            return ['resultCode' => '1', 'msg' => '余额查询失败'];
        }
        $balance = self::decimalAmount($response['available_pkr'] ?? null);
        if ($balance === '') {
            return ['resultCode' => '1', 'msg' => '上游余额数据异常'];
        }
        return ['resultCode' => '0', 'balance' => $balance, 'freezeBalance' => '', 'currency' => 'PKR'];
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
            $config['_pkpay_account_id'] = $account['id'];
        }

        $result = $this->queryBalance2($config);
        if ($result['resultCode'] !== '0') {
            $this->ajaxReturn(['status' => 0, 'msg' => $result['msg']]);
            return;
        }
        $balance = htmlspecialchars((string)$result['balance'], ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<table class="hovertable">
    <tr><th>说明</th><th>值</th></tr>
    <tr><td>可用余额</td><td>$balance PKR</td></tr>
</table>
HTML;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function buildPayResult($response, array $http, $orderid, array $order)
    {
        if ($http['error'] !== '' || !is_array($response)) {
            return ['status' => 'error', 'msg' => '响应异常，请使用原订单号查单确认'];
        }
        if (($response['outcome'] ?? null) !== 'OK') {
            $message = isset($response['description']) && is_string($response['description']) ? $response['description'] : '';
            if (is_string($response['outcome'] ?? null) && $response['outcome'] !== '') {
                $message = $response['outcome'] . ($message !== '' ? '：' . $message : '');
            }
            if (in_array($response['outcome'] ?? null, ['INVALID_REQUEST', 'AUTH_FAILED', 'REJECTED'], true)) {
                return ['status' => 'error', 'msg' => $message !== '' ? $message : '下单未受理'];
            }
            return ['status' => 'error', 'msg' => ($message !== '' ? $message . '；' : '') . '下单结果待确认，请使用原订单号查单确认'];
        }
        if ($http['http'] !== 200 || !self::verifySignature($response, $order['signkey'], 'response:' . self::CREATE_SCOPE)
            || ($response['merchant_id'] ?? null) !== self::merchantId($order['mch_id'])
            || ($response['reference'] ?? null) !== $order['orderid']
            || ($response['currency'] ?? null) !== 'PKR'
            || !isset($response['transaction_id']) || $response['transaction_id'] === ''
            || (isset($response['amount_pkr']) && !self::sameAmount($response['amount_pkr'], $order['amount']))) {
            return ['status' => 'error', 'msg' => '上游订单信息异常，请使用原订单号查单确认'];
        }
        $state = $response['state'] ?? 'PENDING';
        if ($state === 'FAILED') {
            return ['status' => 'error', 'msg' => '上游订单支付失败',
                'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid'], 'state' => $state];
        }
        if (in_array($state, ['PARTIAL', 'REVERSED'], true)) {
            return ['status' => 'error', 'msg' => '上游订单需人工核账：' . $state,
                'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid'], 'state' => $state];
        }
        if (!in_array($state, ['PENDING', 'SUCCEEDED'], true)) {
            return ['status' => 'error', 'msg' => '上游订单状态待确认，请使用原订单号查单确认',
                'pay_orderid' => $orderid, 'out_trade_id' => $order['orderid'], 'state' => $state];
        }
        $payUrl = $this->validHttpUrl($response['checkout_url'] ?? null) ? $response['checkout_url'] : '';
        $appLink = $this->validAppLink($response['app_link'] ?? null) ? $response['app_link'] : '';
        $qrCode = $response['qr_payload'] ?? '';
        if ($payUrl === '' && $appLink === '' && $qrCode === '') {
            return [
                'status' => 'error',
                'msg' => '上游订单已受理，支付信息尚未分配，请使用原订单号查单确认',
                'pay_orderid' => $orderid,
                'out_trade_id' => $order['orderid'],
                'state' => $response['state'] ?? 'PENDING',
            ];
        }
        $result = [
            'status' => 'success',
            'H5_url' => $payUrl !== '' ? $payUrl : $appLink,
            'QRcode' => $qrCode,
            'pay_orderid' => $orderid,
            'out_trade_id' => $order['orderid'],
            'amount' => self::formatAmount($order['amount']),
            'datetime' => date('Y-m-d'),
        ];
        if ($qrCode !== '') {
            $result['qr_payload'] = $qrCode;
        }
        if ($appLink !== '') {
            $result['app_link'] = $appLink;
        }
        if (isset($response['state'])) {
            $result['state'] = $response['state'];
        }
        return $result;
    }

    private function settleNotification($orderid, array $payload)
    {
        $order = $this->findOrder($orderid);
        if (!$order) {
            return '本地订单不存在或通道不匹配';
        }
        if (!self::verifySignature($payload, $order['key'], 'notification')) {
            return '回调验签失败';
        }
        $merchantId = self::merchantId($order['memberid']);
        if ($merchantId === null || ($payload['merchant_id'] ?? null) !== $merchantId
            || ($payload['event'] ?? null) !== 'COLLECTION_UPDATED' || ($payload['currency'] ?? null) !== 'PKR'
            || ($payload['reference'] ?? null) !== $orderid) {
            return '回调商户信息不匹配';
        }

        $upstreamOrder = $payload['transaction_id'] ?? '';
        $state = $payload['state'] ?? null;
        if ($upstreamOrder === ''
            || (!empty($order['three_orderid']) && $upstreamOrder !== (string)$order['three_orderid'])
            || !self::sameAmount($payload['amount_pkr'] ?? null, $order['pay_amount'])
            || !in_array($state, ['PENDING', 'SUCCEEDED', 'FAILED', 'PARTIAL', 'REVERSED'], true)) {
            return '回调订单信息不匹配';
        }
        if (!$this->rememberUpstreamOrder($orderid, $upstreamOrder)) {
            return '回调平台单号保存失败或冲突';
        }
        if (in_array($state, ['PARTIAL', 'REVERSED'], true)) {
            log_place_order(self::CHANNEL_CODE . '_notifyurl', $orderid . '----待核账', $state);
            return 'success';
        }
        if ($state !== 'SUCCEEDED') {
            return 'success';
        }
        if (array_key_exists('settled_pkr', $payload) && !self::sameAmount($payload['settled_pkr'], $order['pay_amount'])) {
            return '上游实付金额与本地订单不一致，请核账';
        }
        if (in_array((string)$order['pay_status'], ['1', '2'], true)) {
            return 'success';
        }
        $order = $this->findOrder($orderid);
        if (!$order || (string)$order['three_orderid'] !== $upstreamOrder) {
            return '回调平台单号不匹配';
        }
        $trxId = $payload['receipt_id'] ?? '';
        $this->EditMoney($orderid, self::CHANNEL_CODE, 0, $trxId);
        $latest = $this->findOrder($orderid);
        return $latest && in_array((string)$latest['pay_status'], ['1', '2'], true) ? 'success' : '本地订单入账未完成';
    }

    private function findOrder($orderid)
    {
        if (!is_string($orderid) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $orderid)
            || !preg_match('/\A\d{8}/', $orderid) || strtotime(substr($orderid, 0, 8)) === false) {
            return [];
        }
        $order = $this->getOrder($orderid);
        return $order && $order['pay_tongdao'] === self::CHANNEL_CODE ? $order : [];
    }

    private function rememberUpstreamOrder($orderid, $upstreamOrder)
    {
        $order = $this->findOrder($orderid);
        if (!$order || !is_string($upstreamOrder) || $upstreamOrder === '') {
            return false;
        }
        if (!empty($order['three_orderid'])) {
            return (string)$order['three_orderid'] === $upstreamOrder;
        }
        $model = D('Order');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8))));
        $model->table($table)->where([
            'pay_orderid' => $orderid,
            'pay_tongdao' => self::CHANNEL_CODE,
            '_string' => "(three_orderid IS NULL OR three_orderid = '')",
        ])->save(['three_orderid' => $upstreamOrder]);
        $latest = $this->findOrder($orderid);
        return $latest && (string)$latest['three_orderid'] === $upstreamOrder;
    }

    private function validHttpUrl($url)
    {
        return is_string($url) && !preg_match('/[\x00-\x20\x7f]/', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null
            && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['https', 'http'], true);
    }

    private function validAppLink($url)
    {
        if ($this->validHttpUrl($url)) {
            return true;
        }
        if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url)
            || !preg_match('#\A(?:jazzcash|easypaisa)://[^\s]+\z#i', $url)) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])
            && (!empty($parts['host']) || !empty($parts['path']));
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data)
    {
        foreach ($data as $value) {
            if (!is_string($value)) {
                return ['body' => '', 'error' => '请求字段必须为字符串', 'http' => 0];
            }
        }
        if ($url === '' || !isset($data['auth_tag']) || !preg_match('/\A[0-9a-f]{64}\z/', $data['auth_tag'])
            || ($json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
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

    private static function makeSignature(array $data, $secret, $scope): string
    {
        if (!is_string($secret) || $secret === '' || !is_string($scope) || $scope === '') {
            return '';
        }

        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if (!is_string($name) || !preg_match('/\A[\x21-\x7e]+\z/', $name) || !is_string($value)
                || !preg_match('/\A.{0,2048}\z/us', $value)) {
                return '';
            }
            if ($name !== 'auth_tag' && $value !== '') {
                $parts[] = $name . '=' . $value;
            }
        }
        return hash_hmac('sha256', $scope . "\n" . implode('&', $parts), $secret);
    }

    private static function verifySignature(array $data, $secret, $scope): bool
    {
        $signature = $data['auth_tag'] ?? null;
        if (!is_string($signature) || !preg_match('/\A[0-9a-f]{64}\z/', $signature)) {
            return false;
        }
        $expected = self::makeSignature($data, $secret, $scope);
        return $expected !== '' && hash_equals($expected, $signature);
    }

    private static function endpoint($base, $path = ''): string
    {
        $base = is_string($base) ? trim($base) : '';
        if (!filter_var($base, FILTER_VALIDATE_URL)) {
            return '';
        }
        $parts = parse_url($base);
        if (empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || strtolower($parts['scheme']) !== 'https' || isset($parts['fragment'])) {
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
        $value = (string)$value;
        return preg_match('/\A[A-Za-z0-9_-]+\z/', $value) ? $value : null;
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
        if (!is_string($left) || !preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/', $left)) {
            return false;
        }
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
        if (!is_string($value) || !preg_match('/\A([0-9]{1,16})(?:\.([0-9]+))?\z/', $value, $matches)) {
            return '';
        }
        $integer = ltrim($matches[1], '0');
        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($fraction) > 2) {
            return '';
        }
        return ($integer === '' ? '0' : $integer) . '.' . str_pad($fraction, 2, '0');
    }

    // 仅记录验签失败的脱敏诊断，不改变签名、请求内容或商户响应。
    private function signatureFailureDetails(array $request, $response, $secret, $scope, array $context = []): array
    {
        if (!is_array($response) || ($response['outcome'] ?? null) !== 'AUTH_FAILED' || !is_string($secret)) {
            return [];
        }
        $fields = $request;
        unset($fields['auth_tag']);
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $name => $value) {
            if (!is_string($value)) {
                return [];
            }
            if ($value !== '') {
                $parts[] = $name . '=' . $value;
            }
        }
        $localText = $scope . "\n" . implode('&', $parts);
        $serverText = $response['string_to_sign'] ?? null;
        $serverTextValid = is_string($serverText) && $serverText !== '' && strlen($serverText) <= 16384;
        $authTag = $request['auth_tag'] ?? '';
        $authTagValid = is_string($authTag) && preg_match('/\A[0-9a-f]{64}\z/', $authTag);
        $expectedMask = $response['expected_auth_tag_masked'] ?? null;
        $maskValid = is_string($expectedMask) && strlen($expectedMask) <= 64
            && preg_match('/\A([0-9a-f]{2})[^0-9a-f]+([0-9a-f]{2})\z/u', $expectedMask, $maskParts);
        if ($context === [] && isset($request['reference'])) {
            try {
                $context = $this->findOrder($request['reference']);
            } catch (\Throwable $exception) {
                // 诊断查询失败不能影响原有错误响应。
            }
        }
        $debug = [
            'channel_code' => self::CHANNEL_CODE,
            'channel_id' => isset($context['channel_id']) && is_scalar($context['channel_id']) ? $context['channel_id'] : null,
            'account_id' => isset($context['account_id']) && is_scalar($context['account_id']) ? $context['account_id'] : null,
            'key_source' => $scope !== self::BALANCE_SCOPE || !empty($context['account_id']) ? 'ChannelAccount.signkey' : 'config.signkey',
            'local_key_bytes' => strlen($secret),
            // 短密钥和非可打印密钥全部遮挡，避免日志暴露完整密钥。
            'local_key_masked' => preg_match('/\A[\x21-\x7e]{16,}\z/', $secret) ? substr($secret, 0, 2) . '***' . substr($secret, -2) : '***',
            'local_key_has_outer_whitespace' => $secret !== trim($secret),
            'scope' => $scope,
            'local_text_sha256' => hash('sha256', $localText),
            'local_text_bytes' => strlen($localText),
            'local_lf_count' => substr_count($localText, "\n"),
            'local_cr_count' => substr_count($localText, "\r"),
            'server_text_available' => $serverTextValid,
            'server_text_sha256' => $serverTextValid ? hash('sha256', $serverText) : null,
            'server_text_bytes' => $serverTextValid ? strlen($serverText) : null,
            'server_lf_count' => $serverTextValid ? substr_count($serverText, "\n") : null,
            'server_cr_count' => $serverTextValid ? substr_count($serverText, "\r") : null,
            'signing_text_equal' => $serverTextValid ? hash_equals($localText, $serverText) : null,
            'request_tag_matches_local_data' => $authTagValid ? hash_equals(self::makeSignature($request, $secret, $scope), $authTag) : null,
            'local_auth_tag_masked' => $authTagValid ? substr($authTag, 0, 2) . '***' . substr($authTag, -2) : null,
            'expected_auth_tag_masked' => $maskValid ? $maskParts[1] . '***' . $maskParts[2] : null,
            // 首尾相同仅作排查线索，不代表完整签名或密钥一致。
            'auth_tag_mask_equal' => $maskValid && $authTagValid
                ? substr($authTag, 0, 2) === $maskParts[1] && substr($authTag, -2) === $maskParts[2] : null,
        ];
        try {
            log_place_order(self::CHANNEL_CODE . '_auth_failed', $request['reference'] ?? '余额查询',
                json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $exception) {
            // 诊断日志写入失败不能影响原有错误响应。
        }
        return $debug;
    }
}

<?php

namespace Payment\Controller;

class PkPayPakEPDFController extends PaymentController
{
    private const BANK_TYPE = 'EASYPAISA';
    private const CREATE_SCOPE = '/gateway/pk/v1/transfers';
    private const QUERY_SCOPE = '/gateway/pk/v1/transfers/status';
    private const BALANCE_SCOPE = '/gateway/pk/v1/wallet/balance';
    private const QUERY_PATH = '/api/gateway/pk/v1/transfers/status';
    private const BALANCE_PATH = '/api/gateway/pk/v1/wallet/balance';

    private $code = 'PkPayPakEPDF';

    public function __construct()
    {
        parent::__construct();
    }

    // PkPay 巴基斯坦 Easypaisa 代付，金额使用 PKR 原单位。
    public function PaymentExec($data, $config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['status' => 0, 'msg' => '请通过代付入口提交'];
        }
        $bankName = isset($data['bankname']) && is_string($data['bankname']) ? strtoupper(trim($data['bankname'])) : '';
        if ($bankName !== self::BANK_TYPE) {
            return ['status' => 3, 'msg' => '该通道仅支持 Easypaisa 钱包'];
        }
        $orderid = isset($data['orderid']) && is_string($data['orderid']) ? $data['orderid'] : '';
        $account = isset($data['banknumber']) && is_string($data['banknumber']) ? $data['banknumber'] : '';
        $accountName = isset($data['bankfullname']) && is_string($data['bankfullname']) ? $data['bankfullname'] : '';
        $amount = $this->formatAmount($data['money'] ?? '');
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $orderid) || $this->normalizePhone($account) === ''
            || trim($accountName) === '' || $amount === '') {
            return ['status' => 0, 'msg' => '代付订单号、钱包号、姓名或金额无效'];
        }

        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        $gateway = $this->resolveEndpoint($config['exec_gateway'] ?? '');
        $notifyUrl = $this->buildNotifyUrl();
        $secret = $config['signkey'] ?? '';
        if ($gateway === '' || $notifyUrl === '' || $merchantNo === null || !is_string($secret) || $secret === '') {
            return ['status' => 0, 'msg' => 'PkPay 代付配置不完整'];
        }
        $post_data = [
            'merchant_id' => $merchantNo,
            'reference' => $orderid,
            'amount_pkr' => $amount,
            'rail' => self::BANK_TYPE,
            'callback_url' => $notifyUrl,
            'payee_name' => $accountName,
            'account_no' => $account,
        ];
        // 巴基斯坦钱包不要求 bank_id，只透传明确提供的值，不虚构银行编码。
        if (isset($data['bank_id']) && is_string($data['bank_id']) && $data['bank_id'] !== '') {
            $post_data['bank_id'] = $data['bank_id'];
        }
        if (isset($data['phone']) && is_string($data['phone'])) {
            $mobile = $this->normalizePhone($data['phone']);
            if ($mobile !== '') {
                $post_data['mobile'] = $mobile;
            }
        }
        $email = $data['contact_email'] ?? ($data['email'] ?? '');
        if (is_string($email) && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $post_data['contact_email'] = $email;
        }
        $post_data['auth_tag'] = $this->sign($post_data, $secret, self::CREATE_SCOPE);
        if ($post_data['auth_tag'] === '') {
            return ['status' => 0, 'msg' => 'PkPay 请求字段无效或超过长度限制'];
        }
        $logData = $post_data;
        unset($logData['account_no'], $logData['payee_name'], $logData['mobile'], $logData['contact_email'], $logData['auth_tag']);
        log_place_order($this->code, $orderid . '----提交', json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order($this->code, $orderid . '----提交地址', $gateway);

        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $post_data);
        $returnContent = $http['body'];
        $result = json_decode($returnContent, true);
        try {
            $doTime = floor((microtime(true) - $beginTime) * 1000);
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $orderid, $data['out_trade_no'] ?? '',
                $gateway, $logData, is_array($result) ? $result : $http, $doTime, '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $orderid . '----日志异常', $exception->getMessage());
        }
        log_place_order($this->code, $orderid . '----返回', $returnContent);

        $outcome = is_array($result) && isset($result['outcome']) && is_string($result['outcome']) ? $result['outcome'] : '';
        $description = is_array($result) && isset($result['description']) && is_string($result['description']) ? $result['description'] : '';
        $detail = ($outcome !== '' ? '【' . $outcome . '】' : '') . $description;
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($result)) {
            return ['status' => 1, 'msg' => $detail . ' 下单结果未知，请使用原订单号查单确认，禁止改派'];
        }
        if ($outcome === 'OK' && $this->validOrderData($result, $data, $config, 'response:' . self::CREATE_SCOPE, true)) {
            try {
                if (!$this->rememberTransactionId($orderid, $result['transaction_id'], $config)) {
                    return ['status' => 1, 'msg' => '上游订单号保存失败或冲突，请查询原订单核对，禁止改派'];
                }
            } catch (\Throwable $exception) {
                log_place_order($this->code, $orderid . '----保存上游订单号异常', $exception->getMessage());
                return ['status' => 1, 'msg' => '上游订单号保存异常，请查询原订单核对，禁止改派'];
            }
            $mapped = $this->mapState($result);
            if ($mapped['status'] === 7) {
                return ['status' => 1, 'msg' => $mapped['msg'] . '，请查询原订单核账，禁止改派'];
            }
            return $mapped;
        }
        // 拒绝响应未必包含订单身份；仅提示错误，不能据此退款或重新提交。
        return ['status' => 1, 'msg' => $detail . ' 下单结果或响应校验未确认，请查询原订单核查，禁止改派'];
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['reference']) && is_string($data['reference']) ? $data['reference'] : '';
        $local = preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $orderid) ? $this->findOrder($orderid) : ['order' => [], 'table' => ''];
        $order = $local['order'];
        $config = $order ? M('pay_for_another')->where(['id' => $order['df_id'], 'code' => $this->code])->find() : [];
        $reply = 'fail';
        $message = '';
        if (!$order || !$config || ($order['code'] ?? '') !== $this->code) {
            $message = '本地订单或代付配置不存在/通道不匹配';
        } elseif (($data['event'] ?? null) !== 'TRANSFER_UPDATED') {
            $message = '回调事件无效';
        } elseif (!empty($config['notifyip']) && !$this->verifyNotifyIp($config['notifyip'], $orderid)) {
            $message = '回调 IP 校验失败';
        } elseif (!$this->validOrderData($data, $order, $config, 'notification', true)) {
            $message = '回调验签失败或订单信息不匹配';
        } else {
            $mapped = $this->mapState($data, true);
            if (in_array($mapped['status'], [1, 2, 3], true)) {
                $locked = false;
                try {
                    $redis = $this->redis_connect();
                    $token = bin2hex(random_bytes(16));
                    $lockKey = $this->code . '_notify_' . $orderid;
                    $locked = (bool)$redis->set($lockKey, $token, ['nx', 'ex' => 120]);
                    if (!$locked) {
                        $message = '订单正在处理，等待回调重试';
                    } else {
                        $order = $this->findOrder($orderid)['order'];
                        if (!$order || ($order['code'] ?? '') !== $this->code
                            || (string)$order['df_id'] !== (string)$config['id']
                            || !$this->validOrderData($data, $order, $config, 'notification', true)
                            || !$this->rememberTransactionId($orderid, $data['transaction_id'], $config)) {
                            $message = '回调订单信息或上游订单号不匹配';
                        } elseif ($mapped['status'] === 1) {
                            $reply = 'success';
                        } else {
                            $expected = $mapped['status'] === 2 ? ['2', '3'] : ['4', '5'];
                            if (in_array((string)$order['status'], ['0', '1'], true)) {
                                $memo = $mapped['msg'] . (!empty($mapped['remark']) ? '-' . $mapped['remark'] : '');
                                $this->changeStatus($order['id'], $mapped['status'], ['memo' => $memo], $local['table']);
                                $order = $this->findOrder($orderid)['order'];
                            }
                            if ($order && in_array((string)$order['status'], $expected, true)) {
                                $reply = 'success';
                            } else {
                                $message = '终态冲突或本地账务处理未完成';
                            }
                        }
                    }
                } catch (\Throwable $exception) {
                    $message = '本地账务处理异常，等待回调重试';
                    log_place_order($this->code . '_notifyurl', $orderid . '----账务异常', $exception->getMessage());
                } finally {
                    if ($locked) {
                        try {
                            $redis->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                                [$lockKey, $token], 1);
                        } catch (\Throwable $exception) {
                            log_place_order($this->code . '_notifyurl', $orderid . '----释放订单锁异常', $exception->getMessage());
                        }
                    }
                }
            } else {
                $message = $mapped['msg'];
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    public function PaymentQuery($data, $config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['status' => 7, 'msg' => '请通过代付查单入口查询'];
        }
        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        $orderid = isset($data['orderid']) && is_string($data['orderid']) ? $data['orderid'] : '';
        $secret = $config['signkey'] ?? '';
        $base = !empty($config['query_gateway']) ? $config['query_gateway'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::QUERY_PATH);
        if ($gateway === '' || $merchantNo === null || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $orderid)
            || !is_string($secret) || $secret === '') {
            return ['status' => 7, 'msg' => 'PkPay 代付查单配置不完整'];
        }
        $request = ['merchant_id' => $merchantNo, 'reference' => $orderid];
        $request['auth_tag'] = $this->sign($request, $secret, self::QUERY_SCOPE);
        if ($request['auth_tag'] === '') {
            return ['status' => 7, 'msg' => 'PkPay 查单请求字段无效或超过长度限制'];
        }
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_PaymentQuery', $orderid, $http['body']);
        $result = json_decode($http['body'], true);
        $outcome = is_array($result) && isset($result['outcome']) && is_string($result['outcome']) ? $result['outcome'] : '';
        $description = is_array($result) && isset($result['description']) && is_string($result['description']) ? $result['description'] : '';
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($result) || $outcome !== 'OK'
            || !$this->validOrderData($result, $data, $config, 'response:' . self::QUERY_SCOPE)) {
            return ['status' => 7, 'msg' => ($outcome !== '' ? '【' . $outcome . '】' : '') . $description . ' 查单失败或响应校验失败，保留原状态'];
        }
        return $this->mapState($result);
    }

    public function queryBalance2($config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['resultCode' => '1', 'msg' => '请通过后台余额入口查询'];
        }
        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        $secret = $config['signkey'] ?? '';
        $base = !empty($config['serverreturn']) ? $config['serverreturn'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::BALANCE_PATH);
        if ($gateway === '' || $merchantNo === null || !is_string($secret) || $secret === '') {
            return ['resultCode' => '1', 'msg' => 'PkPay 余额查询配置不完整'];
        }
        $request = ['merchant_id' => $merchantNo];
        $request['auth_tag'] = $this->sign($request, $secret, self::BALANCE_SCOPE);
        if ($request['auth_tag'] === '') {
            return ['resultCode' => '1', 'msg' => 'PkPay 余额请求字段无效或超过长度限制'];
        }
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_queryBalance', '返回', $http['body']);
        $result = json_decode($http['body'], true);
        $outcome = is_array($result) && isset($result['outcome']) && is_string($result['outcome']) ? $result['outcome'] : '';
        $description = is_array($result) && isset($result['description']) && is_string($result['description']) ? $result['description'] : '';
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($result) || $outcome !== 'OK'
            || !$this->verifySign($result, $secret, 'response:' . self::BALANCE_SCOPE)
            || ($result['currency'] ?? null) !== 'PKR' || ($result['merchant_id'] ?? null) !== $merchantNo
            || !isset($result['available_pkr']) || !is_string($result['available_pkr'])
            || !preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/', $result['available_pkr'])) {
            return ['resultCode' => '1', 'msg' => ($outcome !== '' ? '【' . $outcome . '】' : '') . $description . ' PkPay 余额查询失败'];
        }
        return ['resultCode' => '0', 'balance' => $result['available_pkr'], 'freezeBalance' => '', 'currency' => 'PKR'];
    }

    public function queryBalance()
    {
        if (!IS_AJAX) {
            return;
        }
        isLogin();
        $config = M('pay_for_another')->where(['id' => I('post.id', 1, 'intval'), 'code' => $this->code])->find();
        if (!$config) {
            $this->ajaxReturn(['status' => 0, 'msg' => '代付配置不存在']);
            return;
        }
        $result = $this->queryBalance2($config);
        if ($result['resultCode'] !== '0') {
            $this->ajaxReturn(['status' => 0, 'msg' => $result['msg']]);
            return;
        }
        $balance = htmlspecialchars((string)$result['balance'], ENT_QUOTES, 'UTF-8');
        $html = <<<AAA
    <!-- 余额查询表格样式 -->
    <style type="text/css">
    table.hovertable {width: 200px;font-family: verdana,arial,sans-serif;font-size:11px;color:#333333;border-width: 1px;border-color: #999999;border-collapse: collapse;}
    table.hovertable th {background-color:#c3dde0;border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
    table.hovertable tr {background-color:#f5f5f5;}
    table.hovertable td {border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
    </style>
    <table class="hovertable">
    <tr><th>说明</th><th>值</th></tr>
    <tr onmouseout="this.style.backgroundColor='#f5f5f5';" onmouseover="this.style.backgroundColor='#009688';"><td>可用金额</td><td><b>$balance </b></td></tr>
    </table>
AAA;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function validOrderData(array $data, array $order, array $config, $scope, $requireTransactionId = false)
    {
        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        if ($merchantNo === null || !$this->verifySign($data, $config['signkey'] ?? '', $scope)
            || !isset($data['reference'], $data['merchant_id'], $data['currency'], $data['amount_pkr'], $data['state'], $order['orderid'], $order['money'])
            || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $data['reference'])
            || $data['reference'] !== (string)$order['orderid'] || $data['merchant_id'] !== $merchantNo || $data['currency'] !== 'PKR'
            || !preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/', $data['amount_pkr']) || !$this->sameAmount($data['amount_pkr'], $order['money'])
            || $data['state'] === '' || ($requireTransactionId && (!isset($data['transaction_id']) || $data['transaction_id'] === ''))) {
            return false;
        }
        return !isset($data['transaction_id']) || ($data['transaction_id'] !== ''
            && (!isset($order['three_orderid']) || $order['three_orderid'] === '' || (string)$order['three_orderid'] === $data['transaction_id']));
    }

    private function mapState(array $data, $notify = false)
    {
        $remark = isset($data['failure_reason']) && is_string($data['failure_reason']) ? $data['failure_reason'] : '';
        switch ($data['state'] ?? '') {
            case 'PENDING': return ['status' => 1, 'msg' => '代付已受理，处理中'];
            case 'SUCCEEDED': return ['status' => 2, 'msg' => '代付成功'];
            case 'FAILED': return ['status' => 3, 'msg' => '代付失败', 'remark' => $remark];
            case 'REVERSED': return ['status' => 7, 'msg' => '代付已冲正，需人工核账，保留原状态'];
            case 'PARTIAL': return ['status' => 7, 'msg' => '代付部分完成状态不适用，需人工核账，保留原状态'];
            default: return ['status' => 7, 'msg' => '未知代付状态，保留原状态'];
        }
    }

    private function findOrder($orderid)
    {
        $model = D('Wttklist');
        $date = $model->getDateFromOrderId($orderid);
        if ($date === false) {
            return ['order' => [], 'table' => ''];
        }
        return ['order' => (array)$model->findByOrderId($orderid), 'table' => $model->getRealTableName($date)];
    }

    private function rememberTransactionId($orderid, $transactionId, array $config): bool
    {
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        if (!$order || !isset($order['id'], $order['df_id'], $config['id']) || ($order['code'] ?? '') !== $this->code
            || (string)$order['df_id'] !== (string)$config['id'] || ($order['orderid'] ?? null) !== $orderid
            || !is_string($transactionId) || $transactionId === '') {
            return false;
        }
        if (isset($order['three_orderid']) && $order['three_orderid'] !== '' && $order['three_orderid'] !== null) {
            return (string)$order['three_orderid'] === $transactionId;
        }
        D('Wttklist')->table($local['table'])->where([
            'id' => $order['id'], 'orderid' => $orderid, 'df_id' => $config['id'], 'code' => $this->code,
            '_string' => "(three_orderid IS NULL OR three_orderid = '')",
        ])->save(['three_orderid' => $transactionId]);
        $latest = $this->findOrder($orderid)['order'];
        return $latest && ($latest['code'] ?? '') === $this->code && (string)($latest['id'] ?? '') === (string)$order['id']
            && (string)($latest['df_id'] ?? '') === (string)$config['id'] && ($latest['three_orderid'] ?? null) === $transactionId;
    }

    private function buildNotifyUrl()
    {
        $domain = trim((string)(C('NOTIFY_DOMAIN') ?: C('DOMAIN')));
        if ($domain === '') {
            return '';
        }
        $base = preg_match('#^[a-z][a-z0-9+.-]*://#i', $domain) ? $domain : 'https://' . $domain;
        $url = rtrim($base, '/') . '/Payment_' . $this->code . '_notifyurl.html';
        $parts = parse_url($url);
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('/\A.{1,2048}\z/us', $url)
            && !empty($parts['host']) && isset($parts['scheme']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']) ? $url : '';
    }

    private function isDirectAction($action)
    {
        return PHP_SAPI !== 'cli' && defined('ACTION_NAME') && strcasecmp(ACTION_NAME, $action) === 0;
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data)
    {
        foreach ($data as $name => $value) {
            if (!is_string($name) || !preg_match('/\A[\x21-\x7E]+\z/', $name) || !is_string($value)
                || !preg_match('/\A.{0,2048}\z/us', $value)) {
                return ['body' => '', 'error' => '请求字段必须是字符串', 'http' => 0];
            }
        }
        if (!isset($data['auth_tag']) || !preg_match('/\A[0-9a-f]{64}\z/', $data['auth_tag'])) {
            return ['body' => '', 'error' => '请求签名无效', 'http' => 0];
        }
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

    private function writeNotifyLog($orderId, array $data, $message)
    {
        log_place_order($this->code . '_notifyurl', $orderId . '----处理结果', $message);
        $logData = array_intersect_key($data, array_flip(['event', 'merchant_id', 'reference', 'currency', 'amount_pkr', 'transaction_id', 'state', 'receipt_id', 'failure_reason']));
        try {
            logApiAddNotify($orderId, 1, $logData, $message);
        } catch (\Exception $exception) {
            log_place_order($this->code . '_notifyurl', $orderId . '----日志异常', $exception->getMessage());
        }
    }

    private function sign(array $data, $secret, $scope): string
    {
        if (!is_string($secret) || $secret === '' || !is_string($scope) || $scope === '') {
            return '';
        }
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if (!is_string($name) || !preg_match('/\A[\x21-\x7E]+\z/', $name) || !is_string($value)
                || !preg_match('/\A.{0,2048}\z/us', $value)) {
                return '';
            }
            if ($name !== 'auth_tag' && $value !== '') {
                $parts[] = $name . '=' . $value;
            }
        }
        return hash_hmac('sha256', $scope . "\n" . implode('&', $parts), $secret);
    }

    private function verifySign(array $data, $secret, $scope): bool
    {
        $signature = $data['auth_tag'] ?? null;
        if (!is_string($signature) || !preg_match('/\A[0-9a-f]{64}\z/', $signature)) {
            return false;
        }
        $expected = $this->sign($data, $secret, $scope);
        return $expected !== '' && hash_equals($expected, $signature);
    }

    private function resolveEndpoint($base, $path = ''): string
    {
        $base = is_string($base) ? trim($base) : '';
        if (!filter_var($base, FILTER_VALIDATE_URL)) {
            return '';
        }
        $parts = parse_url($base);
        if (empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || strtolower($parts['scheme']) !== 'https') {
            return '';
        }

        // 下单使用后台配置的完整地址，查询和余额接口使用指定路径。
        if ($path === '') {
            return $base;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    private function merchantId($value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $merchantNo = (string)$value;
        return trim($merchantNo) !== '' ? $merchantNo : null;
    }

    private function normalizePhone($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $phone = preg_replace('/[\s()-]+/', '', $value);
        $phone = preg_replace('/\A(?:\+92|0092|92)(?=3[0-9]{9}\z)/', '0', $phone);
        return preg_match('/\A03[0-9]{9}\z/', $phone) ? $phone : '';
    }

    private function formatAmount($value): string
    {
        $amount = $this->decimalAmount($value);
        return $amount !== '' && $amount !== '0.00' ? $amount : '';
    }

    private function sameAmount($left, $right): bool
    {
        $left = $this->decimalAmount($left);
        return $left !== '' && $left === $this->decimalAmount($right);
    }

    private function decimalAmount($value): string
    {
        if (is_float($value)) {
            $value = json_encode($value);
        } elseif (is_int($value)) {
            $value = (string)$value;
        }
        if (!is_string($value) || !preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', $value, $matches)) {
            return '';
        }
        $integer = ltrim($matches[1], '0');
        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($integer) > 16 || strlen($fraction) > 2) {
            return '';
        }
        return ($integer === '' ? '0' : $integer) . '.' . str_pad($fraction, 2, '0');
    }
}

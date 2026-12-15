<?php

namespace Payment\Controller;

class PkPayPakEPDFController extends PaymentController
{
    private const BANK_TYPE = 'easypaisa';
    private const CREATE_PATH = '/api/payOut';
    private const QUERY_PATH = '/api/payOut/query';
    private const BALANCE_PATH = '/api/balance';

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
        $bankName = isset($data['bankname']) && is_scalar($data['bankname']) ? strtoupper(trim((string)$data['bankname'])) : '';
        if ($bankName !== 'EASYPAISA') {
            return ['status' => 3, 'msg' => '该通道仅支持 Easypaisa 钱包'];
        }
        $orderid = isset($data['orderid']) && is_string($data['orderid']) ? $data['orderid'] : '';
        $account = $this->normalizePhone($data['banknumber'] ?? '');
        $accountName = isset($data['bankfullname']) && is_string($data['bankfullname']) ? trim($data['bankfullname']) : '';
        $amount = $this->formatAmount($data['money'] ?? '');
        if (strlen($orderid) < 10 || strlen($orderid) > 45 || !preg_match('/[0-9]/', $orderid) || $account === '' || $amount === '') {
            return ['status' => 0, 'msg' => '代付订单号、钱包号或金额无效'];
        }

        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        $gateway = $this->resolveEndpoint($config['exec_gateway'] ?? '', self::CREATE_PATH);
        $secret = (string)($config['signkey'] ?? '');
        if ($gateway === '' || $merchantNo === null || trim($secret) === '') {
            return ['status' => 0, 'msg' => 'PkPay 代付配置不完整'];
        }
        $post_data = [
            'merchNo' => $merchantNo,
            'orderNo' => $orderid,
            'amount' => $amount,
            'currency' => 'PKR',
            'acctNo' => $account,
            'acctCode' => self::BANK_TYPE,
        ];
        if ($accountName !== '') {
            $post_data['acctName'] = $accountName;
        }
        $post_data['sign'] = $this->sign($post_data, $secret);
        $logData = $post_data;
        unset($logData['acctNo'], $logData['acctName'], $logData['sign']);
        log_place_order($this->code, $orderid . '----提交', json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order($this->code, $orderid . '----提交地址', $gateway);
        // PkPay 由运营配置回调地址，该地址仅供核对，不作为下单参数。
        log_place_order($this->code, $orderid . '----上游需配置回调地址', $this->buildNotifyUrl());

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

        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($result)) {
            $return = ['status' => 1, 'msg' => '下单结果未知，请使用原订单号查单确认，禁止改派'];
        } elseif (isset($result['code']) && (string)$result['code'] === '0'
            && isset($result['data']) && is_array($result['data'])
            && $this->validOrderData($result['data'], $data, $config, 'orderNo', 'merchNo')) {
            $return = ['status' => 1, 'msg' => '申请成功'];
        } elseif (in_array((string)($result['code'] ?? ''), ['2018', '2024', '2025', '2026', '2028', '2029', '2031'], true)) {
            $message = isset($result['msg']) && is_string($result['msg']) ? $result['msg'] : '上游明确拒绝下单';
            $return = ['status' => 3, 'msg' => '【' . $result['code'] . '】 ' . $message];
        } else {
            $return = ['status' => 1, 'msg' => '下单结果未知或响应校验失败，请查询原订单，禁止改派'];
        }
        return $return;
    }

    public function notifyurl()
    {
        $response = $this->readRequestData();
        $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        $orderid = isset($data['orderNo']) && is_string($data['orderNo']) ? $data['orderNo'] : '';
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        $config = $order ? M('pay_for_another')->where(['id' => $order['df_id'], 'code' => $this->code])->find() : [];
        $reply = 'fail';
        $message = '';
        if (!$order || !$config || ($order['code'] ?? '') !== $this->code) {
            $message = '本地订单或代付配置不存在/通道不匹配';
        } elseif (!isset($response['code']) || (string)$response['code'] !== '0') {
            $message = '回调业务响应无效';
        } elseif (!empty($config['notifyip']) && !$this->verifyNotifyIp($config['notifyip'], $orderid)) {
            $message = '回调 IP 校验失败';
        } elseif (!$this->verifySign($data, $config['signkey'])) {
            $message = '回调验签失败';
        } elseif (!isset($data['merchNo']) || !is_scalar($data['merchNo'])
            || (string)$data['merchNo'] !== $this->merchantId($config['mch_id'])) {
            $message = '回调商户号不匹配';
        } elseif ((string)($data['pendingFlag'] ?? '') === '1') {
            // 处理中预通知不参与终态结算。
            $reply = 'success';
        } elseif (!$this->validOrderData($data, $order, $config, 'orderNo', 'merchNo')
            || (!empty($order['three_orderid']) && $order['three_orderid'] !== $data['businessNo'])) {
            $message = '回调订单信息不匹配';
        } else {
            $mapped = $this->mapState($data, true);
            if ($mapped['status'] === 1) {
                $reply = 'success';
            } elseif (in_array($mapped['status'], [2, 3], true)) {
                $expected = $mapped['status'] === 2 ? ['2', '3'] : ['4', '5'];
                if (in_array((string)$order['status'], ['0', '1'], true)) {
                    // 同一订单的回调串行进入现有账务入口。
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
                                || !$this->validOrderData($data, $order, $config, 'orderNo', 'merchNo')) {
                                $message = '回调订单信息不匹配';
                            } elseif (in_array((string)$order['status'], ['0', '1'], true)) {
                                $memo = $mapped['msg'] . (!empty($mapped['remark']) ? '-' . $mapped['remark'] : '');
                                $this->changeStatus($order['id'], $mapped['status'], ['memo' => $memo], $local['table']);
                                $order = $this->findOrder($orderid)['order'];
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
                }
                if ($message === '' && $order && in_array((string)$order['status'], $expected, true)) {
                    $reply = 'success';
                } elseif ($message === '') {
                    $message = '终态冲突或本地账务处理未完成';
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
        $secret = (string)($config['signkey'] ?? '');
        $base = !empty($config['query_gateway']) ? $config['query_gateway'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::QUERY_PATH);
        if ($gateway === '' || $merchantNo === null || $orderid === '' || trim($secret) === '') {
            return ['status' => 7, 'msg' => 'PkPay 代付查单配置不完整'];
        }
        $request = ['merchNo' => $merchantNo, 'orderNo' => $orderid];
        $request['sign'] = $this->sign($request, $secret);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_PaymentQuery', $orderid, $http['body']);
        $response = json_decode($http['body'], true);
        $result = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        if ($http['error'] !== '' || $http['http'] !== 200 || !isset($response['code']) || (string)$response['code'] !== '0'
            || !$this->validOrderData($result, $data, $config, 'orderNo', 'merchNo')) {
            return ['status' => 7, 'msg' => '查单失败或响应校验失败，保留原状态'];
        }
        return $this->mapState($result);
    }

    public function queryBalance2($config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['resultCode' => '1', 'msg' => '请通过后台余额入口查询'];
        }
        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        $secret = (string)($config['signkey'] ?? '');
        $base = !empty($config['serverreturn']) ? $config['serverreturn'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::BALANCE_PATH);
        if ($gateway === '' || $merchantNo === null || trim($secret) === '') {
            return ['resultCode' => '1', 'msg' => 'PkPay 余额查询配置不完整'];
        }
        $request = ['merchNo' => $merchantNo];
        $request['sign'] = $this->sign($request, $secret);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_queryBalance', '返回', $http['body']);
        $response = json_decode($http['body'], true);
        $result = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        if ($http['error'] !== '' || $http['http'] !== 200 || !isset($response['code']) || (string)$response['code'] !== '0'
            || !isset($result['balance'], $result['froBal'])
            || !is_scalar($result['balance']) || !is_scalar($result['froBal'])
            || !preg_match('/^\d+(?:\.\d+)?$/D', (string)$result['balance'])
            || !preg_match('/^\d+(?:\.\d+)?$/D', (string)$result['froBal'])
            || (array_key_exists('sign', $result) && !$this->verifySign($result, $secret))) {
            return ['resultCode' => '1', 'msg' => 'PkPay 余额查询失败'];
        }
        return ['resultCode' => '0', 'balance' => $result['balance'], 'freezeBalance' => $result['froBal'], 'currency' => 'PKR'];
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
        $frozen = htmlspecialchars((string)$result['freezeBalance'], ENT_QUOTES, 'UTF-8');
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
    <tr onmouseout="this.style.backgroundColor='#f5f5f5';" onmouseover="this.style.backgroundColor='#009688';"><td>冻结余额</td><td><b>$frozen </b></td></tr>
    </table>
AAA;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function validOrderData(array $data, array $order, array $config, $orderField, $merchantField)
    {
        $merchantNo = $this->merchantId($config['mch_id'] ?? '');
        return $merchantNo !== null && $this->verifySign($data, $config['signkey'])
            && isset($data[$orderField], $data[$merchantField], $data['amount'], $data['businessNo'], $data['orderState'], $order['orderid'], $order['money'])
            && is_string($data[$orderField]) && $data[$orderField] === (string)$order['orderid']
            && is_scalar($data[$merchantField]) && (string)$data[$merchantField] === $merchantNo
            && is_string($data['businessNo']) && $data['businessNo'] !== ''
            && (!isset($order['three_orderid']) || $order['three_orderid'] === '' || $order['three_orderid'] === null
                || $order['three_orderid'] === $data['businessNo'])
            && $this->sameAmount($data['amount'], $order['money'])
            && ((string)$data['orderState'] !== '3' || !array_key_exists('realAmount', $data)
                || $this->sameAmount($data['realAmount'], $order['money']));
    }

    private function mapState(array $data, $notify = false)
    {
        if ($notify && (string)($data['pendingFlag'] ?? '') === '1') {
            return ['status' => 1, 'msg' => '代付处理中'];
        }
        $remark = isset($data['msg']) && is_string($data['msg']) ? $data['msg'] : '';
        switch ((string)($data['orderState'] ?? '')) {
            case '0':
            case '1':
            case '2': return ['status' => 1, 'msg' => '代付处理中'];
            case '3': return ['status' => 2, 'msg' => '代付成功'];
            case '4': return ['status' => 3, 'msg' => '代付关闭', 'remark' => $remark];
            case '5': return ['status' => 3, 'msg' => '代付失败', 'remark' => $remark];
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

    private function buildNotifyUrl()
    {
        $domain = trim((string)(C('NOTIFY_DOMAIN') ?: C('DOMAIN')));
        if ($domain === '') {
            return '';
        }
        $base = preg_match('#^https?://#i', $domain) ? $domain : 'https://' . $domain;
        $url = rtrim($base, '/') . '/Payment_' . $this->code . '_notifyurl.html';
        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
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
        $logData = array_intersect_key($data, array_flip(['merchNo', 'orderNo', 'amount', 'businessNo', 'orderState', 'realAmount', 'pendingFlag']));
        try {
            logApiAddNotify($orderId, 1, $logData, $message);
        } catch (\Exception $exception) {
            log_place_order($this->code . '_notifyurl', $orderId . '----日志异常', $exception->getMessage());
        }
    }

    private function sign(array $data, $secret): string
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

    private function verifySign(array $data, $secret): bool
    {
        $signature = $data['sign'] ?? null;
        if (!is_string($signature) || !preg_match('/\A[0-9a-fA-F]{32}\z/', $signature)) {
            return false;
        }
        $expected = $this->sign($data, $secret);
        return $expected !== '' && hash_equals($expected, strtolower($signature));
    }

    private function resolveEndpoint($base, $path): string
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

    private function merchantId($value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $merchantNo = trim((string)$value);
        return $merchantNo !== '' ? $merchantNo : null;
    }

    private function normalizePhone($value): string
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $phone = preg_replace('/[\s()-]+/', '', trim((string) $value));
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

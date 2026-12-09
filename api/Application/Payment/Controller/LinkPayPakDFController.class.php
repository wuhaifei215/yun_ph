<?php

namespace Payment\Controller;

class LinkPayPakDFController extends PaymentController
{
    private const BUSINESS_TYPE = 1;
    private const CREATE_PATH = '/api/pay/create/order';
    private const QUERY_PATH = '/api/pay/query/order';
    private const BALANCE_PATH = '/api/pay/merchant/balance';

    private $code = 'LinkPayPakDF';

    public function __construct()
    {
        parent::__construct();
    }

    // 代付提交，金额使用 PKR 原单位，phone 为实际收款钱包号。
    public function PaymentExec($data, $config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['status' => 0, 'msg' => '请通过代付入口提交'];
        }
        $bankName = isset($data['bankname']) && is_scalar($data['bankname']) ? strtoupper(trim((string)$data['bankname'])) : '';
        if ($bankName === 'JAZZCASH') {
            $bankType = 'jz';
        } elseif ($bankName === 'EASYPAISA') {
            $bankType = 'ep';
        } else {
            $return = ['status' => 3, 'msg' => '支付类型错误'];
            return $return;
        }

        $orderid = isset($data['orderid']) && is_string($data['orderid']) ? trim($data['orderid']) : '';
        $phone = $this->normalizePhone($data['banknumber'] ?? '');
        $accountName = isset($data['bankfullname']) && is_scalar($data['bankfullname']) ? trim((string)$data['bankfullname']) : '';
        $amount = $this->formatAmount($data['money'] ?? '');
        if ($orderid === '' || $phone === '' || $accountName === '' || $amount === '') {
            $return = ['status' => 0, 'msg' => '订单号、收款钱包号、姓名或金额无效'];
            return $return;
        }

        $merchantId = $this->merchantId($config['mch_id'] ?? '');
        $gateway = $this->resolveEndpoint($config['exec_gateway'] ?? '', self::CREATE_PATH);
        $notifyUrl = $this->buildNotifyUrl();
        $secret = (string)($config['signkey'] ?? '');
        if ($gateway === '' || $notifyUrl === '' || $merchantId === null || trim($secret) === '') {
            $return = ['status' => 0, 'msg' => '代付配置不完整'];
            return $return;
        }

        $post_data = [
            'type' => self::BUSINESS_TYPE,
            'merchantId' => $merchantId,
            'merchantOrderNo' => $orderid,
            'orderAmount' => $amount,
            'bankType' => $bankType,
            'phone' => $phone,
            'accountName' => $accountName,
            'notifyUrl' => $notifyUrl,
        ];
        $post_data['sign'] = $this->sign($post_data, $secret);
        $logData = $post_data;
        unset($logData['phone'], $logData['accountName'], $logData['sign']);
        log_place_order($this->code, $orderid . '----提交', json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order($this->code, $orderid . '----提交地址', $gateway);

        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $post_data);
        $returnContent = $http['body'];
        $result = json_decode($returnContent, true);
        try {
            $endTime = microtime(true);
            $doTime = floor(($endTime - $beginTime) * 1000);
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $orderid, $data['out_trade_no'] ?? '',
                $gateway, $logData, is_array($result) ? $result : $http, $doTime, '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $orderid . '----日志异常', $exception->getMessage());
        }
        log_place_order($this->code, $orderid . '----返回', json_encode(is_array($result) ? $result : $http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // 超时和不明确的响应保持处理中，使用原订单号查单确认。
        if ($http['error'] !== '' || !is_array($result)) {
            $return = ['status' => 1, 'msg' => '下单结果未知，请查单或联系上游确认，禁止改派'];
        } elseif ($http['http'] === 200 && (string)($result['code'] ?? '') === '200'
            && isset($result['data']['orderNo'], $result['data']['orderAmount'])
            && is_string($result['data']['orderNo']) && $result['data']['orderNo'] !== ''
            && $this->sameAmount($result['data']['orderAmount'], $amount)) {
            $return = ['status' => 1, 'msg' => '申请成功'];
        } elseif (in_array($http['http'], [200, 500], true) && (string)($result['code'] ?? '') === '500'
            && ($result['message'] ?? '') === '余额不足' && array_key_exists('data', $result) && $result['data'] === null) {
            $return = ['status' => 3, 'msg' => '上游余额不足'];
        } else {
            $return = ['status' => 1, 'msg' => '下单结果未知，请查单确认，禁止改派'];
        }
        return $return;
    }

    public function notifyurl()
    {
        $response = $this->readRequestData();
        $orderid = isset($response['mchOrderNo']) && is_string($response['mchOrderNo']) ? $response['mchOrderNo'] : '';
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        $config = $order ? M('pay_for_another')->where(['id' => $order['df_id'], 'code' => $this->code])->find() : [];
        $reply = 'fail';
        $message = '';
        if (!$order || !$config || ($order['code'] ?? '') !== $this->code) {
            $message = '本地订单或代付配置不存在/通道不匹配';
        } elseif (!empty($config['notifyip']) && !$this->verifyNotifyIp($config['notifyip'], $orderid)) {
            $message = '回调 IP 校验失败';
        } elseif (!$this->verifySign($response, $config['signkey'])) {
            $message = '回调验签失败';
        } elseif (!$this->validOrderData($response, $order, $config, 'mchOrderNo', 'mchId')
            || !isset($response['orderNo']) || !is_string($response['orderNo']) || $response['orderNo'] === ''
            || (!empty($order['three_orderid']) && $order['three_orderid'] !== $response['orderNo'])) {
            $message = '回调订单信息不匹配';
        } else {
            $mapped = $this->mapState($response, true);
            if (in_array($mapped['status'], [2, 3], true)) {
                $expected = $mapped['status'] === 2 ? ['2', '3'] : ['4', '5'];
                if (in_array((string)$order['status'], ['0', '1'], true)) {
                    $memo = $mapped['msg'] . (!empty($mapped['remark']) ? '-' . $mapped['remark'] : '');
                    $this->changeStatus($order['id'], $mapped['status'], ['memo' => $memo], $local['table']);
                    $latest = $this->findOrder($orderid);
                    $order = $latest['order'];
                }
                if ($order && in_array((string)$order['status'], $expected, true)) {
                    $reply = 'success';
                } else {
                    $message = '终态冲突或本地账务处理未完成';
                }
            } elseif ((string)($response['code'] ?? '') === '3') {
                $message = $mapped['msg'];
                $reply = 'success';
            } else {
                $message = $mapped['msg'];
            }
        }
        $this->writeNotifyLog($orderid, $response, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    public function PaymentQuery($data, $config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['status' => 7, 'msg' => '请通过代付查单入口查询'];
        }
        $merchantId = $this->merchantId($config['mch_id'] ?? '');
        $orderid = isset($data['orderid']) && is_string($data['orderid']) ? $data['orderid'] : '';
        $secret = (string)($config['signkey'] ?? '');
        $base = !empty($config['query_gateway']) ? $config['query_gateway'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::QUERY_PATH);
        if ($gateway === '' || $merchantId === null || $orderid === '' || trim($secret) === '') {
            return ['status' => 7, 'msg' => '代付查单配置不完整'];
        }

        $request = ['type' => self::BUSINESS_TYPE, 'merchantId' => $merchantId, 'merchantOrderNo' => $orderid];
        $request['sign'] = $this->sign($request, $secret);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_PaymentQuery', $orderid, json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        $result = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        if ($http['error'] !== '' || $http['http'] !== 200 || (string)($response['code'] ?? '') !== '200'
            || !$this->validOrderData($result, $data, $config, 'merchantOrderNo', 'merchantId')) {
            return ['status' => 7, 'msg' => '查单失败或订单校验失败，保留原状态'];
        }
        return $this->mapState($result);
    }

    public function queryBalance2($config)
    {
        if ($this->isDirectAction(__FUNCTION__)) {
            return ['resultCode' => '1', 'msg' => '请通过后台余额入口查询'];
        }
        $merchantId = $this->merchantId($config['mch_id'] ?? '');
        $secret = (string)($config['signkey'] ?? '');
        $base = !empty($config['serverreturn']) ? $config['serverreturn'] : ($config['exec_gateway'] ?? '');
        $gateway = $this->resolveEndpoint($base, self::BALANCE_PATH);
        if ($gateway === '' || $merchantId === null || trim($secret) === '') {
            return ['resultCode' => '1', 'msg' => 'Linkpay 余额查询配置不完整'];
        }

        $request = ['merchantId' => $merchantId];
        $request['sign'] = $this->sign($request, $secret);
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_queryBalance', '返回', $http['body']);
        $response = json_decode($http['body'], true);
        if ($http['error'] !== '' || $http['http'] !== 200 || (string)($response['code'] ?? '') !== '200'
            || !isset($response['data']['balance']) || !is_numeric($response['data']['balance'])) {
            return ['resultCode' => '1', 'msg' => 'Linkpay 余额查询失败'];
        }
        return ['resultCode' => '0', 'balance' => $response['data']['balance'],
            'freezeBalance' => $response['data']['freezeBalance'] ?? '', 'currency' => 'PKR'];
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
    <!-- CSS goes in the document HEAD or added to your external stylesheet -->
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
        $merchantId = $this->merchantId($config['mch_id'] ?? '');
        return $merchantId !== null
            && isset($data[$orderField], $data[$merchantField], $data['orderAmount'], $order['orderid'], $order['money'])
            && is_string($data[$orderField]) && $data[$orderField] === (string)$order['orderid']
            && $this->merchantId($data[$merchantField]) === $merchantId
            && $this->sameAmount($data['orderAmount'], $order['money']);
    }

    private function mapState(array $data, $notify = false)
    {
        $remark = isset($data['message']) && is_string($data['message']) ? $data['message'] : '';
        if ($notify) {
            switch ((string)($data['code'] ?? '')) {
                case '1': return ['status' => 2, 'msg' => '代付成功'];
                case '2': return ['status' => 3, 'msg' => '代付失败', 'remark' => $remark];
                case '3': return ['status' => 7, 'msg' => '代付逆转，请核对上游最终状态及账务'];
                default: return ['status' => 7, 'msg' => '未知代付回调状态，保留原状态'];
            }
        }
        switch ((string)($data['status'] ?? '')) {
            case '0': return ['status' => 1, 'msg' => '代付处理中'];
            case '1':
            case '4': return ['status' => 2, 'msg' => '代付成功'];
            case '3': return ['status' => 3, 'msg' => '代付失败', 'remark' => $remark];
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
        $logData = array_intersect_key($data, array_flip(['code', 'mchId', 'mchOrderNo', 'orderNo', 'orderAmount']));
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
            if (trim($text) !== '') {
                $parts[] = $name . '=' . $text;
            }
        }
        $parts[] = 'secret=' . $secret;
        return md5(implode('&', $parts));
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

    private function merchantId($value): ?int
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

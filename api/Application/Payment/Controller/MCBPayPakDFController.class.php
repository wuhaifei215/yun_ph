<?php

namespace Payment\Controller;

class MCBPayPakDFController extends PaymentController
{
    private const CREATE_PATH = '/api/xd/paymentOrder';
    private const QUERY_PATH = '/api/xd/queryDfOrder';
    private const BALANCE_PATH = '/api/xd/balanceQuery';

    private $code = 'MCBPayPakDF';

    public function __construct()
    {
        parent::__construct();
    }

    // 代付提交，按SodaPayPAKDF的流程组织，金额使用PKR原单位。
    public function PaymentExec($data, $config)
    {
        $bankName = isset($data['bankname']) && is_scalar($data['bankname']) ? strtoupper(trim((string)$data['bankname'])) : '';
        if (in_array($bankName, ['JAZZCASH', '0001'], true)) {
            $transactionType = '0001';
        } elseif (in_array($bankName, ['EASYPAISA', '0002'], true)) {
            $transactionType = '0002';
        } else {
            $return = ['status' => 3, 'msg' => '支付类型错误'];
            return $return;
        }

        $bankAccount = isset($data['banknumber']) ? (string)$data['banknumber'] : '';
        $gateway = $this->resolveEndpoint(isset($config['exec_gateway']) ? $config['exec_gateway'] : '', self::CREATE_PATH);
        $notifyUrl = $this->buildNotifyUrl();
        if ($gateway === '' || $notifyUrl === '' || empty($config['mch_id']) || empty($config['signkey'])) {
            $return = ['status' => 0, 'msg' => '代付配置不完整'];
            return $return;
        }

        $phone = '03' . sprintf('%09d', random_int(0, 999999999));
        $email = $phone . '@gmail.com';
        $post_data = [
            'merchantOrderNo' => (string)$data['orderid'],
            'merchantNo' => (string)$config['mch_id'],
            'orderAmount' => sprintf('%.2f', $data['money']),
            'bankAccount' => $bankAccount,
            'bankCode' => 'PAY',
            'payeeName' => (string)$data['bankfullname'],
            'phone' => $phone,
            'email' => $email,
            'notifyUrl' => $notifyUrl,
            'transactionType' => $transactionType,
        ];
        $post_data['sign'] = $this->sign($post_data, $config['signkey']);
        log_place_order($this->code, $data['orderid'] . '----提交', json_encode($post_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order($this->code, $data['orderid'] . '----提交地址', $gateway);

        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $post_data);
        $returnContent = $http['body'];
        $result = json_decode($returnContent, true);
        try {
            $endTime = microtime(true);
            $doTime = floor(($endTime - $beginTime) * 1000);
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $data['orderid'], isset($data['out_trade_no']) ? $data['out_trade_no'] : '',
                $gateway, $post_data, is_array($result) ? $result : $http, $doTime, '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $data['orderid'] . '----日志异常', $exception->getMessage());
        }
        log_place_order($this->code, $data['orderid'] . '----返回', json_encode(is_array($result) ? $result : $http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // 按MCBPAY协议判定：超时、504或非明确失败JSON保持处理中，禁止自动改派。
        if ($http['error'] !== '' || $http['http'] !== 200 || !is_array($result)) {
            $return = ['status' => 1, 'msg' => '下单结果未知，请查单或联系上游确认，禁止改派'];
        } elseif (isset($result['code'], $result['success']) && (string)$result['code'] === '200'
            && $result['success'] === true && !empty($result['result']['orderNo'])) {
            $return = ['status' => 1, 'msg' => '申请成功'];
        } elseif (isset($result['code'], $result['success']) && $result['success'] === false && (string)$result['code'] !== '200') {
            $return = ['status' => 3, 'msg' => isset($result['message']) && is_string($result['message']) ? trim(str_ireplace('MCBPAY', '', $result['message'])) : '明确拒绝下单'];
        } else {
            $return = ['status' => 1, 'msg' => '下单结果未知，请查单确认，禁止改派'];
        }
        return $return;
    }

    public function notifyurl()
    {
        $response = $this->readRequestData();
        $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        $orderid = isset($data['merchOrderNo']) && is_string($data['merchOrderNo']) ? $data['merchOrderNo'] : '';
        log_place_order($this->code . '_notifyurl', $orderid, json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        $config = $order ? M('pay_for_another')->where(['id' => $order['df_id'], 'code' => $this->code])->find() : [];
        $reply = 'fail';
        $message = '';
        if (!$order || !$config) {
            $message = '本地订单或代付配置不存在/通道不匹配';
        } elseif (!$this->verifySign($data, $config['signkey'])) {
            $message = '回调验签失败';
        } else {
            $mapped = $this->mapState($data);
            if ($mapped['status'] === 1) {
                $reply = 'success';
            } elseif (in_array($mapped['status'], [2, 3], true)) {
                $expected = $mapped['status'] === 2 ? '2' : '4';
                if (in_array((string)$order['status'], ['0', '1'], true)) {
                    $this->changeStatus($order['id'], $mapped['status'], ['memo' => $mapped['msg']
                        . (isset($mapped['remark']) ? '-' . $mapped['remark'] : '')], $local['table']);
                    $latest = $this->findOrder($orderid);
                    $order = $latest['order'];
                }
                if ($order && (string)$order['status'] === $expected) {
                    $reply = 'success';
                } else {
                    $message = '终态冲突或本地账务处理未完成';
                }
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
        $request = ['orderNo' => (string)$data['orderid'], 'merchNo' => (string)$config['mch_id']];
        $request['sign'] = $this->sign($request, $config['signkey']);
        $base = !empty($config['query_gateway']) ? $config['query_gateway'] : (isset($config['exec_gateway']) ? $config['exec_gateway'] : '');
        $http = $this->postJson($this->resolveEndpoint($base, self::QUERY_PATH), $request);
        log_place_order($this->code . '_PaymentQuery', $data['orderid'], json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        $result = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
        if ($http['error'] !== '' || $http['http'] !== 200 || !isset($response['code']) || (string)$response['code'] !== '200'
            || !$this->validOrderData($result, $data, $config, 'orderNo')) {
            return ['status' => 7, 'msg' => '查单失败或验签/订单校验失败，保留原状态'];
        }
        return $this->mapState($result);
    }

    public function queryBalance2($config)
    {
        $request = ['merchNo' => (string)$config['mch_id']];
        $request['sign'] = $this->sign($request, $config['signkey']);
        $base = !empty($config['serverreturn']) ? $config['serverreturn'] : (isset($config['exec_gateway']) ? $config['exec_gateway'] : '');
        $http = $this->postJson($this->resolveEndpoint($base, self::BALANCE_PATH), $request);
        log_place_order($this->code . '_queryBalance', '返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        if ($http['error'] === '' && $http['http'] === 200 && isset($response['code'], $response['result'])
            && (string)$response['code'] === '200' && $this->validAmount($response['result'])) {
            return ['resultCode' => '0', 'balance' => $response['result'], 'currency' => 'PKR'];
        }
        return ['resultCode' => '1', 'msg' => '余额查询失败'];
    }

    public function queryBalance()
    {
        if (!IS_AJAX) return;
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
<style type="text/css">
table.hovertable {width: 300px;font-family: verdana,arial,sans-serif;font-size:11px;color:#333333;border-width: 1px;border-color: #999999;border-collapse: collapse;}
table.hovertable th {background-color:#c3dde0;border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
table.hovertable tr {background-color:#f5f5f5;}
table.hovertable td {border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
</style>
<table class="hovertable">
<tr><th>说明</th><th>值</th></tr>
<tr onmouseout="this.style.backgroundColor='#f5f5f5';" onmouseover="this.style.backgroundColor='#009688';"><td>可用金额</td><td><b>$balance PKR</b></td></tr>
</table>
AAA;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function validOrderData(array $data, array $order, array $config, $orderField)
    {
        return $this->verifySign($data, $config['signkey'])
            && isset($data[$orderField], $data['merchNo'], $data['amount'], $data['orderState'], $order['money'])
            && (string)$data[$orderField] === (string)$order['orderid']
            && (string)$data['merchNo'] === (string)$config['mch_id']
            && $this->validAmount($data['amount']) && $this->validAmount($order['money'])
            && bccomp((string)$data['amount'], (string)$order['money'], 2) === 0;
    }

    private function mapState(array $data)
    {
        switch (isset($data['orderState']) ? (string)$data['orderState'] : '') {
            case '0': return ['status' => 2, 'msg' => '代付成功'];
            case '1': return ['status' => 3, 'msg' => '代付失败', 'remark' => isset($data['msg']) && is_string($data['msg']) ? $data['msg'] : ''];
            case '2': return ['status' => 1, 'msg' => '代付处理中'];
            // 不能使用普通失败退款覆盖已结算订单，冲正交给人工核账。
            case '3': return ['status' => 7, 'msg' => '代付冲正，请核对上游最终状态及账务'];
            default: return ['status' => 7, 'msg' => '未知代付状态，保留原状态'];
        }
    }

    private function sign(array $data, $key, $nonEmptyOnly = false)
    {
        unset($data['sign']);
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if ($nonEmptyOnly && ($value === '' || $value === null)) continue;
            if ($value !== null && !is_scalar($value)) return '';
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

    private function validAmount($amount)
    {
        return is_scalar($amount) && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$amount);
    }

    private function findOrder($orderid)
    {
        if (!preg_match('/^[a-zA-Z]\d{8}[a-zA-Z0-9_-]*$/D', (string)$orderid)) return ['order' => [], 'table' => ''];
        $model = D('Wttklist');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 1, 8))));
        return ['order' => (array)$model->table($table)->where(['orderid' => $orderid])->find(), 'table' => $table];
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

    private function buildNotifyUrl()
    {
        $domain = trim((string)C('NOTIFY_DOMAIN'));
        if ($domain === '') $domain = trim((string)C('DOMAIN'));
        if ($domain === '') return '';
        $base = preg_match('#^https?://#i', $domain) ? $domain : 'https://' . $domain;
        return rtrim($base, '/') . '/Payment_' . $this->code . '_notifyurl.html';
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
        try { logApiAddNotify($orderid, 1, $response, $message); } catch (\Exception $exception) {}
    }
}

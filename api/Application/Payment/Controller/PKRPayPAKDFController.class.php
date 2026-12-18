<?php

namespace Payment\Controller;

class PKRPayPAKDFController extends PaymentController
{
    private const CREATE_SCOPE = '/gateway/pk/v1/transfers';
    private const QUERY_SCOPE = '/gateway/pk/v1/transfers/status';
    private const BALANCE_SCOPE = '/gateway/pk/v1/wallet/balance';
    private $code = 'PKRPayPAKDF';

    public function __construct()
    {
        parent::__construct();
    }

    public function PaymentExec($data, $config)
    {
        $rail = isset($data['bankname']) && is_string($data['bankname']) ? strtoupper(trim($data['bankname'])) : '';
        if (!in_array($rail, ['EASYPAISA', 'JAZZCASH', 'BANK'], true)) {
            return ['status' => 3, 'msg' => '不支持的支付方式'];
        }
        $amount = $this->amountString($data['money']);
        $base = isset($config['exec_gateway']) ? $config['exec_gateway'] : '';
        $notifyUrl = $this->buildNotifyUrl();
        if ($amount === null || !$this->validReference($data['orderid'])
            || $this->resolveEndpoint($base, self::CREATE_SCOPE) === '' || $notifyUrl === ''
            || empty($config['mch_id']) || empty($config['signkey'])) {
            return ['status' => 0, 'msg' => '代付配置、金额或订单号错误，未提交'];
        }
        $request = [
            'merchant_id' => (string)$config['mch_id'], 'reference' => (string)$data['orderid'],
            'amount_pkr' => $amount, 'rail' => $rail, 'callback_url' => $notifyUrl,
            'payee_name' => (string)$data['bankfullname'], 'account_no' => (string)$data['banknumber'],
        ];
        // 钱包号码保留前导零；不附加猜测的 bank_id，PKR 文档说明无需填写。
        if ($rail !== 'BANK') $request['mobile'] = $request['account_no'];
        $beginTime = microtime(true);
        $exchange = $this->request($base, self::CREATE_SCOPE, $request, $config['signkey']);
        $response = $exchange['response'];
        try {
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $data['orderid'], isset($data['out_trade_no']) ? $data['out_trade_no'] : '',
                $this->resolveEndpoint($base, self::CREATE_SCOPE), $request, $response,
                floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $data['orderid'] . '----日志异常', $exception->getMessage());
        }
        if ($exchange['verified'] && isset($response['outcome'])) {
            if ($response['outcome'] === 'OK' && $this->validOrderData($response, $data, $config, false)
                && !empty($response['transaction_id'])) {
                if (!$this->savePlatformOrder($data['orderid'], $response['transaction_id'], $config['id'])) {
                    return ['status' => 1, 'msg' => '已受理但三方订单号保存失败或冲突，请查询原订单'];
                }
                $mapped = $this->mapState($response);
                return $mapped['status'] === 7 ? ['status' => 1, 'msg' => $mapped['msg']] : $mapped;
            }
            // 仅明确、验签通过的拒单结果可失败退款；其他异常继续查询原订单。
            if (in_array($response['outcome'], ['REJECTED', 'INVALID_REQUEST', 'AUTH_FAILED', 'UNAVAILABLE'], true)
                && (!isset($response['merchant_id']) || $response['merchant_id'] === (string)$config['mch_id'])
                && (!isset($response['reference']) || $response['reference'] === (string)$data['orderid'])) {
                return ['status' => 3, 'msg' => isset($response['description']) ? $response['description'] : '上游明确拒绝下单'];
            }
        }
        return ['status' => 1, 'msg' => '下单结果或响应签名待确认，请查询原订单，禁止改派'];
    }

    public function PaymentQuery($data, $config)
    {
        if (!$this->validReference($data['orderid']) || empty($config['mch_id']) || empty($config['signkey'])) {
            return ['status' => 7, 'msg' => '查单配置或订单号错误'];
        }
        $base = !empty($config['query_gateway']) ? $config['query_gateway'] : (isset($config['exec_gateway']) ? $config['exec_gateway'] : '');
        $exchange = $this->request($base, self::QUERY_SCOPE,
            ['merchant_id' => (string)$config['mch_id'], 'reference' => (string)$data['orderid']], $config['signkey']);
        $response = $exchange['response'];
        if (!$exchange['verified'] || !isset($response['outcome']) || $response['outcome'] !== 'OK'
            || !$this->validOrderData($response, $data, $config, false)) {
            return ['status' => 7, 'msg' => '查单失败或响应签名/订单信息不匹配，保留原状态'];
        }
        return $this->mapState($response);
    }

    private function mapState(array $data)
    {
        switch (isset($data['state']) ? $data['state'] : '') {
            case 'PENDING': return ['status' => 1, 'msg' => '代付处理中'];
            case 'SUCCEEDED': return ['status' => 2, 'msg' => '代付成功'];
            case 'FAILED':
                $reason = isset($data['failure_reason']) ? $data['failure_reason'] : (isset($data['description']) ? $data['description'] : '代付失败');
                return ['status' => 3, 'msg' => $reason, 'remark' => $reason];
            case 'REVERSED': return ['status' => 7, 'msg' => '代付冲正，请人工核账'];
            default: return ['status' => 7, 'msg' => '未知代付状态，请查询原订单'];
        }
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['reference']) && is_string($data['reference']) ? $data['reference'] : '';
        log_place_order($this->code . '_notifyurl', $orderid, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        $config = $order ? M('pay_for_another')->where(['id' => $order['df_id'], 'code' => $this->code])->find() : [];
        $reply = 'fail';
        $message = '';
        if (!$order || !$config) {
            $message = '订单或代付配置不存在/通道不匹配';
        } elseif (checkNotifyurlIp(getRealIp(), $config['notifyip']) !== true) {
            $message = '回调IP校验失败';
        } elseif (!$this->verifySign('notification', $data, $config['signkey'])) {
            $message = '回调验签失败';
        } elseif (!$this->validOrderData($data, $order, $config, true)) {
            $message = '回调订单信息不匹配';
        } else {
            $state = isset($data['state']) ? $data['state'] : '';
            if ($state === 'PENDING') {
                $reply = 'success';
            } elseif (in_array($state, ['SUCCEEDED', 'FAILED'], true)) {
                $message = $this->settleOrder($orderid, $data, $config);
                if ($message === '') $reply = 'success';
            } else {
                $message = '冲正或未知订单状态，请人工核账：' . $state;
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    private function validOrderData(array $data, array $order, array $config, $notification)
    {
        if (!$this->validIdentity($data, $config['mch_id'], $order['orderid'])
            || !isset($data['amount_pkr']) || !$this->sameAmount($data['amount_pkr'], $order['money'])) return false;
        if ($notification && (!isset($data['event'], $data['transaction_id'])
            || $data['event'] !== 'TRANSFER_UPDATED' || $data['transaction_id'] === '')) return false;
        return !isset($data['transaction_id']) || empty($order['three_orderid']) || $data['transaction_id'] === $order['three_orderid'];
    }

    // 串行处理同一订单终态，避免并发失败通知同时进入父类退款流程。
    private function settleOrder($orderid, array $data, array $config)
    {
        $locked = false;
        $lockKey = $this->code . '_notify_' . $orderid;
        try {
            $redis = $this->redis_connect();
            $token = bin2hex(random_bytes(16));
            if (!$redis->set($lockKey, $token, ['nx', 'ex' => 120])) return '订单正在处理，等待回调重试';
            $locked = true;
            $local = $this->findOrder($orderid);
            $order = $local['order'];
            if (!$order || (string)$order['df_id'] !== (string)$config['id']
                || (!empty($order['three_orderid']) && $order['three_orderid'] !== $data['transaction_id'])) {
                return '回调订单信息不匹配';
            }
            $success = $data['state'] === 'SUCCEEDED';
            if (in_array((string)$order['status'], ['0', '1'], true)) {
                if (!$this->savePlatformOrder($orderid, $data['transaction_id'], $config['id'])) return '三方订单号保存失败或冲突';
                $this->changeStatus($order['id'], $success ? 2 : 3,
                    ['memo' => $success ? '代付成功' : '代付失败-' . (isset($data['failure_reason']) ? $data['failure_reason'] : $data['state'])], $local['table']);
                $latest = $this->findOrder($orderid);
                $order = $latest['order'];
            }
            return $order && in_array((string)$order['status'], $success ? ['2', '3'] : ['4', '5'], true)
                ? '' : '终态冲突或本地账务处理未完成，请核账';
        } catch (\Throwable $exception) {
            log_place_order($this->code . '_notifyurl', $orderid . '----账务异常', $exception->getMessage());
            return '本地账务处理异常，等待回调重试';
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

    public function queryBalance2($config)
    {
        $base = !empty($config['serverreturn']) ? $config['serverreturn'] : (isset($config['exec_gateway']) ? $config['exec_gateway'] : '');
        if (empty($config['mch_id']) || empty($config['signkey']) || $this->resolveEndpoint($base, self::BALANCE_SCOPE) === '') {
            return ['resultCode' => '1', 'msg' => '余额查询配置不完整'];
        }
        $exchange = $this->request($base, self::BALANCE_SCOPE, ['merchant_id' => (string)$config['mch_id']], $config['signkey']);
        $data = $exchange['response'];
        if ($exchange['verified'] && isset($data['outcome'], $data['currency'], $data['merchant_id'], $data['available_pkr'])
            && $data['outcome'] === 'OK' && $data['currency'] === 'PKR' && $data['merchant_id'] === (string)$config['mch_id']
            && preg_match('/^\d+\.\d{2}$/D', $data['available_pkr']) && $this->amountString($data['available_pkr'], true) !== null) {
            return ['resultCode' => '0', 'balance' => $data['available_pkr'], 'currency' => 'PKR'];
        }
        return ['resultCode' => '1', 'msg' => '余额查询失败或响应签名/商户信息不匹配'];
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
        $html = <<<HTML
<style type="text/css">
table.hovertable {width: 200px;font-family: verdana,arial,sans-serif;font-size:11px;color:#333333;border-width: 1px;border-color: #999999;border-collapse: collapse;}
table.hovertable th {background-color:#c3dde0;border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
table.hovertable tr {background-color:#f5f5f5;}
table.hovertable td {border-width: 1px;padding: 8px;border-style: solid;border-color: #a9c6c9;}
</style>
<table class="hovertable">
<tr><th>说明</th><th>值</th></tr>
<tr onmouseout="this.style.backgroundColor='#f5f5f5';" onmouseover="this.style.backgroundColor='#009688';"><td>可用余额（PKR）</td><td><b>$balance</b></td></tr>
</table>
HTML;
        $this->ajaxReturn(['status' => 1, 'msg' => '成功', 'data' => $html]);
    }

    private function findOrder($orderid)
    {
        if (!$this->validReference($orderid) || !preg_match('/^[A-Za-z]\d{8}[A-Za-z0-9_-]*$/D', $orderid)) return ['order' => [], 'table' => ''];
        $model = D('Wttklist');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 1, 8))));
        return ['order' => (array)$model->table($table)->where(['orderid' => $orderid])->find(), 'table' => $table];
    }

    private function savePlatformOrder($orderid, $platformOrder, $configId)
    {
        $local = $this->findOrder($orderid);
        $order = $local['order'];
        if (!$order || (string)$order['df_id'] !== (string)$configId
            || !is_string($platformOrder) || $platformOrder === '' || strlen($platformOrder) > 100) return false;
        if (!empty($order['three_orderid'])) return $order['three_orderid'] === $platformOrder;
        D('Wttklist')->table($local['table'])->where(['orderid' => $orderid, 'df_id' => $configId,
            '_string' => "(three_orderid IS NULL OR three_orderid = '')"])->save(['three_orderid' => $platformOrder]);
        $latest = $this->findOrder($orderid);
        return $latest['order'] && isset($latest['order']['three_orderid']) && $latest['order']['three_orderid'] === $platformOrder;
    }

    private function buildNotifyUrl()
    {
        $domain = trim((string)C('NOTIFY_DOMAIN'));
        if ($domain === '') $domain = trim((string)C('DOMAIN'));
        if ($domain === '') return '';
        $base = preg_match('#^https?://#i', $domain) ? $domain : 'https://' . $domain;
        return rtrim($base, '/') . '/Payment_' . $this->code . '_notifyurl.html';
    }

    // v2.2：scope + LF + 按 ASCII 排序的原始字符串，返回小写十六进制 HMAC。
    private function sign($scope, array $data, $key)
    {
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if (!is_string($name) || !is_string($value) || !preg_match('/\A.{0,2048}\z/us', $value)) return '';
            if ($name === 'auth_tag' || $value === '') continue;
            $parts[] = $name . '=' . $value;
        }
        return hash_hmac('sha256', $scope . "\n" . implode('&', $parts), $key);
    }

    private function verifySign($scope, array $data, $key)
    {
        if (!isset($data['auth_tag']) || !is_string($data['auth_tag'])
            || !preg_match('/^[0-9a-f]{64}$/D', $data['auth_tag']) || $key === '') return false;
        $expected = $this->sign($scope, $data, $key);
        return $expected !== '' && hash_equals($expected, $data['auth_tag']);
    }

    // 本地 decimal(15,4) 的补零可规范为两位；实际超过两位的小数不能四舍五入。
    private function amountString($value, $allowZero = false)
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$value)
            || bccomp((string)$value, '0', 2) < ($allowZero ? 0 : 1)
            || bccomp((string)$value, '9999999999999999.99', 2) > 0) return null;
        return bcadd((string)$value, '0', 2);
    }

    private function sameAmount($received, $local)
    {
        return is_string($received) && preg_match('/^\d+(?:\.\d{1,2})?$/D', $received)
            && $this->amountString($received) !== null && $this->amountString($local) !== null
            && bccomp($received, (string)$local, 2) === 0;
    }

    private function validReference($reference)
    {
        return is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $reference);
    }

    private function validIdentity(array $data, $merchant, $reference)
    {
        return isset($data['merchant_id'], $data['currency'], $data['reference'])
            && $data['merchant_id'] === (string)$merchant && $data['currency'] === 'PKR'
            && $data['reference'] === (string)$reference;
    }

    // 可配置域名、/api 前缀或完整接口地址；部署前缀保留，签名 scope 始终不含 /api。
    private function resolveEndpoint($gateway, $scope)
    {
        $parts = parse_url(trim((string)$gateway));
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return '';
        $prefix = rtrim(isset($parts['path']) ? $parts['path'] : '', '/');
        $prefix = preg_replace('#/(?:api|gateway/pk/v1)(?:/.*)?$#', '', $prefix);
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $prefix . '/api' . $scope;
    }

    private function request($base, $scope, array $fields, $key)
    {
        $fields['auth_tag'] = $this->sign($scope, $fields, $key);
        $url = $this->resolveEndpoint($base, $scope);
        log_place_order($this->code, '提交地址', $url);
        log_place_order($this->code, '提交', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $http = $this->postJson($url, $fields);
        log_place_order($this->code, '返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        return ['http' => $http, 'response' => is_array($response) ? $response : [],
            'verified' => $http['error'] === '' && $http['http'] === 200 && is_array($response)
                && $this->verifySign('response:' . $scope, $response, $key)];
    }

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($url === '' || $json === false || empty($data['auth_tag'])) {
            return ['body' => '', 'error' => '请求地址或字符串参数无效', 'http' => 0];
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_USERAGENT => 'PKRPay/2.2', CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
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
        try { logApiAddNotify($orderid, 1, $data, $message); } catch (\Exception $exception) {}
    }
}

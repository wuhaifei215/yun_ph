<?php

namespace Payment\Controller;

class PKRPayPAKDFController extends PaymentController
{
    private const CREATE_PATH = '/api/payout/createOrder';
    private const BALANCE_PATH = '/api/optimized/payin/balance/query';
    private $code = 'PKRPayPAKDF';

    public function __construct()
    {
        parent::__construct();
    }

    // 沿用 H88Pay PaymentExec 的返回约定：1处理中，3明确失败，0未提交。
    public function PaymentExec($data, $config)
    {
        $tradeType = isset($data['bankname']) && is_string($data['bankname']) ? strtoupper(trim($data['bankname'])) : '';
        if (!in_array($tradeType, ['EASYPAISA', 'JAZZCASH'], true)) {
            return ['status' => 3, 'msg' => '仅支持JAZZCASH、EASYPAISA钱包出款'];
        }
        $amount = $this->amountNumber($data['money']);
        $gateway = $this->resolveEndpoint(isset($config['exec_gateway']) ? $config['exec_gateway'] : '', self::CREATE_PATH);
        $notifyUrl = $this->buildNotifyUrl();
        if ($amount === null || $gateway === '' || $notifyUrl === '' || empty($config['mch_id']) || empty($config['signkey'])) {
            return ['status' => 0, 'msg' => '代付配置或金额错误，未提交'];
        }
        $request = [
            'merchantNo' => (string)$config['mch_id'], 'orderNo' => (string)$data['orderid'],
            'amount' => $amount, 'tradeType' => $tradeType,
            'accountNo' => (string)$data['banknumber'], 'acctName' => (string)$data['bankfullname'],
            'timestamp' => $this->timestamp(), 'notifyUrl' => $notifyUrl,
        ];
        $request['signature'] = $this->sign($request, $config['signkey']);
        log_place_order($this->code, $data['orderid'] . '----提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        log_place_order($this->code, $data['orderid'] . '----提交地址', $gateway);
        $beginTime = microtime(true);
        $http = $this->postJson($gateway, $request);
        $response = json_decode($http['body'], true);
        log_place_order($this->code, $data['orderid'] . '----返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            logApiAddPayment('订单提交三方' . $this->code, __METHOD__, $data['orderid'], isset($data['out_trade_no']) ? $data['out_trade_no'] : '',
                $gateway, $request, is_array($response) ? $response : $http, floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $data['orderid'] . '----日志异常', $exception->getMessage());
        }
        // HTTP 404 是接口地址异常，不能按下单处理中返回。
        if ($http['error'] === '' && $http['http'] === 404) {
            return ['status' => 0, 'msg' => '代付接口返回HTTP 404，请检查网关地址'];
        }
        $result = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
        if ($http['error'] === '' && $http['http'] === 200 && isset($response['success'], $response['code'])
            && $response['success'] === true && (string)$response['code'] === '0'
            && isset($result['merchantId'], $result['merchantOrderId'], $result['orderNo'], $result['amount'], $result['status'])
            && (string)$result['merchantId'] === (string)$config['mch_id']
            && (string)$result['merchantOrderId'] === (string)$data['orderid']
            && is_string($result['orderNo']) && $result['orderNo'] !== ''
            && $this->sameAmount($result['amount'], $data['money'])) {
            $this->savePlatformOrder($data['orderid'], $result['orderNo'], $config['id']);
            // 同步受理（含 PENDING_APPROVAL）不等于到账，终态只由验签回调结算。
            return ['status' => 1, 'msg' => '申请正常，等待回调确认'];
        }
        // 上游没有稳定的拒单码。重复订单、409、500、超时都可能已经受理，禁止自动退款/改派。
        $message = isset($response['message']) && is_string($response['message']) ? $response['message'] : '';
        return ['status' => 1, 'msg' => '下单结果待确认，禁止改派，请联系上游核实' . ($message !== '' ? '：' . $message : '')];
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['merchantOrderNo']) && is_string($data['merchantOrderNo']) ? $data['merchantOrderNo'] : '';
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
        } elseif (!$this->verifySign($data, $config['signkey'])) {
            $message = '回调验签失败';
        } elseif (!isset($data['merchantNo'], $data['orderType'], $data['orderNo'], $data['amount'])
            || (string)$data['merchantNo'] !== (string)$config['mch_id'] || $data['orderType'] !== 'DF'
            || !is_string($data['orderNo']) || $data['orderNo'] === ''
            || (!empty($order['three_orderid']) && $data['orderNo'] !== $order['three_orderid'])
            || !$this->sameAmount($data['amount'], $order['money'])) {
            $message = '回调订单信息不匹配';
        } else {
            $state = isset($data['orderStatus']) ? $data['orderStatus'] : '';
            if (in_array($state, ['INIT', 'PENDING_APPROVAL', 'PROCESSING', 'PAYING'], true)) {
                $reply = 'success';
            } elseif (in_array($state, ['SUCCESS', 'FAIL', 'CLOSE'], true)) {
                $message = $this->settleOrder($orderid, $data, $config);
                if ($message === '') $reply = 'success';
            } else {
                $message = '未知订单状态，保留原状态';
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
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
                || (!empty($order['three_orderid']) && $order['three_orderid'] !== $data['orderNo'])) {
                return '回调订单信息不匹配';
            }
            $success = $data['orderStatus'] === 'SUCCESS';
            if (in_array((string)$order['status'], ['0', '1'], true)) {
                $this->savePlatformOrder($orderid, $data['orderNo'], $config['id']);
                $this->changeStatus($order['id'], $success ? 2 : 3,
                    ['memo' => $success ? '代付成功' : '代付失败-' . $data['orderStatus']], $local['table']);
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

    public function PaymentQuery($data, $config)
    {
        return ['status' => 7, 'msg' => '上游暂未提供独立代付订单查询接口，请使用回调或联系上游确认'];
    }

    public function queryBalance2($config)
    {
        $base = isset($config['serverreturn']) && trim((string)$config['serverreturn']) !== ''
            ? $config['serverreturn'] : (isset($config['exec_gateway']) ? $config['exec_gateway'] : '');
        $gateway = $this->resolveEndpoint($base, self::BALANCE_PATH);
        if ($gateway === '' || empty($config['mch_id']) || empty($config['signkey'])) {
            return ['resultCode' => '1', 'msg' => '余额查询配置不完整'];
        }
        $request = ['merchantNo' => (string)$config['mch_id'], 'timestamp' => $this->timestamp()];
        $request['signature'] = $this->sign($request, $config['signkey']);
        log_place_order($this->code . '_queryBalance', '提交地址', $gateway);
        log_place_order($this->code . '_queryBalance', '提交', json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $http = $this->postJson($gateway, $request);
        log_place_order($this->code . '_queryBalance', '返回', json_encode($http, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = json_decode($http['body'], true);
        if ($http['error'] === '' && $http['http'] === 200 && is_array($response)
            && isset($response['success'], $response['code'], $response['result'])
            && $response['success'] === true && in_array($response['code'], [0, '0'], true)
            && (is_int($response['result']) || is_float($response['result']))
            && is_finite((float)$response['result']) && $response['result'] >= 0) {
            // 无余额记录时 result=0 也是成功；返回的是可用余额，不包含冻结金额。
            return ['resultCode' => '0', 'balance' => $response['result'], 'currency' => 'PKR'];
        }
        return ['resultCode' => '1', 'msg' => is_array($response) && isset($response['message'])
            && is_string($response['message']) && $response['message'] !== '' ? $response['message'] : '余额查询失败，请稍后重试'];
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
        if (!is_string($orderid) || !preg_match('/^[a-zA-Z]\d{8}[a-zA-Z0-9_-]*$/D', $orderid)) return ['order' => [], 'table' => ''];
        $model = D('Wttklist');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 1, 8))));
        return ['order' => (array)$model->table($table)->where(['orderid' => $orderid])->find(), 'table' => $table];
    }

    private function savePlatformOrder($orderid, $platformOrder, $configId)
    {
        $local = $this->findOrder($orderid);
        if ($local['order'] && empty($local['order']['three_orderid'])) {
            $saved = D('Wttklist')->table($local['table'])->where(['orderid' => $orderid, 'df_id' => $configId,
                '_string' => "(three_orderid IS NULL OR three_orderid = '')"])->save(['three_orderid' => $platformOrder]);
            if ($saved === false) log_place_order($this->code, $orderid . '----保存三方订单号失败', $platformOrder);
        }
    }

    private function sign(array $data, $key)
    {
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $name => $value) {
            if (in_array(strtolower($name), ['sign', 'signature'], true) || $value === null) continue;
            if (!is_scalar($value)) return '';
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
            if (trim($value) === '') continue;
            $parts[] = $name . '=' . $value;
        }
        return base64_encode(hash_hmac('sha256', implode('&', $parts), $key, true));
    }

    private function verifySign(array $data, $key)
    {
        if (!isset($data['signature']) || !is_string($data['signature']) || $data['signature'] === '') return false;
        $expected = $this->sign($data, $key);
        return $expected !== '' && hash_equals($expected, $data['signature']);
    }

    private function amountNumber($amount)
    {
        // 账务库为 decimal(15,4)，允许两位之后的补零，但拒绝实际超过两位的小数。
        if (!is_scalar($amount) || !preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$amount)
            || bccomp((string)$amount, '0', 2) <= 0) return null;
        $normal = rtrim(rtrim(bcadd((string)$amount, '0', 2), '0'), '.');
        $number = strpos($normal, '.') === false ? (int)$normal : (float)$normal;
        if ((string)$number !== $normal || json_encode($number) !== $normal) return null;
        return $number;
    }

    private function sameAmount($left, $right)
    {
        return is_scalar($left) && is_scalar($right)
            && preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$left)
            && preg_match('/^\d+(?:\.\d{1,2}0*)?$/D', (string)$right)
            && bccomp((string)$left, (string)$right, 2) === 0;
    }

    private function timestamp()
    {
        static $previous = 0;
        $previous = max((int)floor(microtime(true) * 1000), $previous + 1);
        return (string)$previous;
    }

    private function resolveEndpoint($gateway, $path)
    {
        $parts = parse_url(trim((string)$gateway));
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return '';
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

    protected function readRequestData()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    protected function postJson($url, array $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($url === '' || $json === false) return ['body' => '', 'error' => '请求地址或参数无效', 'http' => 0];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'], CURLOPT_USERAGENT => 'PKRPay/1.0',
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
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

<?php

namespace Pay\Controller;

class PakEasypaisaPKRPayController extends PayController
{
    private const CREATE_SCOPE = '/gateway/pk/v1/collections';
    private const QUERY_SCOPE = '/gateway/pk/v1/collections/status';
    private $code = 'PakEasypaisaPKRPay';
    private $tradeType = 'EASYPAISA';

    public function __construct()
    {
        parent::__construct();
    }

    // 保持 H88Pay 的本地返回约定；只受理且没有支付地址时返回 PENDING，不拼接地址。
    public function Pay($array)
    {
        $orderid = I('request.pay_orderid', '');
        $order = $this->orderadd([
            'code' => $this->code, 'title' => 'Easypaisa-PKRPay', 'exchange' => 1,
            'gateway' => '', 'orderid' => '', 'out_trade_id' => $orderid,
            'channel' => $array, 'body' => I('request.pay_productname', ''),
        ]);
        if (isset($order['status']) && $order['status'] === 'error') {
            $this->showmessage($order['errorcontent']);
            return;
        }
        $amount = $this->amountString($order['amount']);
        $return_arr = ['status' => 'error', 'msg' => '代收配置、金额或订单号错误'];
        $response = [];
        $request = [];
        $beginTime = microtime(true);
        if ($amount !== null && $this->validReference($order['orderid'])
            && !empty($order['mch_id']) && !empty($order['signkey'])) {
            $request = [
                'merchant_id' => (string)$order['mch_id'], 'reference' => (string)$order['orderid'],
                'amount_pkr' => $amount, 'rail' => $this->tradeType, 'callback_url' => (string)$order['notifyurl'],
            ];
            $extends = json_decode(base64_decode((string)I('request.pay_extends', ''), true), true);
            // 可选身份字段按原值参与签名；不清理手机号中的 +。
            foreach (['phone' => 'mobile', 'real_name' => 'payer_name', 'email' => 'contact_email', 'account_no' => 'account_no'] as $source => $target) {
                if (isset($extends[$source]) && is_string($extends[$source]) && $extends[$source] !== '') {
                    $request[$target] = $extends[$source];
                }
            }
            $exchange = $this->request($order['gateway'], self::CREATE_SCOPE, $request, $order['signkey']);
            $response = $exchange['response'];
            if ($exchange['verified'] && isset($response['outcome'], $response['transaction_id'])
                && $response['outcome'] === 'OK' && $this->validIdentity($response, $order['mch_id'], $order['orderid'])
                && $response['transaction_id'] !== ''
                && (!isset($response['amount_pkr']) || $this->sameAmount($response['amount_pkr'], $order['amount']))) {
                $this->savePlatformOrder($order['orderid'], $response['transaction_id']);
                $url = isset($response['checkout_url']) && preg_match('#^https?://[^/\s]+#i', $response['checkout_url'])
                    ? $response['checkout_url'] : '';
                $return_arr = [
                    'status' => 'success', 'H5_url' => $url, 'pay_orderid' => $orderid,
                    'out_trade_id' => $order['orderid'], 'amount' => $amount, 'datetime' => date('Y-m-d'),
                ];
                foreach (['qr_payload', 'app_link', 'state'] as $field) {
                    if (isset($response[$field]) && $response[$field] !== '') $return_arr[$field] = $response[$field];
                }
                if ($url === '') $return_arr['state'] = isset($response['state']) ? $response['state'] : 'PENDING';
            } else {
                $return_arr = ['status' => 'error', 'msg' => $exchange['verified'] && !empty($response['description'])
                    ? $response['description'] : '下单结果或响应签名待确认，请查询原订单'];
            }
        }
        try {
            $redis = $this->redis_connect();
            $userpost = json_decode($redis->get('userpost_' . $order['out_trade_id']), true);
            logApiAddReceipt('下游商户提交', __METHOD__, $order['orderid'], $order['out_trade_id'], '/', $userpost, $return_arr, '0', '0', '1', '2');
            logApiAddReceipt('订单提交上游' . $this->code, __METHOD__, $order['orderid'], $order['out_trade_id'],
                $this->resolveEndpoint($order['gateway'], self::CREATE_SCOPE), $request, $response,
                floor((microtime(true) - $beginTime) * 1000), '0', '1', '2');
        } catch (\Exception $exception) {
            log_place_order($this->code, $order['orderid'] . '----日志异常', $exception->getMessage());
        }
        if (isset($array['userid']) && (string)$array['userid'] === '2' && $return_arr['status'] === 'success' && $return_arr['H5_url'] !== '') {
            echo '<script type="text/javascript">window.location.href='
                . json_encode($return_arr['H5_url'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
        } else {
            echo json_encode($return_arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    public function notifyurl()
    {
        $data = $this->readRequestData();
        $orderid = isset($data['reference']) && is_string($data['reference']) ? $data['reference'] : '';
        log_place_order($this->code . '_notifyurl', $orderid, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $order = $this->findOrder($orderid);
        $reply = 'fail';
        $message = '';
        if (!$order) {
            $message = '订单不存在或通道不匹配';
        } elseif ($this->verifyIpWhitelist($order['channel_id'], $orderid) !== true) {
            $message = '回调IP校验失败';
        } elseif (!$this->verifySign('notification', $data, $order['key'])) {
            $message = '回调验签失败';
        } elseif (!$this->validOrderData($data, $order, true)) {
            $message = '回调订单信息不匹配';
        } else {
            $state = isset($data['state']) ? $data['state'] : '';
            if ($state === 'SUCCEEDED' && $this->settledAmountMatches($data, $order['pay_amount'])) {
                if (!$this->savePlatformOrder($orderid, $data['transaction_id'])) {
                    $message = '三方订单号保存失败或冲突，等待重试';
                } else {
                    if (!in_array((string)$order['pay_status'], ['1', '2'], true)) {
                        $this->EditMoney($orderid, $this->code, 0, $data['transaction_id']);
                        $order = $this->findOrder($orderid);
                    }
                    if ($order && in_array((string)$order['pay_status'], ['1', '2'], true)) {
                        $reply = 'success';
                    } else {
                        $message = '本地入账未完成，等待回调重试';
                    }
                }
            } elseif ($state === 'PENDING') {
                $reply = 'success';
            } elseif ($state === 'FAILED' && !in_array((string)$order['pay_status'], ['1', '2'], true)) {
                $reply = 'success';
            } else {
                // PARTIAL、REVERSED、实付不符及终态冲突均不按原订单金额自动结算。
                $message = '订单状态或实付金额需人工核账：' . $state;
            }
        }
        $this->writeNotifyLog($orderid, $data, $message !== '' ? $message : $reply);
        header('Content-Type: text/plain; charset=utf-8');
        echo $reply;
    }

    // 兼容平台补单查询约定：仅已验签、身份金额匹配的成功订单返回 1。
    public function queryOrder($orderid, $memberid, $key)
    {
        $order = $this->findOrder($orderid);
        if (!$order) return '本地订单不存在或通道不匹配';
        $channel = M('Channel')->where(['id' => $order['channel_id'], 'code' => $this->code])->find();
        $exchange = $this->request(isset($channel['gateway']) ? $channel['gateway'] : '', self::QUERY_SCOPE,
            ['merchant_id' => (string)$order['memberid'], 'reference' => (string)$orderid], $order['key']);
        $data = $exchange['response'];
        if ($exchange['verified'] && isset($data['outcome'], $data['state']) && $data['outcome'] === 'OK'
            && $this->validOrderData($data, $order, false) && $data['state'] === 'SUCCEEDED'
            && $this->settledAmountMatches($data, $order['pay_amount'])) return 1;
        return $exchange['verified'] ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '查单响应或签名校验失败，保留原状态';
    }

    private function settledAmountMatches(array $data, $amount)
    {
        return !isset($data['settled_pkr']) || $this->sameAmount($data['settled_pkr'], $amount);
    }

    private function validOrderData(array $data, array $order, $notification)
    {
        if (!$this->validIdentity($data, $order['memberid'], $order['pay_orderid'])
            || !isset($data['amount_pkr']) || !$this->sameAmount($data['amount_pkr'], $order['pay_amount'])) return false;
        if ($notification && (!isset($data['event'], $data['transaction_id'])
            || $data['event'] !== 'COLLECTION_UPDATED' || $data['transaction_id'] === '')) return false;
        // 查单不保证返回 transaction_id，receipt_id 不能用来覆盖创建时的交易编号。
        return !isset($data['transaction_id']) || empty($order['three_orderid']) || $data['transaction_id'] === $order['three_orderid'];
    }

    private function findOrder($orderid)
    {
        if (!$this->validReference($orderid) || !preg_match('/^\d{8}[A-Za-z0-9_-]*$/D', $orderid)) return [];
        $model = D('Order');
        return (array)$model->table($model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8)))))
            ->where(['pay_orderid' => $orderid, 'pay_tongdao' => $this->code])->find();
    }

    private function savePlatformOrder($orderid, $platformOrder)
    {
        $order = $this->findOrder($orderid);
        if (!$order || !is_string($platformOrder) || $platformOrder === '' || strlen($platformOrder) > 40) return false;
        if (!empty($order['three_orderid'])) return $order['three_orderid'] === $platformOrder;
        $model = D('Order');
        $table = $model->getRealTableName(date('Ymd', strtotime(substr($orderid, 0, 8))));
        $model->table($table)->where(['pay_orderid' => $orderid, 'pay_tongdao' => $this->code,
            '_string' => "(three_orderid IS NULL OR three_orderid = '')"])->save(['three_orderid' => $platformOrder]);
        $latest = $this->findOrder($orderid);
        return $latest && isset($latest['three_orderid']) && $latest['three_orderid'] === $platformOrder;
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
        try { logApiAddNotify($orderid, 0, $data, $message); } catch (\Exception $exception) {}
    }
}

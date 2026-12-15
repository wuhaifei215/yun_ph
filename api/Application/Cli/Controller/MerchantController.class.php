<?php

namespace Cli\Controller;

use Org\Util\GoogleAuthenticator;
use YunPh\Cache\ChannelConfigCache;
use Think\Controller;
use Think\Log;

require_once dirname(__DIR__, 4) . '/shared/ChannelConfigCache.php';

class MerchantController extends Controller
{
    private const HISTORY_QUERY_PAUSE_US = 10000;
    private const MERCHANT_PAUSE_US = 50000;
    private const ORDER_RECHECK_OVERLAP_SECONDS = 300;

    public function index()
    {
        $now = time();
        $cutoff = $now - 60 * 86400;

        $eligible = [
            'groupid' => 4,
            'status' => 1,
            'regdatetime' => ['lt', $cutoff],
            'last_login_time' => ['lt', $cutoff],
        ];
        $member = M('Member');
        $lastId = 0;
        $processed = 0;
        $failed = 0;
        while (true) {
            $batchStartedAt = time();
            $eligible['id'] = ['gt', $lastId];
            $batch = $member->master(true)->where($eligible)->field('id')->order('id ASC')->limit(200)->select();
            if ($batch === false) {
                throw new \RuntimeException('读取待处理商户失败');
            }
            if (!$batch) {
                break;
            }
            $ids = array_map('intval', array_column($batch, 'id'));
            $lastId = end($ids);
            $inactiveIds = $this->excludeMerchantsWithOrders($ids, $cutoff, self::HISTORY_QUERY_PAUSE_US);
            // 订单可能在批次开始前取得创建时间，随后才提交。
            $recheckSince = max($cutoff, $batchStartedAt - self::ORDER_RECHECK_OVERLAP_SECONDS);
            foreach ($inactiveIds as $id) {
                usleep(self::MERCHANT_PAUSE_US);
                $eligible['id'] = $id;
                $member->startTrans();
                try {
                    $merchant = $member->where($eligible)->lock(true)->find();
                    if ($merchant === false) {
                        throw new \RuntimeException('复核商户失败');
                    }
                    if (!$merchant || !$this->excludeMerchantsWithOrders([$id], $recheckSince)) {
                        $member->rollback();
                        continue;
                    }
                    $products = $this->disableMerchant($merchant, $cutoff);
                    if (!$member->commit()) {
                        throw new \RuntimeException('提交商户处置失败');
                    }
                    ++$processed;
                } catch (\Throwable $error) {
                    $member->rollback();
                    ++$failed;
                    fwrite(STDERR, "商户 {$id} 处置失败\n");
                    continue;
                }
                $this->refreshProducts($id, $products);
            }
        }

        echo "已处置 {$processed} 个商户，失败 {$failed} 个。\n";
        if ($failed > 0) {
            exit(1);
        }
    }

    private function excludeMerchantsWithOrders(array $ids, $since, $pauseUs = 0)
    {
        $start = date('Y-m-d H:i:s', $since);
        $range = ['between', [$start, date('Y-m-d H:i:s')]];
        $orderTables = D('Order')->getTables(['pay_applydate' => $range]);
        $payoutTables = D('Wttklist')->getTables(['sqdatetime' => $range]);
        $sources = [
            [array_merge($orderTables, [M('Order')->getTableName()]), 'pay_memberid', 'pay_applydate', $since, 10000],
            [array_merge($payoutTables, [M('Wttklist')->getTableName()]), 'userid', 'sqdatetime', $start, 0],
            [[M('DfApiOrder')->getTableName()], 'userid', 'create_time', $since, 0],
        ];
        $remaining = array_fill_keys($ids, true);
        foreach ($sources as list($tables, $merchantField, $timeField, $threshold, $offset)) {
            foreach (array_unique($tables) as $table) {
                if ($pauseUs > 0) {
                    usleep($pauseUs);
                }
                $orderMerchantIds = [];
                foreach ($remaining as $id => $unused) {
                    $orderMerchantIds[] = $id + $offset;
                }
                $rows = M()->table($table)->master(true)->where([
                    $merchantField => ['in', $orderMerchantIds],
                    $timeField => ['egt', $threshold],
                ])->field($merchantField)->distinct(true)->select();
                if ($rows === false) {
                    throw new \RuntimeException('查询商户订单失败');
                }
                foreach ($rows as $row) {
                    unset($remaining[(int) $row[$merchantField] - $offset]);
                }
                if (!$remaining) {
                    return [];
                }
            }
        }
        return array_keys($remaining);
    }

    private function disableMerchant(array $merchant, $cutoff)
    {
        $id = (int) $merchant['id'];
        $password = (string) random_int(1, 9);
        $length = random_int(8, 12);
        while (strlen($password) < $length) {
            $password .= random_int(0, 9);
        }

        $updated = M('Member')->where(['id' => $id])->save([
            'status' => 0,
            'df_api' => 0,
            'session_random' => bin2hex(random_bytes(16)),
            'password' => md5($password . $merchant['salt']),
            'apikey' => bin2hex(random_bytes(16)),
            'google_secret_key' => (new GoogleAuthenticator())->createSecret(32),
        ]);
        if ($updated !== 1) {
            throw new \RuntimeException('禁用商户账号失败');
        }

        $closed = [];
        $products = [];
        foreach (['ProductUser', 'UserPayForAnother'] as $table) {
            $where = ['userid' => $id, 'status' => ['neq', 0]];
            $model = M($table);
            $rows = $model->where($where)->field('pid')->lock(true)->select();
            if ($rows === false) {
                throw new \RuntimeException('读取商户产品失败');
            }
            $closed[$table] = $model->where($where)->setField('status', 0);
            if ($closed[$table] === false) {
                throw new \RuntimeException('关闭商户产品失败');
            }
            $products[$table] = array_unique(array_column($rows ?: [], 'pid'));
        }

        $audit = M('MerchantDormancyLog')->add([
            'merchant_id' => $id,
            'cutoff_at' => $cutoff,
            'last_login_at' => $merchant['last_login_time'],
            'created_at' => time(),
            'actions' => 'account_disabled,password_rotated,products_closed,payout_api_disabled,api_key_rotated,google_secret_rotated,sessions_revoked',
            'collection_products_closed' => $closed['ProductUser'],
            'payout_products_closed' => $closed['UserPayForAnother'],
        ]);
        if (!$audit) {
            throw new \RuntimeException('保存商户处置记录失败');
        }
        return $products;
    }

    private function refreshProducts($id, array $products)
    {
        if (!$products['ProductUser'] && !$products['UserPayForAnother']) {
            return;
        }
        try {
            $redis = new \Redis();
            $redis->connect(C('REDIS_HOST'), C('REDIS_PORT'));
            $redis->auth(C('REDIS_PWD'));
            foreach ($products as $table => $pids) {
                foreach ($pids as $pid) {
                    ChannelConfigCache::refresh($redis, $table, ['userid' => $id, 'pid' => $pid]);
                }
            }
        } catch (\Throwable $error) {
            Log::record("商户 {$id} 的产品缓存刷新失败", Log::ERR);
        }
    }
}

<?php

/**
 * Standalone routing regression checks; no framework, database or Redis server.
 * Run: php api/Tests/StrategyRouteServiceTest.php
 */

class StrategyRouteFixture
{
    public static $rows = [];

    public static function reset()
    {
        self::$rows = [
            'Member' => [['id' => 7, 'country_id' => 1]],
            'Country' => [['id' => 1, 'currency' => 'PHP']],
            'Product' => [
                ['id' => 10, 'paytype' => 1, 'status' => 1],
                ['id' => 11, 'paytype' => 2, 'status' => 1],
                ['id' => 12, 'paytype' => 1, 'status' => 1],
            ],
            'ProductUser' => [
                ['userid' => 7, 'pid' => 10, 'status' => 1],
                ['userid' => 7, 'pid' => 11, 'status' => 1],
            ],
            'UserPayForAnother' => [['userid' => 7, 'pid' => 10, 'status' => 1]],
            'MemberStrategy' => [
                ['userid' => 7, 'productid' => 10, 'type' => 1, 'status' => 1, 'strategyid' => 100],
                ['userid' => 7, 'productid' => 11, 'type' => 1, 'status' => 1, 'strategyid' => 101],
                ['userid' => 7, 'productid' => 10, 'type' => 2, 'status' => 1, 'strategyid' => 102],
            ],
            'Strategy' => [
                ['id' => 100, 'productid' => 10, 'type' => 1, 'currency' => 'PHP', 'status' => 1],
                ['id' => 101, 'productid' => 11, 'type' => 1, 'currency' => 'PHP', 'status' => 1],
                ['id' => 102, 'productid' => 10, 'type' => 2, 'currency' => 'PHP', 'status' => 1],
            ],
            'StrategyTier' => [
                ['id' => 200, 'strategyid' => 100, 'status' => 1, 'sort' => 1, 'tier_min' => 1, 'tier_max' => 1000,
                    'channel_config' => '[{"channel_id":20,"weight":1},{"channel_id":21,"weight":5}]', 'channel_ids' => ''],
                ['id' => 201, 'strategyid' => 101, 'status' => 1, 'sort' => 1, 'tier_min' => 1, 'tier_max' => 1000,
                    'channel_config' => '[{"channel_id":22,"weight":1}]', 'channel_ids' => ''],
                ['id' => 202, 'strategyid' => 102, 'status' => 1, 'sort' => 1, 'tier_min' => 1, 'tier_max' => 1000,
                    'channel_config' => '[{"channel_id":30,"weight":1}]', 'channel_ids' => ''],
            ],
            'Channel' => [
                ['id' => 20, 'status' => 1, 'paytype' => 1, 'min_money' => 1, 'max_money' => 500],
                ['id' => 21, 'status' => 1, 'paytype' => 2, 'min_money' => 1, 'max_money' => 1000],
                ['id' => 22, 'status' => 1, 'paytype' => 2, 'min_money' => 1, 'max_money' => 1000],
            ],
            'PayForAnother' => [['id' => 30, 'status' => 1, 'paytype' => 1, 'code' => 'Demo']],
        ];
    }
}

class StrategyRouteFakeModel
{
    private $table;
    private $where = [];
    private $order = '';

    public function __construct($table) { $this->table = $table; }
    public function where($where) { $this->where = $where; return $this; }
    public function field($fields) { return $this; }
    public function order($order) { $this->order = $order; return $this; }
    public function find()
    {
        $rows = $this->select();
        return $rows ? $rows[0] : null;
    }
    public function getField($field)
    {
        $row = $this->find();
        return $row ? $row[$field] : null;
    }
    public function select()
    {
        $rows = array_values(array_filter(StrategyRouteFixture::$rows[$this->table] ?? [], function ($row) {
            foreach ($this->where as $key => $value) {
                if (!array_key_exists($key, $row) || (string) $row[$key] !== (string) $value) {
                    return false;
                }
            }
            return true;
        }));
        if ($this->order === 'sort ASC') {
            usort($rows, function ($a, $b) { return $a['sort'] <=> $b['sort']; });
        }
        return $rows;
    }
}

class StrategyRouteFakeRedis
{
    private $values = [];
    public function get($key) { return $this->values[$key] ?? false; }
    public function set($key, $value, $expire = null) { $this->values[$key] = $value; return true; }
    public function del($key) { unset($this->values[$key]); return 1; }
    public function keys($pattern) { return []; }
    public function eval($script, $args, $numKeys) { return false; }
}

class StrategyRouteFailingRedis extends StrategyRouteFakeRedis
{
    public function get($key) { throw new RuntimeException('Redis disconnected'); }
}

class StrategyRouteFailingSetRedis extends StrategyRouteFakeRedis
{
    public function set($key, $value, $expire = null) { throw new RuntimeException('Redis disconnected while writing'); }
}

class StrategyRouteFailingEvalRedis extends StrategyRouteFakeRedis
{
    public function eval($script, $args, $numKeys) { throw new Error('Redis eval failed'); }
}

function M($table) { return new StrategyRouteFakeModel($table); }
function C($key) { return $key === 'STRATEGY_LOG_ENABLED' ? false : null; }

require_once __DIR__ . '/../Application/Common/Service/StrategyRouteService.class.php';

function routeServiceWith($redis)
{
    $class = new ReflectionClass('Common\\Service\\StrategyRouteService');
    $service = $class->newInstanceWithoutConstructor();
    $property = $class->getProperty('redis');
    $property->setAccessible(true);
    $property->setValue($service, $redis);
    return $service;
}

function expectRoute($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

StrategyRouteFixture::reset();
$service = routeServiceWith(new StrategyRouteFakeRedis());

$first = $service->routeChannel(7, 10, 50, 1, 'order-1', 'PHP');
expectRoute($first && $first['id'] == 20, 'Product 10 must use its own matching channel');

$second = $service->routeChannel(7, 11, 50, 1, 'order-2', 'PHP');
expectRoute($second && $second['id'] == 22, 'Product 11 must use a separate strategy');

expectRoute($service->routeChannel(7, 10, 600, 1, 'order-3', 'PHP') === null,
    'An over-limit channel and a wrong-paytype channel must both be excluded');
expectRoute($service->routeChannel(7, 10, 50, 1, 'order-4', 'PKR') === null,
    'Request currency must match the merchant country');
expectRoute($service->routeChannel(7, 12, 50, 1, 'order-5', 'PHP') === null,
    'A product not opened for the merchant must not route');

$withdrawal = $service->routeChannel(7, 10, 50, 2, 'order-6', 'PHP');
expectRoute($withdrawal && $withdrawal['id'] == 30, 'Withdrawal must use its own strategy type');

// The legacy channel_ids branch must apply the same availability checks.
StrategyRouteFixture::$rows['StrategyTier'][0]['channel_config'] = '[]';
StrategyRouteFixture::$rows['StrategyTier'][0]['channel_ids'] = '21';
$direct = routeServiceWith(new StrategyRouteFakeRedis());
expectRoute($direct->routeChannel(7, 10, 50, 1, 'order-7', 'PHP') === null,
    'A direct channel with the wrong paytype must be rejected');

// A failed Redis connection must still allow database based routing.
StrategyRouteFixture::reset();
$offline = routeServiceWith(new Common\Service\StrategyNullRedis());
$fallback = $offline->routeChannel(7, 10, 50, 1, 'order-8', 'PHP');
expectRoute($fallback && $fallback['id'] == 20, 'Routing must work without Redis');

$disconnected = routeServiceWith(new StrategyRouteFailingRedis());
$recovered = $disconnected->routeChannel(7, 10, 50, 1, 'order-9', 'PHP');
expectRoute($recovered && $recovered['id'] == 20, 'Routing must survive Redis disconnecting during a request');

$writeFailure = routeServiceWith(new StrategyRouteFailingSetRedis());
$writeRecovered = $writeFailure->routeChannel(7, 10, 50, 1, 'order-10', 'PHP');
expectRoute($writeRecovered && $writeRecovered['id'] == 20,
    'Routing must survive Redis disconnecting while writing cache');

$evalFailure = routeServiceWith(new StrategyRouteFailingEvalRedis());
$evalRecovered = $evalFailure->routeChannel(7, 10, 50, 1, 'order-11', 'PHP');
expectRoute($evalRecovered && $evalRecovered['id'] == 20,
    'Channel loading must survive Redis eval raising an error');

// Historical associations without a product stay in the database but cannot route.
StrategyRouteFixture::reset();
StrategyRouteFixture::$rows['MemberStrategy'][0]['productid'] = null;
$legacyAssociation = routeServiceWith(new StrategyRouteFakeRedis());
expectRoute($legacyAssociation->routeChannel(7, 10, 50, 1, 'order-12', 'PHP') === null,
    'A historical association with no product must not route');

echo "StrategyRouteService checks passed\n";

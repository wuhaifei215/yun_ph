<?php
namespace YunPh\Cache;

/** 代收、代付通道配置缓存；仅缓存配置，不缓存余额和订单风控统计。 */
class ChannelConfigCache
{
    const TTL = 60;

    private static function key($table, array $where)
    {
        $tables = ['Product', 'Channel', 'ProductUser', 'PayForAnother', 'UserPayForAnother'];
        if (!in_array($table, $tables, true)) {
            throw new \InvalidArgumentException('不支持的通道配置类型');
        }
        if ($table === 'ProductUser' || $table === 'UserPayForAnother') {
            return 'YunPh:ChannelConfig:v1:' . $table . '_' . intval($where['pid']) . '_' . intval($where['userid']);
        }
        return 'YunPh:ChannelConfig:v1:' . $table . '_' . intval($where['id']);
    }

    /** 完整缓存记录；关闭或删除的配置统一返回空，空结果也缓存，避免反复查库。 */
    public static function get($redis, $table, array $where)
    {
        $key = self::key($table, $where);
        try {
            $revision = $redis->get($key . ':revision');
            $cached = $redis->get($key);
            if ($cached !== false) {
                $record = json_decode($cached, true);
                if (is_array($record)) {
                    return self::enabled($record);
                }
            }
        } catch (\Exception $e) {
            return self::enabled(M($table)->where($where)->find() ?: []);
        }
        $record = M($table)->where($where)->find() ?: [];
        try {
            // 保存期间配置若已更新，旧请求不得将旧值重新写回缓存。
            $script = "if (redis.call('GET', KEYS[2]) or '') == ARGV[1] then return redis.call('SETEX', KEYS[1], ARGV[2], ARGV[3]) end return 0";
            $redis->eval($script, [$key, $key . ':revision', (string)$revision, self::TTL, json_encode($record, JSON_UNESCAPED_UNICODE)], 2);
        } catch (\Exception $e) {
            // 缓存异常时仍使用数据库查询结果。
        }
        return self::enabled($record);
    }

    private static function enabled(array $record)
    {
        return isset($record['status']) && intval($record['status']) === 1 ? $record : [];
    }

    /** 必须在数据库写入成功且事务提交后调用，同时失效旧键并预热完整配置。 */
    public static function refresh($redis, $table, array $where)
    {
        $key = self::key($table, $where);
        try {
            $legacy = $table === 'Channel' ? 'channel_' . intval($where['id']) : substr($key, strlen('YunPh:ChannelConfig:v1:'));
            $redis->eval("redis.call('INCR', KEYS[2]); redis.call('DEL', KEYS[1], KEYS[3]); return 1", [$key, $key . ':revision', $legacy], 3);
            self::get($redis, $table, $where);
        } catch (\Exception $e) {
            \Think\Log::record('通道配置缓存更新失败：' . $table, 'ERR');
        }
    }
}

<?php

namespace OrderStorage;

final class WriteMode
{
    const LEGACY = 'legacy';
    const DUAL = 'dual';
    const V2 = 'v2';

    public static function resolve($mode = null)
    {
        if ($mode === null || $mode === '') {
            $configured = getenv('ORDER_STORAGE_WRITE_MODE');
            $mode = $configured === false || $configured === '' ? self::LEGACY : $configured;
        }
        $mode = strtolower(trim((string) $mode));
        if (!in_array($mode, array(self::LEGACY, self::DUAL, self::V2), true)) {
            throw new \InvalidArgumentException('Unsupported order storage write mode');
        }
        return $mode;
    }

    public static function requireLegacy($mode = null)
    {
        $mode = self::resolve($mode);
        if ($mode !== self::LEGACY) {
            throw new \LogicException('Dual and v2 writes are not available before migration gates pass');
        }
        return $mode;
    }
}

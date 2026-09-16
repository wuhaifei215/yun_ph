<?php

namespace OrderStorage;

final class Consistency
{
    const STRONG = 'strong';
    const EVENTUAL = 'eventual';

    public static function normalize($consistency)
    {
        $consistency = strtolower(trim((string) $consistency));
        if (!in_array($consistency, array(self::STRONG, self::EVENTUAL), true)) {
            throw new \InvalidArgumentException('Unsupported consistency mode');
        }

        return $consistency;
    }

    public static function usesPrimary($consistency)
    {
        return self::normalize($consistency) === self::STRONG;
    }
}

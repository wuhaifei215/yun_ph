<?php

namespace OrderStorage\Pagination;

final class CursorCodec
{
    const INTEGER_TIME = 'integer';
    const DATETIME_TIME = 'datetime';

    public static function encode(array $cursor)
    {
        if (!array_key_exists('time', $cursor) || !array_key_exists('id', $cursor)) {
            throw new \InvalidArgumentException('Cursor requires time and id');
        }

        $payload = json_encode(array('v' => 1, 't' => $cursor['time'], 'i' => $cursor['id']));
        if ($payload === false) {
            throw new \InvalidArgumentException('Cursor cannot be encoded');
        }

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    public static function decode($token, $timeType)
    {
        $token = trim((string) $token);
        if ($token === '') {
            return null;
        }
        if (strlen($token) > 256 || !preg_match('/^[A-Za-z0-9_-]+$/D', $token)) {
            throw new \InvalidArgumentException('Invalid cursor token');
        }

        $padding = strlen($token) % 4;
        if ($padding) {
            $token .= str_repeat('=', 4 - $padding);
        }
        $json = base64_decode(strtr($token, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || count($data) !== 3 || !isset($data['v'], $data['t'], $data['i'])
            || (int) $data['v'] !== 1) {
            throw new \InvalidArgumentException('Invalid cursor payload');
        }

        $id = filter_var($data['i'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($id === false) {
            throw new \InvalidArgumentException('Invalid cursor id');
        }

        if ($timeType === self::INTEGER_TIME) {
            $time = filter_var($data['t'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
            if ($time === false) {
                throw new \InvalidArgumentException('Invalid integer cursor time');
            }
        } elseif ($timeType === self::DATETIME_TIME) {
            $time = trim((string) $data['t']);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time);
            $errors = \DateTimeImmutable::getLastErrors();
            if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                || $date->format('Y-m-d H:i:s') !== $time) {
                throw new \InvalidArgumentException('Invalid datetime cursor time');
            }
        } else {
            throw new \InvalidArgumentException('Unsupported cursor time type');
        }

        return array('time' => $time, 'id' => $id);
    }
}

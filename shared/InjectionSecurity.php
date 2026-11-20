<?php
namespace YunPh\Security {

/** Context-specific validation/encoding. Never treat request data as SQL syntax. */
final class InjectionSecurity
{
    public static function routeName($value, $nested = false)
    {
        $pattern = $nested ? '/\A[A-Za-z][A-Za-z0-9_]*(?:\/[A-Za-z][A-Za-z0-9_]*)*\z/'
            : '/\A[A-Za-z][A-Za-z0-9_]*\z/';
        if (!is_string($value) || !preg_match($pattern, $value)) {
            throw new \InvalidArgumentException('Invalid route name');
        }
        return $value;
    }

    public static function positiveAmount($value)
    {
        if (!is_string($value)
            || !preg_match('/\A(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,4})?\z/', $value)
            || bccomp($value, '0', 4) <= 0) {
            throw new \InvalidArgumentException('Invalid money amount');
        }
        return $value;
    }

    public static function assertRequestShape($value)
    {
        if (!is_array($value)) {
            return;
        }
        if (isset($value[0]) && is_string($value[0])
            && in_array(strtolower(trim($value[0])), ['exp', 'bind'], true)) {
            throw new \InvalidArgumentException('SQL expressions are not accepted as input');
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), ['_string', '_query', '_complex', '_logic'], true)) {
                throw new \InvalidArgumentException('SQL options are not accepted as input');
            }
            self::assertRequestShape($item);
        }
    }

    // For a value INSIDE an existing quoted JS string, including HTML event attributes.
    public static function jsString($value)
    {
        $encoded = json_encode((string) $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        return substr($encoded, 1, -1);
    }
}

}

namespace {
    function security_js_string($value)
    {
        return \YunPh\Security\InjectionSecurity::jsString($value);
    }

    function security_json($value)
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    // For a quoted JS string that will subsequently be inserted as HTML.
    function security_js_html($value)
    {
        return security_js_string(htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'));
    }

    function security_html_url($value)
    {
        $value = (string) $value;
        if (preg_match('/[\x00-\x20\x7f]/', $value)
            || !preg_match('~\A(?:https?://|/(?!/)|[A-Za-z0-9_.-]+/)~i', $value)) {
            return '';
        }
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaystackReference
{
    public static function build(int $idCart, int $time, string $key): string
    {
        return 'order_' . $idCart . '_' . $time . '_'
            . substr(hash_hmac('sha256', 'paystack_ref|' . $idCart . '|' . $time, $key), 0, 16);
    }

    public static function issue(int $idCart): string
    {
        return self::build((int) $idCart, time(), _COOKIE_KEY_);
    }

    /**
     * @param mixed $reference
     *
     * @return int|null the cart id the reference was signed for, null if malformed or forged
     */
    public static function parse($reference, string $key): ?int
    {
        if (!is_string($reference)
            || !preg_match('/^order_([1-9][0-9]{0,9})_([1-9][0-9]{0,10})_([0-9a-f]{16})$/D', $reference, $m)) {
            return null;
        }

        // Rebuilding the canonical form rejects anything the regex let through that we would not have issued.
        return hash_equals(self::build((int) $m[1], (int) $m[2], $key), $reference) ? (int) $m[1] : null;
    }

    /**
     * @param mixed $reference
     *
     * @return int|null the cart id the reference was signed for with the shop key
     */
    public static function cartFor($reference): ?int
    {
        return self::parse($reference, _COOKIE_KEY_);
    }

    /**
     * @param mixed $reference
     *
     * @return int|null cart id of an unsigned pre-1.3.4 reference
     */
    public static function parseLegacy($reference): ?int
    {
        if (!is_string($reference) || !preg_match('/^order_([1-9][0-9]{0,9})_([1-9][0-9]{0,10})$/D', $reference, $m)) {
            return null;
        }

        return (int) $m[1];
    }
}

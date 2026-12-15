<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaystackConfig
{
    // Severity of every row the module writes to the shop log.
    const LOG_SEVERITY = 3;

    public static function isTestMode(): bool
    {
        return (string) Configuration::get('PAYSTACK_MODE') === '1';
    }

    public static function publicKey(): string
    {
        return self::key(self::isTestMode() ? 'PAYSTACK_TEST_PUBLICKEY' : 'PAYSTACK_LIVE_PUBLICKEY');
    }

    public static function secretKey(): string
    {
        return self::key(self::isTestMode() ? 'PAYSTACK_TEST_SECRETKEY' : 'PAYSTACK_LIVE_SECRETKEY');
    }

    /**
     * @return string|null the required key prefix for a key field, null for any other field
     */
    public static function prefixFor(string $field): ?string
    {
        $prefixes = array(
            'PAYSTACK_TEST_PUBLICKEY' => 'pk_test_',
            'PAYSTACK_TEST_SECRETKEY' => 'sk_test_',
            'PAYSTACK_LIVE_PUBLICKEY' => 'pk_live_',
            'PAYSTACK_LIVE_SECRETKEY' => 'sk_live_',
        );

        return isset($prefixes[$field]) ? $prefixes[$field] : null;
    }

    /**
     * An empty value is valid: the merchant may leave the other mode's keys blank.
     */
    public static function fieldPrefixValid(string $field, string $value): bool
    {
        $prefix = self::prefixFor($field);
        $value = preg_replace('/\s+/', '', $value);

        return $prefix !== null && ($value === '' || strncmp($value, $prefix, strlen($prefix)) === 0);
    }

    /**
     * @return string|null 'keys_missing', 'key_mismatch' or null when the keys fit the mode
     */
    public static function keyProblem(bool $testMode, string $publicKey, string $secretKey): ?string
    {
        if ($publicKey === '' || $secretKey === '') {
            return 'keys_missing';
        }
        $mode = $testMode ? 'TEST' : 'LIVE';

        return self::fieldPrefixValid('PAYSTACK_' . $mode . '_PUBLICKEY', $publicKey)
            && self::fieldPrefixValid('PAYSTACK_' . $mode . '_SECRETKEY', $secretKey)
            ? null
            : 'key_mismatch';
    }

    /**
     * The halt is stored as "until|hash" so it only applies to the secret key that was rejected.
     */
    public static function haltValue(int $until, string $secretKey): string
    {
        return $until . '|' . self::keyHash($secretKey);
    }

    /**
     * @param string $stored PAYSTACK_HALT_UNTIL; anything that is not "until|hash" is not a halt
     */
    public static function isHalted(string $stored, string $secretKey, int $now): bool
    {
        $parts = explode('|', $stored, 2);

        return count($parts) === 2 && (int) $parts[0] > $now && hash_equals(self::keyHash($secretKey), $parts[1]);
    }

    public static function haltClearedBySave(bool $wasTestMode, string $wasSecretKey, bool $isTestMode, string $isSecretKey): bool
    {
        return $wasTestMode !== $isTestMode || $wasSecretKey !== $isSecretKey;
    }

    /**
     * @param mixed $orderState OrderState, or anything else when it could not be loaded
     */
    public static function paidStateUsable($orderState): bool
    {
        return is_object($orderState) && !empty($orderState->id) && empty($orderState->deleted) && (int) $orderState->logable === 1;
    }

    /**
     * @param int $minLevel PS_MIN_LOGGER_LEVEL_IN_DB; PrestaShop drops log rows below it, and the payment log rows are what the shop acts on
     */
    public static function logRowsDropped(int $minLevel): bool
    {
        return $minLevel > self::LOG_SEVERITY;
    }

    /**
     * @return string|null why Paystack must not be offered: keys_missing, key_mismatch or halted
     */
    public static function unavailableReason(): ?string
    {
        $problem = self::keyProblem(self::isTestMode(), self::publicKey(), self::secretKey());
        if ($problem !== null) {
            return $problem;
        }

        return self::isHalted((string) Configuration::get('PAYSTACK_HALT_UNTIL'), self::secretKey(), time()) ? 'halted' : null;
    }

    private static function keyHash(string $secretKey): string
    {
        return substr(hash('sha256', $secretKey), 0, 12);
    }

    private static function key(string $name): string
    {
        return preg_replace('/\s+/', '', (string) Configuration::get($name));
    }
}

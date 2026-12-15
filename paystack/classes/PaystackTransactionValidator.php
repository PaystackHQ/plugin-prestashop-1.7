<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaystackTransactionValidator
{
    const REASON_VERIFY_FAILED = 'verify_failed';
    const REASON_NOT_SUCCESS = 'not_success';
    const REASON_REFERENCE_MISMATCH = 'reference_mismatch';
    const REASON_CURRENCY_MISMATCH = 'currency_mismatch';
    const REASON_AMOUNT_MISMATCH = 'amount_mismatch';

    /**
     * @param mixed $response json_decode() result of the verify call, any type
     *
     * @return string|null null when acceptable, otherwise a REASON_* constant
     */
    public static function check($response, string $reference, string $currencyIso, int $expectedMinor): ?string
    {
        if (!is_object($response) || !isset($response->status) || $response->status !== true
            || !isset($response->data) || !is_object($response->data)) {
            return self::REASON_VERIFY_FAILED;
        }

        $data = $response->data;

        if (!isset($data->status) || $data->status !== 'success') {
            return self::REASON_NOT_SUCCESS;
        }

        if (!isset($data->reference) || !is_string($data->reference) || $data->reference !== $reference) {
            return self::REASON_REFERENCE_MISMATCH;
        }

        if (!isset($data->currency) || !is_string($data->currency)
            || strtoupper($data->currency) !== strtoupper($currencyIso)) {
            return self::REASON_CURRENCY_MISMATCH;
        }

        // requested_amount excludes fees passed on to the customer; amount includes them.
        $requested = (isset($data->requested_amount) && is_numeric($data->requested_amount))
            ? $data->requested_amount
            : (isset($data->amount) ? $data->amount : null);

        if ($expectedMinor <= 0 || !self::isIntegral($requested)
            || !isset($data->amount) || !self::isIntegral($data->amount)
            || (int) $requested !== $expectedMinor || (int) $data->amount < $expectedMinor) {
            return self::REASON_AMOUNT_MISMATCH;
        }

        return null;
    }

    /**
     * @param mixed $response json_decode() result of the verify call, any type
     */
    public static function isConfirmedPayment($response, string $reference): bool
    {
        return is_object($response)
            && isset($response->status) && $response->status === true
            && isset($response->data) && is_object($response->data)
            && isset($response->data->status) && $response->data->status === 'success'
            && isset($response->data->reference) && $response->data->reference === $reference;
    }

    /**
     * @param mixed $response json_decode() result of the verify call, any type
     */
    public static function paymentStatus($response): string
    {
        $known = array('success', 'failed', 'abandoned', 'reversed', 'pending', 'ongoing', 'processing', 'queued');
        if (is_object($response) && isset($response->data) && is_object($response->data)
            && isset($response->data->status) && is_string($response->data->status)
            && in_array($response->data->status, $known, true)) {
            return $response->data->status;
        }

        return 'unknown';
    }

    public static function toMinorUnits(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private static function isIntegral($value): bool
    {
        // Digit-only strings are capped so the (int) cast cannot saturate.
        return is_int($value) || (is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1);
    }
}

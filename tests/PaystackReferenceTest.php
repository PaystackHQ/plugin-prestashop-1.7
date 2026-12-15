<?php

use PHPUnit\Framework\TestCase;

class PaystackReferenceTest extends TestCase
{
    const KEY = 'test-cookie-key';

    public function testRoundTrip()
    {
        $ref = PaystackReference::build(12, 1700000000, self::KEY);

        $this->assertMatchesRegularExpression('/^order_12_1700000000_[0-9a-f]{16}$/', $ref);
        $this->assertSame(12, PaystackReference::parse($ref, self::KEY));
    }

    public function testKnownAnswer()
    {
        $this->assertSame('order_12_1700000000_8e95b4f3fa2c545c', PaystackReference::build(12, 1700000000, self::KEY));
    }

    public function testRoundTripReturnsTheSignedCartId()
    {
        foreach ([1, 7, 12, 99, 123456, 9999999999] as $idCart) {
            $ref = PaystackReference::build($idCart, 1700000000, self::KEY);

            $this->assertSame($idCart, PaystackReference::parse($ref, self::KEY));
        }
    }

    public function testTamperedSignatureIsRejected()
    {
        $ref = PaystackReference::build(12, 1700000000, self::KEY);
        $last = substr($ref, -1);
        $tampered = substr($ref, 0, -1) . ($last === '0' ? '1' : '0');

        $this->assertNull(PaystackReference::parse($tampered, self::KEY));
    }

    public function testWrongKeyIsRejected()
    {
        $ref = PaystackReference::build(12, 1700000000, self::KEY);

        $this->assertNull(PaystackReference::parse($ref, 'another-key'));
    }

    public function testSignatureOfAnotherCartIsRejected()
    {
        $other = PaystackReference::build(13, 1700000000, self::KEY);
        $sig = substr($other, strrpos($other, '_') + 1);

        $this->assertNull(PaystackReference::parse('order_12_1700000000_' . $sig, self::KEY));
    }

    public function testSignatureOfAnotherTimeIsRejected()
    {
        $other = PaystackReference::build(12, 1700000001, self::KEY);
        $sig = substr($other, strrpos($other, '_') + 1);

        $this->assertNull(PaystackReference::parse('order_12_1700000000_' . $sig, self::KEY));
    }

    public function testLeadingZerosAreRejected()
    {
        // Valid signature for the unpadded ints; the zero-padded forms fail the regex and the canonical rebuild.
        $cart = PaystackReference::build(12, 1700000000, self::KEY);
        $sig = substr($cart, strrpos($cart, '_') + 1);

        $this->assertNull(PaystackReference::parse('order_012_1700000000_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_12_01700000000_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_0_1700000000_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_12_0_' . $sig, self::KEY));
    }

    public function testTrailingNewlineIsRejected()
    {
        $ref = PaystackReference::build(12, 1700000000, self::KEY);

        $this->assertNull(PaystackReference::parse($ref . "\n", self::KEY));
        $this->assertNull(PaystackReference::parseLegacy('order_12_1700000000' . "\n"));
    }

    public function testUppercaseHexIsRejected()
    {
        $ref = PaystackReference::build(12, 1700000000, self::KEY);
        $upper = substr($ref, 0, strrpos($ref, '_') + 1) . strtoupper(substr($ref, strrpos($ref, '_') + 1));

        $this->assertNotSame($ref, $upper, 'signature has no letters, pick another time');
        $this->assertNull(PaystackReference::parse($upper, self::KEY));
    }

    /**
     * @dataProvider nonStrings
     */
    public function testNonStringsAreRejected($value)
    {
        $this->assertNull(PaystackReference::parse($value, self::KEY));
        $this->assertNull(PaystackReference::parseLegacy($value));
    }

    public function nonStrings()
    {
        return [
            'array' => [['order_12_1700000000_0123456789abcdef']],
            'null' => [null],
            'int' => [12],
            'bool' => [true],
            'float' => [1.5],
        ];
    }

    public function testOversizedDigitRunsAreRejectedWithoutWarnings()
    {
        $sig = '0123456789abcdef';
        $huge = str_repeat('9', 40);

        $this->assertNull(PaystackReference::parse('order_' . $huge . '_1700000000_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_12_' . $huge . '_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_99999999999_1700000000_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parse('order_12_999999999999_' . $sig, self::KEY));
        $this->assertNull(PaystackReference::parseLegacy('order_' . $huge . '_1700000000'));
        $this->assertNull(PaystackReference::parseLegacy('order_12_' . $huge));
    }

    public function testGarbageIsRejected()
    {
        foreach (['', 'order_', 'order_12', 'order_12_1700000000', 'x order_12_1700000000_0123456789abcdef',
                  'order_12_1700000000_0123456789abcde', 'order_12_1700000000_0123456789abcdef0'] as $value) {
            $this->assertNull(PaystackReference::parse($value, self::KEY), $value);
        }
    }

    public function testParseLegacyAcceptsUnsignedFormat()
    {
        $this->assertSame(12, PaystackReference::parseLegacy('order_12_1700000000'));
    }

    public function testParseLegacyRejectsSignedReferencesAndGarbage()
    {
        $this->assertNull(PaystackReference::parseLegacy(PaystackReference::build(12, 1700000000, self::KEY)));

        foreach (['', 'order_12', 'order_012_1700000000', 'order_12_01700000000', 'order_12_1700000000_',
                  'order_12_abc', 'xorder_12_1700000000', 'order_12_1700000000 '] as $value) {
            $this->assertNull(PaystackReference::parseLegacy($value), $value);
        }
    }

    public function testParseDoesNotAcceptLegacyFormat()
    {
        $this->assertNull(PaystackReference::parse('order_12_1700000000', self::KEY));
    }

    public function testCartForVerifiesAgainstTheShopCookieKey()
    {
        $ref = PaystackReference::build(12, 1700000000, _COOKIE_KEY_);

        $this->assertSame(12, PaystackReference::cartFor($ref));
        $this->assertNull(PaystackReference::cartFor(PaystackReference::build(12, 1700000000, 'another-key')));
        $this->assertNull(PaystackReference::cartFor(null));
        $this->assertNull(PaystackReference::cartFor(array($ref)));
    }

    public function testIssueSignsTheCartWithTheShopKeyAtTheCurrentTime()
    {
        $before = time();
        $ref = PaystackReference::issue(34);
        $after = time();

        $this->assertSame(34, PaystackReference::cartFor($ref));
        preg_match('/^order_34_([0-9]+)_[0-9a-f]{16}$/', $ref, $m);
        $this->assertNotEmpty($m, $ref);
        $this->assertGreaterThanOrEqual($before, (int) $m[1]);
        $this->assertLessThanOrEqual($after, (int) $m[1]);
        $this->assertSame($ref, PaystackReference::build(34, (int) $m[1], _COOKIE_KEY_));
    }

    public function testIssueCastsTheCartIdToAnInteger()
    {
        $this->assertSame(5, PaystackReference::cartFor(PaystackReference::issue('5')));
    }
}

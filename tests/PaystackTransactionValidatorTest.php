<?php

use PHPUnit\Framework\TestCase;

class PaystackTransactionValidatorTest extends TestCase
{
    const REF = 'order_12_1700000000_0123456789abcdef';

    private function response(array $dataOverrides = [], array $topOverrides = [])
    {
        $data = array_merge([
            'status' => 'success',
            'reference' => self::REF,
            'currency' => 'NGN',
            'amount' => 1890,
        ], $dataOverrides);
        $top = array_merge(['status' => true, 'data' => $data], $topOverrides);

        return json_decode(json_encode($top, JSON_PRESERVE_ZERO_FRACTION));
    }

    private function responseWithout($key)
    {
        $response = $this->response();
        unset($response->data->$key);

        return $response;
    }

    private function check($response, $currency = 'NGN', $expected = 1890)
    {
        return PaystackTransactionValidator::check($response, self::REF, $currency, $expected);
    }

    public function testSuccessIsAccepted()
    {
        $this->assertNull($this->check($this->response()));
    }

    public function testStatusFalseFailsVerification()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_VERIFY_FAILED,
            $this->check($this->response([], ['status' => false]))
        );
    }

    public function testTruthyNonTrueStatusFailsVerification()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_VERIFY_FAILED,
            $this->check($this->response([], ['status' => 'true']))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_VERIFY_FAILED,
            $this->check($this->response([], ['status' => 1]))
        );
    }

    public function testMissingTopLevelStatusFailsVerification()
    {
        $response = $this->response();
        unset($response->status);

        $this->assertSame(PaystackTransactionValidator::REASON_VERIFY_FAILED, $this->check($response));
    }

    public function testMissingDataFailsVerification()
    {
        $response = $this->response();
        unset($response->data);

        $this->assertSame(PaystackTransactionValidator::REASON_VERIFY_FAILED, $this->check($response));
    }

    public function testNonObjectDataFailsVerification()
    {
        foreach ([null, 'success', 5, [], [1, 2]] as $data) {
            $response = $this->response();
            $response->data = $data;

            $this->assertSame(PaystackTransactionValidator::REASON_VERIFY_FAILED, $this->check($response));
        }
    }

    /**
     * @dataProvider nonObjectResponses
     */
    public function testNonObjectResponsesFailVerification($response)
    {
        $this->assertSame(PaystackTransactionValidator::REASON_VERIFY_FAILED, $this->check($response));
    }

    public function nonObjectResponses()
    {
        return [
            'null' => [null],
            'false' => [false],
            'true' => [true],
            'string' => ['{"status":true}'],
            'int' => [1],
            'empty array' => [[]],
            'assoc array' => [['status' => true, 'data' => ['status' => 'success']]],
        ];
    }

    public function testNonSuccessTransactionStatuses()
    {
        foreach (['failed', 'abandoned', 'pending', 'ongoing', 'SUCCESS', '', null, true] as $status) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_NOT_SUCCESS,
                $this->check($this->response(['status' => $status])),
                var_export($status, true)
            );
        }
    }

    public function testMissingTransactionStatusIsNotSuccess()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_NOT_SUCCESS,
            $this->check($this->responseWithout('status'))
        );
    }

    public function testReferenceMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_REFERENCE_MISMATCH,
            $this->check($this->response(['reference' => 'order_13_1700000000_0123456789abcdef']))
        );
    }

    public function testReferenceComparisonIsStrictAndCaseSensitive()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_REFERENCE_MISMATCH,
            $this->check($this->response(['reference' => strtoupper(self::REF)]))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_REFERENCE_MISMATCH,
            $this->check($this->response(['reference' => self::REF . ' ']))
        );
    }

    public function testNonStringReferenceIsMismatch()
    {
        foreach ([null, 12, ['x'], true] as $reference) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_REFERENCE_MISMATCH,
                $this->check($this->response(['reference' => $reference]))
            );
        }
    }

    public function testMissingReferenceIsMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_REFERENCE_MISMATCH,
            $this->check($this->responseWithout('reference'))
        );
    }

    public function testCurrencyMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_CURRENCY_MISMATCH,
            $this->check($this->response(['currency' => 'NGN']), 'USD')
        );
    }

    public function testCurrencyComparisonIgnoresCase()
    {
        $this->assertNull($this->check($this->response(['currency' => 'ngn']), 'NGN'));
        $this->assertNull($this->check($this->response(['currency' => 'NGN']), 'ngn'));
    }

    public function testNonStringCurrencyIsMismatch()
    {
        foreach ([null, 566, ['NGN']] as $currency) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_CURRENCY_MISMATCH,
                $this->check($this->response(['currency' => $currency]))
            );
        }
    }

    public function testMissingCurrencyIsMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_CURRENCY_MISMATCH,
            $this->check($this->responseWithout('currency'))
        );
    }

    public function testAmountMismatchWithoutRequestedAmount()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => 1889]))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => 1891]))
        );
    }

    public function testMissingAmountIsMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->responseWithout('amount'))
        );
    }

    public function testNullAmountIsMismatch()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => null]))
        );
    }

    public function testRequestedAmountMatchingWithFeesOnTopIsAccepted()
    {
        $this->assertNull($this->check($this->response(['requested_amount' => 1890, 'amount' => 2000])));
    }

    public function testRequestedAmountMismatchFailsEvenWhenAmountMatches()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 100, 'amount' => 1890]))
        );
    }

    public function testRequestedAmountMismatchFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 1000, 'amount' => 2000]))
        );
    }

    public function testAmountBelowExpectedFailsEvenWhenRequestedMatches()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 1890, 'amount' => 1000]))
        );
    }

    public function testRequestedAmountEqualToAmountIsAccepted()
    {
        $this->assertNull($this->check($this->response(['requested_amount' => 1890, 'amount' => 1890])));
    }

    public function testNullRequestedAmountFallsBackToAmount()
    {
        $this->assertNull($this->check($this->response(['requested_amount' => null, 'amount' => 1890])));
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => null, 'amount' => 2000]))
        );
    }

    public function testNonNumericRequestedAmountFallsBackToAmount()
    {
        $this->assertNull($this->check($this->response(['requested_amount' => 'abc', 'amount' => 1890])));
    }

    public function testDigitStringAmountsAreAccepted()
    {
        $this->assertNull($this->check($this->response(['amount' => '1890'])));
        $this->assertNull($this->check($this->response(['requested_amount' => '1890', 'amount' => '2000'])));
    }

    public function testFloatAmountFails()
    {
        foreach ([1890.5, 1890.0, 1889.99] as $amount) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
                $this->check($this->response(['amount' => $amount])),
                var_export($amount, true)
            );
        }
    }

    public function testNonIntegralStringAmountFails()
    {
        foreach (['1890.5', '1890.0', '1e3', ' 1890', '-1890', '0x762', '', '99999999999999999999'] as $amount) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
                $this->check($this->response(['amount' => $amount])),
                var_export($amount, true)
            );
        }
    }

    public function testNonIntegralRequestedAmountFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 1890.5, 'amount' => 2000]))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => '1890.0', 'amount' => 2000]))
        );
    }

    public function testNonScalarAmountsFail()
    {
        foreach ([true, [1890], ['a' => 1890]] as $amount) {
            $this->assertSame(
                PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
                $this->check($this->response(['amount' => $amount]))
            );
        }
    }

    public function testRequestedAmountPlusFloatAmountFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 1890, 'amount' => 2000.5]))
        );
    }

    public function testRequestedAmountPlusOversizedDigitStringAmountFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => 1890, 'amount' => '99999999999999999999']))
        );
    }

    public function testTrailingNewlineAmountFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => "1890\n"]))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['requested_amount' => "1890\n", 'amount' => 2000]))
        );
    }

    public function testNonPositiveExpectedAmountFails()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => 0]), 'NGN', 0)
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => 0, 'requested_amount' => 0]), 'NGN', 0)
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_AMOUNT_MISMATCH,
            $this->check($this->response(['amount' => 0]), 'NGN', -5)
        );
    }

    public function testIsConfirmedPayment()
    {
        $this->assertTrue(PaystackTransactionValidator::isConfirmedPayment($this->response(), self::REF));
        // Amount and currency are deliberately not part of this check.
        $this->assertTrue(PaystackTransactionValidator::isConfirmedPayment(
            $this->response(['amount' => 1, 'currency' => 'USD']),
            self::REF
        ));
    }

    public function testIsConfirmedPaymentRejections()
    {
        $confirmed = function ($response) {
            return PaystackTransactionValidator::isConfirmedPayment($response, self::REF);
        };

        $this->assertFalse($confirmed($this->response([], ['status' => false])));
        $this->assertFalse($confirmed($this->response([], ['status' => 'true'])));
        $this->assertFalse($confirmed($this->response(['status' => 'failed'])));
        $this->assertFalse($confirmed($this->response(['status' => 'SUCCESS'])));
        $this->assertFalse($confirmed($this->response(['reference' => 'order_13_1700000000_0123456789abcdef'])));
        $this->assertFalse($confirmed($this->response(['reference' => 12])));
        $this->assertFalse($confirmed($this->responseWithout('reference')));
        $this->assertFalse($confirmed($this->responseWithout('status')));
        $this->assertFalse($confirmed(null));
        $this->assertFalse($confirmed(['status' => true]));
        $this->assertFalse($confirmed(json_decode('{"status":true,"data":"success"}')));
        $this->assertFalse($confirmed(json_decode('{}')));
    }

    /**
     * @dataProvider paymentStatuses
     */
    public function testPaymentStatus($status, $expected)
    {
        $this->assertSame($expected, PaystackTransactionValidator::paymentStatus($this->response(['status' => $status])));
    }

    public function paymentStatuses()
    {
        $cases = [];
        foreach (['success', 'failed', 'abandoned', 'reversed', 'pending', 'ongoing', 'processing', 'queued'] as $s) {
            $cases[$s] = [$s, $s];
        }

        return $cases + [
            'unlisted' => ['refunded', 'unknown'],
            'uppercase' => ['SUCCESS', 'unknown'],
            'empty' => ['', 'unknown'],
            'null' => [null, 'unknown'],
            'bool' => [true, 'unknown'],
            'array' => [['success'], 'unknown'],
        ];
    }

    public function testPaymentStatusOnMalformedResponses()
    {
        $this->assertSame('unknown', PaystackTransactionValidator::paymentStatus(null));
        $this->assertSame('unknown', PaystackTransactionValidator::paymentStatus(['data' => ['status' => 'success']]));
        $this->assertSame('unknown', PaystackTransactionValidator::paymentStatus(json_decode('{}')));
        $this->assertSame('unknown', PaystackTransactionValidator::paymentStatus(json_decode('{"data":"success"}')));
        $this->assertSame('unknown', PaystackTransactionValidator::paymentStatus($this->responseWithout('status')));
    }

    public function testChecksRunInDocumentedOrder()
    {
        $response = $this->response([
            'status' => 'failed',
            'reference' => 'other',
            'currency' => 'USD',
            'amount' => 1,
        ]);
        $this->assertSame(PaystackTransactionValidator::REASON_NOT_SUCCESS, $this->check($response));

        $response->data->status = 'success';
        $this->assertSame(PaystackTransactionValidator::REASON_REFERENCE_MISMATCH, $this->check($response));

        $response->data->reference = self::REF;
        $this->assertSame(PaystackTransactionValidator::REASON_CURRENCY_MISMATCH, $this->check($response));

        $response->data->currency = 'NGN';
        $this->assertSame(PaystackTransactionValidator::REASON_AMOUNT_MISMATCH, $this->check($response));
    }

    public function testEmptyDataObjectNeverWarns()
    {
        $this->assertSame(
            PaystackTransactionValidator::REASON_NOT_SUCCESS,
            $this->check(json_decode('{"status":true,"data":{}}'))
        );
        $this->assertSame(
            PaystackTransactionValidator::REASON_VERIFY_FAILED,
            $this->check(json_decode('{}'))
        );
    }

    /**
     * @dataProvider minorUnitCases
     */
    public function testToMinorUnits($amount, $expected)
    {
        $this->assertSame($expected, PaystackTransactionValidator::toMinorUnits($amount));
    }

    public function minorUnitCases()
    {
        return [
            '18.90' => [18.90, 1890],
            'float noise 0.1 + 0.2' => [0.1 + 0.2, 30],
            '19.99' => [19.99, 1999],
            '1234.5' => [1234.5, 123450],
            'zero' => [0.0, 0],
            'integer-valued XOF total' => [5000.0, 500000],
        ];
    }
}

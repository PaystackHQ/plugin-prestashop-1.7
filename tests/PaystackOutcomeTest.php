<?php

use PHPUnit\Framework\TestCase;

class PaystackOutcomeTest extends TestCase
{
    const REF = 'order_12_1700000000_0123456789abcdef';

    const PAID = 'requested_amount=1890,amount=1890,currency=NGN';

    private function body($status = true, array $data = array())
    {
        $top = array('status' => $status);
        if ($data !== null) {
            $top['data'] = array_merge(array('status' => 'success', 'reference' => self::REF), $data);
        }

        return json_decode(json_encode($top));
    }

    private function facts(array $overrides = array())
    {
        return array_merge(array(
            'cart' => 12,
            'ref_found' => false,
            'ref_order' => 0,
            'ref_customer' => 0,
            'viewer' => 7,
            'is_error' => false,
            'orders' => array(array('id' => 40, 'module' => 'ps_wirepayment', 'state' => 10, 'has_payment' => false)),
            'due_minor' => 1890,
            'payments' => array(),
            'iso' => 'NGN',
            'read_ok' => true,
        ), $overrides);
    }

    private function order($id = 40, $reference = 'REFA', $total = '18.900000', $module = 'paystack', $state = 2, $customer = 7)
    {
        return array('id_order' => $id, 'id_customer' => $customer, 'reference' => $reference, 'current_state' => $state, 'module' => $module, 'total_paid_tax_incl' => $total);
    }

    private function payment($id = 1, $reference = 'REFA', $txn = self::REF, $amount = '18.900000')
    {
        return array('id_order_payment' => $id, 'order_reference' => $reference, 'amount' => $amount, 'transaction_id' => $txn);
    }

    private function build(array $orders, array $payments, $viewer = 7, $readOk = true)
    {
        return PaystackOutcome::facts(12, self::REF, $viewer, 8, $orders, $payments, 'NGN', $readOk);
    }

    /**
     * @dataProvider verifyClassProvider
     */
    public function testVerifyClass($http, $response, $expected)
    {
        $this->assertSame($expected, PaystackOutcome::verifyClass($http, $response, self::REF));
    }

    public function verifyClassProvider()
    {
        $ok = $this->body();
        $other = json_decode('{"status":true,"data":{"status":"success","reference":"order_1_1_aaaaaaaaaaaaaaaa"}}');

        return array(
            'confirmed' => array(200, $ok, 'confirmed'),
            'success body on 500' => array(500, $ok, 'maybe'),
            'success body on 201' => array(201, $ok, 'maybe'),
            'success body on 404' => array(404, $ok, 'maybe'),
            'success body on 401' => array(401, $ok, 'maybe'),
            'wrong reference' => array(200, $other, 'maybe'),
            'not found 404' => array(404, json_decode('{"status":false,"message":"Transaction reference not found"}'), 'unpaid'),
            'bad request 400' => array(400, json_decode('{"status":false}'), 'unpaid'),
            '404 without json' => array(404, null, 'maybe'),
            '400 with status true' => array(400, json_decode('{"status":true}'), 'maybe'),
            'failed' => array(200, $this->body(true, array('status' => 'failed')), 'unpaid'),
            'abandoned' => array(200, $this->body(true, array('status' => 'abandoned')), 'unpaid'),
            'reversed' => array(200, $this->body(true, array('status' => 'reversed')), 'unpaid'),
            'failed on 500' => array(500, $this->body(true, array('status' => 'failed')), 'maybe'),
            'pending' => array(200, $this->body(true, array('status' => 'pending')), 'maybe'),
            'ongoing' => array(200, $this->body(true, array('status' => 'ongoing')), 'maybe'),
            'key rejected' => array(401, json_decode('{"status":false,"message":"Invalid key"}'), 'key_rejected'),
            '401 without json' => array(401, null, 'maybe'),
            '401 with status true' => array(401, json_decode('{"status":true}'), 'maybe'),
            '403' => array(403, json_decode('{"status":false}'), 'maybe'),
            '429' => array(429, json_decode('{"status":false}'), 'maybe'),
            '500' => array(500, null, 'maybe'),
            '503 with status false' => array(503, json_decode('{"status":false}'), 'maybe'),
            'transport error' => array(0, null, 'maybe'),
            '200 without json' => array(200, null, 'maybe'),
            '200 status false' => array(200, json_decode('{"status":false}'), 'maybe'),
            'string http code' => array('401', json_decode('{"status":false}'), 'key_rejected'),
        );
    }

    /**
     * @dataProvider lockResultProvider
     */
    public function testLockResult($raw, $expected)
    {
        $this->assertSame($expected, PaystackOutcome::lockResult($raw));
    }

    public function lockResultProvider()
    {
        return array(
            'int 1' => array(1, 'acquired'),
            'string 1' => array('1', 'acquired'),
            'int 0' => array(0, 'timeout'),
            'string 0' => array('0', 'timeout'),
            'null' => array(null, 'error'),
            'false' => array(false, 'error'),
            'empty string' => array('', 'error'),
            'true' => array(true, 'error'),
            'two' => array(2, 'error'),
            'text' => array('abc', 'error'),
            'float 1' => array(1.0, 'error'),
            'array' => array(array(), 'error'),
        );
    }

    public function testLegacyWindow()
    {
        $since = 1700000000;
        $week = 7 * 86400;

        $this->assertFalse(PaystackOutcome::legacyWindowOpen(0, $since));
        $this->assertFalse(PaystackOutcome::legacyWindowOpen(1, $since), 'the value install() stores keeps the window closed');
        $this->assertTrue(PaystackOutcome::legacyWindowOpen($since, $since));
        $this->assertTrue(PaystackOutcome::legacyWindowOpen($since, $since + $week));
        $this->assertFalse(PaystackOutcome::legacyWindowOpen($since, $since + $week + 1));
    }

    public function testNoOrderMismatchUsesTheMismatchTagAndNeutralMessage()
    {
        foreach (array('amount_mismatch', 'currency_mismatch') as $reason) {
            $o = PaystackOutcome::noOrder($reason, self::REF, 12, array('paid' => 'amount=1', 'due_minor' => 1890, 'iso' => 'NGN'));

            $this->assertSame('mismatch', $o['msg']);
            $this->assertSame('cart', $o['to']);
            $this->assertStringStartsWith('[PAYMENT_MISMATCH] ref=' . self::REF . ' cart=12 |', $o['logs'][0]['line']);
            $this->assertStringContainsString('reason=' . $reason, $o['logs'][0]['line']);
            $this->assertStringContainsString('due_minor=1890', $o['logs'][0]['line']);
            $this->assertStringContainsString('paid and due differ; the cart may have changed after payment (voucher expired or automatic discount applied): check cart 12 for an order paid with ' . self::REF . ' first; if none, create the order for the paid amount or refund ' . self::REF, $o['logs'][0]['line']);
            $this->assertStringNotContainsString('do not fulfil', $o['logs'][0]['line']);
        }
    }

    public function testNoOrderOtherReasonsUsePaidNoOrder()
    {
        foreach (array('legacy', 'order_creation_failed', 'session_cart_mismatch', 'cart_rule_invalid', 'verify_failed') as $reason) {
            $o = PaystackOutcome::noOrder($reason, self::REF, 12, array('paid' => 'amount=1'));

            $this->assertSame('paid_no_order', $o['msg']);
            $this->assertStringStartsWith('[PAID_NO_ORDER] ref=' . self::REF . ' cart=12 |', $o['logs'][0]['line']);
            $this->assertStringContainsString('reason=' . $reason, $o['logs'][0]['line']);
            $this->assertStringContainsString('check cart 12 for a later order before creating one or refunding', $o['logs'][0]['line']);
            $this->assertStringNotContainsString('amount=unchecked', $o['logs'][0]['line']);
            $this->assertSame(3, $o['logs'][0]['sev']);
        }
    }

    public function testNoOrderWhereTheAmountWasNeverComparedSaysSoAndDoesNotClaimTheMoneyArrived()
    {
        foreach (PaystackOutcome::UNCHECKED_REASONS as $reason) {
            $o = PaystackOutcome::noOrder($reason, self::REF, 12, array('paid' => 'amount=1'));
            $line = $o['logs'][0]['line'];

            $this->assertSame('maybe', $o['msg'], $reason);
            $this->assertSame('error', $o['level']);
            $this->assertSame('cart', $o['to']);
            $this->assertStringStartsWith('[PAID_NO_ORDER] ref=' . self::REF . ' cart=12 | reason=' . $reason . ' paid=amount=1 amount=unchecked', $line);
            if ($reason === 'cart_not_found') {
                $this->assertStringEndsWith('| cart 12 no longer exists: look ' . self::REF . ' up in Paystack, then refund it or create the order manually for the paid amount', $line);
            } else {
                $this->assertStringContainsString("compare paid with cart 12's total before creating an order", $line);
            }
            $this->assertSame('[PAID_NO_ORDER] ref=' . self::REF . ' cart=12 | reason=' . $reason . ' ', $o['logs'][0]['needle']);
        }
        $this->assertSame(array('lock_unavailable', 'rows_unreadable', 'internal_error', 'cart_not_found', 'request_ended'), PaystackOutcome::UNCHECKED_REASONS);
    }

    public function testARequestThatEndedDuringTheOrderStepIsUncheckedAndTellsTheCustomerNothingIsConfirmed()
    {
        $o = PaystackOutcome::afterFailure($this->facts(array('orders' => array())), self::REF, self::PAID, 'request_ended', 'request_ended');

        $this->assertSame('maybe', $o['msg']);
        $this->assertStringContainsString('reason=request_ended paid=' . self::PAID . ' amount=unchecked', $o['logs'][0]['line']);
    }

    public function testLegacyOutcomesDedupPerCartAndTagYetTheLineStillCarriesTheReference()
    {
        $other = 'order_12_1700000000_ffffffffffffffff';
        $make = array(
            'MAYBE_PAID' => function ($ref) {
                return PaystackOutcome::maybePaid($ref, 12, 503, 0, 'unknown', 'p', null, true);
            },
            'KEY_REJECTED' => function ($ref) {
                return PaystackOutcome::keyRejected($ref, 12, 401, true);
            },
            'PAID_NO_ORDER' => function ($ref) {
                return PaystackOutcome::noOrder('legacy', $ref, 12, array('paid' => 'p'), false, true);
            },
            'PAYMENT_MISMATCH' => function ($ref) {
                return PaystackOutcome::noOrder('amount_mismatch', $ref, 12, array('paid' => 'p'), false, true);
            },
        );

        foreach ($make as $tag => $build) {
            $o = $build(self::REF);
            $entry = $o['logs'][0];

            $this->assertStringStartsWith('[' . $tag . '] cart=12 |', $entry['needle'], $tag);
            $this->assertStringNotContainsString('ref=', $entry['needle'], $tag);
            $this->assertStringContainsString(' ref=' . self::REF . ' |', $entry['line'], $tag);
            $this->assertSame(0, strpos($entry['line'], $entry['needle']), $tag);
            $this->assertSame($entry['needle'], $build($other)['logs'][0]['needle'], $tag . ': another reference of the same cart must hit the same needle');
            $this->assertStringContainsString('ref=' . $other, $build($other)['logs'][0]['line']);
        }

        $this->assertSame('[PAID_NO_ORDER] cart=12 | reason=legacy ', $make['PAID_NO_ORDER'](self::REF)['logs'][0]['needle']);
    }

    public function testSignedOutcomesStayScopedToTheReference()
    {
        $this->assertSame('[MAYBE_PAID] ref=' . self::REF . ' cart=12 |', PaystackOutcome::maybePaid(self::REF, 12, 503, 0, 'unknown', 'p', null)['logs'][0]['needle']);
        $this->assertSame('[KEY_REJECTED] ref=' . self::REF . ' cart=12 |', PaystackOutcome::keyRejected(self::REF, 12, 401)['logs'][0]['needle']);
        $this->assertSame('[PAYMENT_MISMATCH] ref=' . self::REF . ' cart=12 |', PaystackOutcome::noOrder('amount_mismatch', self::REF, 12, array('paid' => 'p'))['logs'][0]['needle']);
        $this->assertSame('[PAID_NO_ORDER] cart=3 | reason=legacy ', PaystackOutcome::needle('PAID_NO_ORDER', 'R', 3, 'legacy', true));
        $this->assertSame('[TAG] cart=3 | a=1 ref=R | do it', PaystackOutcome::line('TAG', 'R', 3, array('a' => 1), 'do it', true));
    }

    public function testSeverityIsTheOneTheLogLevelWarningCompares()
    {
        $this->assertSame(PaystackConfig::LOG_SEVERITY, PaystackOutcome::SEVERITY);
    }

    public function testPlacedCartRefFoundOwnerGoesToConfirmation()
    {
        $o = PaystackOutcome::placedCart($this->facts(array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7, 'viewer' => 7)), self::REF, self::PAID);

        $this->assertSame('confirmation', $o['to']);
        $this->assertSame(40, $o['order']);
        $this->assertFalse($o['track']);
        $this->assertSame(array(), $o['logs']);
    }

    public function testPlacedCartRefFoundNotOwnerGetsNeutralNotice()
    {
        foreach (array(array('viewer' => 8), array('viewer' => 0, 'ref_customer' => 0)) as $override) {
            $o = PaystackOutcome::placedCart($this->facts($override + array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7)), self::REF, self::PAID);

            $this->assertSame('already', $o['msg']);
            $this->assertSame('home', $o['to']);
            $this->assertSame('info', $o['level']);
            $this->assertSame(array(), $o['logs']);
        }
    }

    public function testPlacedCartRefFoundInErrorStateAsksToCheck()
    {
        $o = PaystackOutcome::placedCart($this->facts(array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7, 'viewer' => 8, 'is_error' => true)), self::REF, self::PAID);
        $this->assertSame('info', $o['level']);

        $this->assertSame('already_check', $o['msg']);
        $this->assertSame(array(), $o['logs']);
    }

    public function testPaystackOrderWithoutPaymentIsPartialOrder()
    {
        $o = PaystackOutcome::placedCart($this->facts(array(
            'orders' => array(array('id' => 44, 'module' => 'paystack', 'state' => 2, 'has_payment' => false)),
        )), self::REF, self::PAID);

        $this->assertStringStartsWith('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 |', $o['logs'][0]['line']);
        $this->assertStringContainsString('reason=partial_order order=44 ', $o['logs'][0]['line']);
        $this->assertSame('placed_received', $o['msg']);
    }

    public function testOtherModuleOrderWithoutPaymentIsPaymentOnPlacedCart()
    {
        $o = PaystackOutcome::placedCart($this->facts(), self::REF, self::PAID);

        $this->assertStringStartsWith('[PAYMENT_ON_PLACED_CART] ref=' . self::REF . ' cart=12 |', $o['logs'][0]['line']);
        $this->assertStringContainsString('check before refunding or attaching', $o['logs'][0]['line']);
        $this->assertSame('placed_received', $o['msg']);
        $this->assertSame('home', $o['to']);
    }

    public function testSplitOrdersWithOnePaymentAreReportedOnce()
    {
        $o = PaystackOutcome::placedCart($this->facts(array(
            'orders' => array(
                array('id' => 40, 'module' => 'paystack', 'state' => 2, 'has_payment' => true),
                array('id' => 41, 'module' => 'paystack', 'state' => 2, 'has_payment' => true),
            ),
            'due_minor' => 3780,
            'payments' => array(array('amount' => '37.800000', 'txn' => 'order_9_1_abc')),
        )), self::REF, self::PAID);

        $line = $o['logs'][0]['line'];
        $this->assertStringStartsWith('[PAYMENT_ON_PLACED_CART]', $line);
        $this->assertStringContainsString('orders=40,41', $line);
        $this->assertStringContainsString('due_minor=3780', $line);
        $this->assertStringContainsString('payments=37.800000:order_9_1_abc ', $line);
        $this->assertSame(1, substr_count($line, '37.800000'));
    }

    public function testPaymentRowWithEmptyTransactionIdIsShownAsDash()
    {
        $o = PaystackOutcome::placedCart($this->facts(array(
            'payments' => array(array('amount' => '18.900000', 'txn' => '')),
        )), self::REF, self::PAID);

        $this->assertStringContainsString('payments=18.900000:- ', $o['logs'][0]['line']);
    }

    public function testPlacedCartTakesPrecedenceOverMismatchWording()
    {
        $o = PaystackOutcome::placedCart($this->facts(), self::REF, 'requested_amount=1,amount=1,currency=USD');

        $this->assertSame('placed_received', $o['msg']);
        $this->assertStringStartsWith('[PAYMENT_ON_PLACED_CART]', $o['logs'][0]['line']);
        $this->assertStringContainsString('paid=requested_amount=1,amount=1,currency=USD', $o['logs'][0]['line']);
        $this->assertStringNotContainsString('PAYMENT_MISMATCH', $o['logs'][0]['line']);
    }

    public function testMaybePaidCarriesPlacedFactsOnlyWhenTheCartHasOrders()
    {
        $without = PaystackOutcome::maybePaid(self::REF, 12, 503, 28, 'unknown', self::PAID, null);
        $with = PaystackOutcome::maybePaid(self::REF, 12, 503, 28, 'unknown', self::PAID, $this->facts());

        $this->assertSame('cart', $without['to']);
        $this->assertStringNotContainsString('orders=', $without['logs'][0]['line']);
        $this->assertSame('home', $with['to']);
        $this->assertStringContainsString('orders=40', $with['logs'][0]['line']);
        $this->assertStringStartsWith('[MAYBE_PAID] ref=' . self::REF . ' cart=12 | http=503 errno=28 status=unknown paid=' . self::PAID . ' |', $without['logs'][0]['line']);
        $this->assertSame('maybe', $with['msg']);
        $this->assertSame(1, substr_count($with['logs'][0]['line'], 'paid='));
        $this->assertStringContainsString('check cart 12 for an order', $with['logs'][0]['line']);
    }

    public function testCreatedFlagsUnderpaidAndErrorState()
    {
        $clean = PaystackOutcome::created(12, self::REF, array('order' => 40, 'is_error' => false, 'due_minor' => 1890, 'orders' => 1, 'read_ok' => true), 1890, 'p');
        $this->assertSame(array(), $clean['logs']);
        $this->assertSame('confirmation', $clean['to']);
        $this->assertSame(40, $clean['order']);
        $this->assertTrue($clean['track']);

        $under = PaystackOutcome::created(12, self::REF, array('order' => 40, 'is_error' => false, 'due_minor' => 2000, 'orders' => 1, 'read_ok' => true), 1890, 'p');
        $this->assertStringContainsString('reason=underpaid ', $under['logs'][0]['line']);
        $this->assertStringContainsString('due_minor=2000 expected_minor=1890', $under['logs'][0]['line']);

        $error = PaystackOutcome::created(12, self::REF, array('order' => 40, 'is_error' => true, 'due_minor' => 1890, 'orders' => 1, 'read_ok' => true), 1890, 'p');
        $this->assertStringContainsString('reason=error_state ', $error['logs'][0]['line']);

        $both = PaystackOutcome::created(12, self::REF, array('order' => 40, 'is_error' => true, 'due_minor' => 2000, 'orders' => 1, 'read_ok' => true), 1890, 'p');
        $this->assertStringContainsString('reason=underpaid,error_state ', $both['logs'][0]['line']);
        $this->assertCount(1, $both['logs']);
    }

    public function testAfterFailureClassification()
    {
        $found = PaystackOutcome::afterFailure($this->facts(array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7)), self::REF, self::PAID, 'created_despite_exception');
        $this->assertSame('confirmation', $found['to']);
        $this->assertSame(40, $found['order']);
        $this->assertTrue($found['track']);
        $this->assertStringContainsString('reason=created_despite_exception order=40 ', $found['logs'][0]['line']);
        $this->assertStringContainsString('paid=' . self::PAID, $found['logs'][0]['line']);

        $placed = PaystackOutcome::afterFailure($this->facts(), self::REF, self::PAID, 'x');
        $this->assertStringStartsWith('[PAYMENT_ON_PLACED_CART]', $placed['logs'][0]['line']);

        $none = PaystackOutcome::afterFailure($this->facts(array('orders' => array())), self::REF, self::PAID, 'x');
        $this->assertStringStartsWith('[PAID_NO_ORDER]', $none['logs'][0]['line']);
        $this->assertStringContainsString('reason=order_creation_failed', $none['logs'][0]['line']);

        $internal = PaystackOutcome::afterFailure($this->facts(array('orders' => array())), self::REF, self::PAID, 'internal_error', 'internal_error');
        $this->assertStringContainsString('reason=internal_error', $internal['logs'][0]['line']);
    }

    public function testAfterFailureNeverConfirmsAnotherCustomersOrder()
    {
        foreach (array(8, 0) as $viewer) {
            $o = PaystackOutcome::afterFailure($this->facts(array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7, 'viewer' => $viewer)), self::REF, self::PAID, 'created_despite_exception');

            $this->assertSame('home', $o['to']);
            $this->assertSame(0, $o['order']);
            $this->assertFalse($o['track']);
            $this->assertStringStartsWith('[ORDER_ANOMALY]', $o['logs'][0]['line']);
        }
    }

    public function testAfterFailureWithUnreadableRowsFailsClosed()
    {
        $o = PaystackOutcome::afterFailure($this->facts(array('orders' => array(), 'read_ok' => false)), self::REF, self::PAID, 'internal_error');

        $this->assertSame('maybe', $o['msg']);
        $this->assertStringContainsString('reason=rows_unreadable', $o['logs'][0]['line']);
        $this->assertStringContainsString('amount=unchecked', $o['logs'][0]['line']);
    }

    public function testAfterFailureWithUnreadableRowsIsOnlyUncheckedWhenTheAmountWasNotCompared()
    {
        $facts = $this->facts(array('orders' => array(), 'read_ok' => false));

        $unchecked = PaystackOutcome::afterFailure($facts, self::REF, self::PAID, 'request_ended');
        $this->assertStringContainsString('amount=unchecked', $unchecked['logs'][0]['line']);
        $this->assertSame('maybe', $unchecked['msg']);

        $checked = PaystackOutcome::afterFailure($facts, self::REF, self::PAID, 'created_despite_exception', 'order_creation_failed', true);
        $this->assertStringNotContainsString('amount=unchecked', $checked['logs'][0]['line']);
        $this->assertStringContainsString('reason=rows_unreadable', $checked['logs'][0]['line']);
        $this->assertSame('paid_no_order', $checked['msg']);
        $this->assertSame($unchecked['logs'][0]['needle'], $checked['logs'][0]['needle']);
    }

    public function testKeyRejectedAndPendingOrderTags()
    {
        $key = PaystackOutcome::keyRejected(self::REF, 12, 401);
        $this->assertStringStartsWith('[KEY_REJECTED] ref=' . self::REF . ' cart=12 | http=401', $key['logs'][0]['line']);

        $pending = PaystackOutcome::pendingOrder(self::REF, 12, 'amount=1');
        $this->assertStringStartsWith('[PAID_PENDING_ORDER] ref=' . self::REF . ' cart=12 |', $pending['logs'][0]['line']);
        $this->assertSame('processing', $pending['msg']);
    }

    public function testEveryLogLineStartsWithItsNeedle()
    {
        $facts = $this->facts();
        $outcomes = array(
            PaystackOutcome::placedCart($facts, self::REF, self::PAID),
            PaystackOutcome::placedCart($this->facts(array('orders' => array(array('id' => 1, 'module' => 'paystack', 'state' => 1, 'has_payment' => false)))), self::REF, self::PAID),
            PaystackOutcome::maybePaid(self::REF, 12, 0, 0, 'unknown', 'p', null),
            PaystackOutcome::noOrder('internal_error', self::REF, 12, array('paid' => 'p')),
            PaystackOutcome::afterFailure($this->facts(array('ref_found' => true, 'ref_order' => 40)), self::REF, 'p', 'request_ended'),
            PaystackOutcome::keyRejected(self::REF, 12, 401),
            PaystackOutcome::pendingOrder(self::REF, 12, 'p'),
            PaystackOutcome::noOrder('amount_mismatch', self::REF, 12, array('paid' => 'p')),
            PaystackOutcome::noOrder('legacy', self::REF, 12, array('paid' => 'p')),
            PaystackOutcome::created(12, self::REF, array('order' => 1, 'is_error' => true, 'due_minor' => 1, 'orders' => 1, 'read_ok' => true), 1, 'p'),
        );

        foreach ($outcomes as $o) {
            $this->assertNotEmpty($o['logs']);
            foreach ($o['logs'] as $entry) {
                $this->assertSame(0, strpos($entry['line'], $entry['needle']), $entry['line']);
                $this->assertSame(12, $entry['cart']);
            }
        }
    }

    public function testNeedleDoesNotMatchAnotherCartWithTheSamePrefix()
    {
        $this->assertSame('[PAID_NO_ORDER] ref=' . self::REF . ' cart=1 |', PaystackOutcome::needle('PAID_NO_ORDER', self::REF, 1));
        $this->assertFalse(strpos(PaystackOutcome::needle('PAID_NO_ORDER', self::REF, 12), PaystackOutcome::needle('PAID_NO_ORDER', self::REF, 1)));
    }

    public function testLineFormat()
    {
        $this->assertSame(
            '[TAG] ref=R cart=3 | a=1 b=x | do it',
            PaystackOutcome::line('TAG', 'R', 3, array('a' => 1, 'b' => 'x'), 'do it')
        );
    }

    public function testLineValuesCannotInjectMarkupOrSpaces()
    {
        $line = PaystackOutcome::line('TAG', 'R', 3, array('a' => '<b>x y{z}|'), 'act');

        $this->assertSame('[TAG] ref=R cart=3 | a=?b?x?y?z?? | act', $line);
    }

    public function testPaidSummary()
    {
        $this->assertSame(
            'requested_amount=1890,amount=1925,currency=NGN',
            PaystackOutcome::paidSummary(json_decode('{"data":{"requested_amount":1890,"amount":1925,"currency":"NGN"}}'))
        );
        $this->assertSame('requested_amount=n/a,amount=n/a,currency=n/a', PaystackOutcome::paidSummary(null));
        $this->assertSame('requested_amount=n/a,amount=n/a,currency=n/a', PaystackOutcome::paidSummary(json_decode('{"data":{"amount":{"x":1},"currency":null}}')));
    }

    public function testNoticeLevels()
    {
        $this->assertSame('error', PaystackOutcome::notice('not_confirmed')['level']);
        $this->assertSame('error', PaystackOutcome::notice('maybe')['level']);
        $this->assertSame('info', PaystackOutcome::notice('already', 'home')['level']);
    }

    public function testNeedlePinsTheReasonWithATrailingSpace()
    {
        $this->assertSame('[PAID_NO_ORDER] ref=R cart=3 | reason=legacy ', PaystackOutcome::needle('PAID_NO_ORDER', 'R', 3, 'legacy'));
        $this->assertSame('[PAID_NO_ORDER] ref=R cart=3 |', PaystackOutcome::needle('PAID_NO_ORDER', 'R', 3));

        $legacy = PaystackOutcome::noOrder('legacy', self::REF, 12, array('paid' => 'p'));
        $longer = PaystackOutcome::noOrder('legacy_x', self::REF, 12, array('paid' => 'p'));
        $this->assertFalse(strpos($longer['logs'][0]['line'], $legacy['logs'][0]['needle']), 'a longer reason must not match the shorter needle');
        $this->assertSame(0, strpos($legacy['logs'][0]['line'], $legacy['logs'][0]['needle']));
    }

    public function testNeedleOfAnomalyAndNoOrderCarriesTheReasonButMismatchDoesNot()
    {
        $anomaly = PaystackOutcome::anomaly(array('underpaid', 'error_state'), self::REF, 12, array(), 40);
        $this->assertSame('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 | reason=underpaid,error_state ', $anomaly['logs'][0]['needle']);

        $none = PaystackOutcome::noOrder('lock_unavailable', self::REF, 12, array('paid' => 'p'));
        $this->assertSame('[PAID_NO_ORDER] ref=' . self::REF . ' cart=12 | reason=lock_unavailable ', $none['logs'][0]['needle']);

        $mismatch = PaystackOutcome::noOrder('amount_mismatch', self::REF, 12, array('paid' => 'p'));
        $this->assertSame('[PAYMENT_MISMATCH] ref=' . self::REF . ' cart=12 |', $mismatch['logs'][0]['needle']);
    }

    public function testNoOrderShowsEveryFactItIsGiven()
    {
        $o = PaystackOutcome::noOrder('cart_rule_invalid', self::REF, 12, array('paid' => 'p', 'customer' => 7, 'due_minor' => 1790, 'iso' => 'NGN', 'minor_before' => 1890, 'minor_after' => 1790));

        $this->assertStringContainsString('| reason=cart_rule_invalid paid=p customer=7 due_minor=1790 iso=NGN minor_before=1890 minor_after=1790 |', $o['logs'][0]['line']);
    }

    public function testNoOrderWithoutFactsSaysPaidIsUnknown()
    {
        $o = PaystackOutcome::noOrder('x', self::REF, 12, array());

        $this->assertStringContainsString('paid=n/a', $o['logs'][0]['line']);
    }

    public function testFactsOfAnEmptyCart()
    {
        $facts = $this->build(array(), array());

        $this->assertSame(array(), $facts['orders']);
        $this->assertSame(0, $facts['due_minor']);
        $this->assertFalse($facts['ref_found']);
        $this->assertTrue($facts['read_ok']);
        $this->assertSame(12, $facts['cart']);
        $this->assertSame(7, $facts['viewer']);
        $this->assertFalse(PaystackOutcome::isPlaced($facts));
    }

    public function testFactsMarkTheOrderHoldingTheReference()
    {
        $facts = $this->build(array($this->order(40, 'REFA')), array($this->payment(1, 'REFA', self::REF)));

        $this->assertTrue($facts['ref_found']);
        $this->assertSame(40, $facts['ref_order']);
        $this->assertSame(7, $facts['ref_customer']);
        $this->assertFalse($facts['is_error']);
        $this->assertTrue($facts['orders'][0]['has_payment']);
        $this->assertSame(1890, $facts['due_minor']);
        $this->assertTrue(PaystackOutcome::isPlaced($facts));
    }

    public function testFactsForSplitOrdersSharingOnePaymentAreCountedOncePerOrderAndPaymentOnce()
    {
        $facts = $this->build(
            array($this->order(40, 'REFA', '18.900000'), $this->order(41, 'REFA', '10.100000')),
            array($this->payment(1, 'REFA', self::REF, '29.000000'))
        );

        $this->assertSame(2900, $facts['due_minor']);
        $this->assertCount(2, $facts['orders']);
        $this->assertCount(1, $facts['payments']);
        $this->assertTrue($facts['orders'][0]['has_payment']);
        $this->assertTrue($facts['orders'][1]['has_payment']);
        $this->assertSame(40, $facts['ref_order']);
    }

    public function testFactsDeduplicateRepeatedRows()
    {
        $facts = $this->build(
            array($this->order(40, 'REFA'), $this->order(40, 'REFA')),
            array($this->payment(1, 'REFA', self::REF), $this->payment(1, 'REFA', self::REF))
        );

        $this->assertCount(1, $facts['orders']);
        $this->assertCount(1, $facts['payments']);
        $this->assertSame(1890, $facts['due_minor']);
    }

    public function testFactsWithTheReferenceOnTheSecondOrderReference()
    {
        $facts = $this->build(
            array($this->order(40, 'REFA', '18.900000', 'ps_wirepayment'), $this->order(41, 'REFB', '18.900000', 'paystack', 2, 9)),
            array($this->payment(1, 'REFA', 'order_9_1_other'), $this->payment(2, 'REFB', self::REF))
        );

        $this->assertTrue($facts['ref_found']);
        $this->assertSame(41, $facts['ref_order']);
        $this->assertSame(9, $facts['ref_customer']);
        $this->assertSame(3780, $facts['due_minor']);
        $this->assertCount(2, $facts['payments']);
    }

    public function testFactsWithAnEmptyTransactionIdNeverMatchTheReference()
    {
        $facts = $this->build(array($this->order(40, 'REFA')), array($this->payment(1, 'REFA', '')));

        $this->assertFalse($facts['ref_found']);
        $this->assertTrue($facts['orders'][0]['has_payment']);
        $this->assertSame('', $facts['payments'][0]['txn']);
    }

    public function testFactsOfAnOrderWithoutAPaymentRow()
    {
        $facts = $this->build(array($this->order(40, 'REFA', '18.900000', 'paystack')), array());

        $this->assertFalse($facts['orders'][0]['has_payment']);
        $this->assertFalse($facts['ref_found']);
        $this->assertTrue(PaystackOutcome::isPlaced($facts));
    }

    public function testFactsFlagTheErrorStateOfTheReferenceOrderOnly()
    {
        $error = $this->build(array($this->order(40, 'REFA', '18.900000', 'paystack', 8)), array($this->payment(1, 'REFA', self::REF)));
        $this->assertTrue($error['is_error']);

        $other = $this->build(
            array($this->order(40, 'REFA', '18.900000', 'paystack', 2), $this->order(41, 'REFB', '18.900000', 'paystack', 8)),
            array($this->payment(1, 'REFA', self::REF), $this->payment(2, 'REFB', 'order_9_1_other'))
        );
        $this->assertFalse($other['is_error']);
    }

    public function testFactsCarryAFailedReadThrough()
    {
        $facts = $this->build(array(), array(), 7, false);

        $this->assertFalse($facts['read_ok']);
        $this->assertFalse(PaystackOutcome::isPlaced($facts));
    }

    public function testFactsRoundOrderTotalsToMinorUnits()
    {
        $facts = $this->build(array($this->order(40, 'REFA', '18.899999')), array());

        $this->assertSame(1890, $facts['due_minor']);
    }

    public function testMadeReportsErrorStateAndOrderCount()
    {
        $facts = $this->build(
            array($this->order(40, 'REFA', '18.900000', 'paystack', 2), $this->order(41, 'REFA', '10.000000', 'paystack', 8)),
            array($this->payment(1, 'REFA', self::REF))
        );

        $this->assertSame(array('order' => 41, 'is_error' => true, 'due_minor' => 2890, 'orders' => 2, 'read_ok' => true), PaystackOutcome::made($facts, 41));
        $this->assertFalse(PaystackOutcome::made($facts, 40)['is_error']);
    }

    public function testMadeFromUnreadableRowsSaysSoInsteadOfReportingAnEmptyCart()
    {
        $made = PaystackOutcome::made($this->build(array(), array(), 7, false), 41);

        $this->assertFalse($made['read_ok']);
        $this->assertSame(41, $made['order']);
        $this->assertFalse($made['is_error']);
    }

    public function testCreatedFromUnreadableRowsIsAnAnomalyWithoutComparingTheDueAmount()
    {
        $o = PaystackOutcome::created(12, self::REF, PaystackOutcome::made($this->build(array(), array(), 7, false), 41), 1890, 'p');

        $this->assertSame('confirmation', $o['to']);
        $this->assertSame(41, $o['order']);
        $this->assertTrue($o['track']);
        $this->assertCount(1, $o['logs']);
        $this->assertStringStartsWith('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 | reason=rows_unreadable order=41 ', $o['logs'][0]['line']);
        $this->assertStringNotContainsString('overpaid', $o['logs'][0]['line']);
        $this->assertStringNotContainsString('due_minor', $o['logs'][0]['line']);
        $this->assertSame('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 | reason=rows_unreadable ', $o['logs'][0]['needle']);
    }

    public function testCreatedWithoutAReadOkFlagFailsClosed()
    {
        $o = PaystackOutcome::created(12, self::REF, array('order' => 40, 'is_error' => false, 'due_minor' => 1890, 'orders' => 1), 1890, 'p');

        $this->assertStringContainsString('reason=rows_unreadable ', $o['logs'][0]['line']);
    }

    public function testUnderpaidToleranceIsOneMinorUnitPerOrder()
    {
        $two = array('order' => 41, 'is_error' => false, 'orders' => 2, 'read_ok' => true);

        $this->assertSame(array(), PaystackOutcome::created(12, self::REF, $two + array('due_minor' => 1892), 1890, 'p')['logs']);
        $over = PaystackOutcome::created(12, self::REF, $two + array('due_minor' => 1893), 1890, 'p');
        $this->assertStringContainsString('reason=underpaid ', $over['logs'][0]['line']);
        $this->assertStringContainsString('expected_minor=1890', $over['logs'][0]['line']);

        $one = array('order' => 40, 'is_error' => false, 'orders' => 1, 'read_ok' => true);
        $this->assertSame(array(), PaystackOutcome::created(12, self::REF, $one + array('due_minor' => 1891), 1890, 'p')['logs']);
        $this->assertNotEmpty(PaystackOutcome::created(12, self::REF, $one + array('due_minor' => 1892), 1890, 'p')['logs']);
    }

    public function testAnOrderTotalBelowWhatWasPaidIsOverpaidWithTheSameTolerance()
    {
        $one = array('order' => 40, 'is_error' => false, 'orders' => 1, 'read_ok' => true);
        $two = array('order' => 41, 'is_error' => false, 'orders' => 2, 'read_ok' => true);

        $this->assertSame(array(), PaystackOutcome::created(12, self::REF, $one + array('due_minor' => 1889), 1890, 'p')['logs']);
        $this->assertSame(array(), PaystackOutcome::created(12, self::REF, $two + array('due_minor' => 1888), 1890, 'p')['logs']);

        $over = PaystackOutcome::created(12, self::REF, $one + array('due_minor' => 1888), 1890, 'p');
        $this->assertCount(1, $over['logs']);
        $this->assertStringContainsString('reason=overpaid order=40 ', $over['logs'][0]['line']);
        $this->assertStringContainsString('due_minor=1888 expected_minor=1890', $over['logs'][0]['line']);
        $this->assertSame('confirmation', $over['to']);
        $this->assertStringContainsString('reason=overpaid,error_state ', PaystackOutcome::created(12, self::REF, array('is_error' => true) + $one + array('due_minor' => 1000), 1890, 'p')['logs'][0]['line']);
        $this->assertNotEmpty(PaystackOutcome::created(12, self::REF, $two + array('due_minor' => 1887), 1890, 'p')['logs']);
    }

    public function testNoticeLevelsOfTheReferenceVariant()
    {
        $this->assertSame('error', PaystackOutcome::notice('not_confirmed_ref', 'cart', self::REF)['level']);
        $this->assertSame(self::REF, PaystackOutcome::notice('not_confirmed_ref', 'cart', self::REF)['ref']);
        $this->assertSame('info', PaystackOutcome::notice('already_check', 'home', self::REF)['level']);
    }

    public function testAfterFailureNamesTheNoOrderReasonItIsGiven()
    {
        $o = PaystackOutcome::afterFailure($this->facts(array('orders' => array())), self::REF, self::PAID, 'request_ended', 'request_ended');

        $this->assertStringContainsString('reason=request_ended ', $o['logs'][0]['line']);
        $this->assertSame('maybe', $o['msg']);

        $o = PaystackOutcome::afterFailure($this->facts(array('orders' => array())), self::REF, self::PAID, 'request_ended', 'lock_gone', true);
        $this->assertStringContainsString('reason=lock_gone ', $o['logs'][0]['line']);
        $this->assertSame('paid_no_order', $o['msg']);
    }

    public function testPartialOrderIdIsAPaystackOrderWithoutAPaymentRow()
    {
        $this->assertSame(0, PaystackOutcome::partialOrderId($this->facts()));
        $this->assertSame(0, PaystackOutcome::partialOrderId($this->facts(array('orders' => array()))));
        $this->assertSame(0, PaystackOutcome::partialOrderId($this->facts(array('orders' => array(array('id' => 44, 'module' => 'paystack', 'state' => 2, 'has_payment' => true))))));
        $this->assertSame(45, PaystackOutcome::partialOrderId($this->facts(array('orders' => array(
            array('id' => 44, 'module' => 'paystack', 'state' => 2, 'has_payment' => true),
            array('id' => 45, 'module' => 'paystack', 'state' => 2, 'has_payment' => false),
        )))));
    }

    public function testOwnsPlacedNeedsTheReferenceOnAnOrderOfTheViewer()
    {
        $found = array('ref_found' => true, 'ref_order' => 40, 'ref_customer' => 7);

        $this->assertTrue(PaystackOutcome::ownsPlaced($this->facts($found + array('viewer' => 7))));
        $this->assertFalse(PaystackOutcome::ownsPlaced($this->facts($found + array('viewer' => 8))));
        $this->assertFalse(PaystackOutcome::ownsPlaced($this->facts($found + array('viewer' => 0))));
        $this->assertFalse(PaystackOutcome::ownsPlaced($this->facts(array('viewer' => 7, 'ref_customer' => 7))), 'an order without the reference is not the viewer\'s payment');
    }

    public function testPendingOrderCarriesTheCartsOrdersWhenGiven()
    {
        $without = PaystackOutcome::pendingOrder(self::REF, 12, self::PAID);
        $this->assertStringNotContainsString('orders=', $without['logs'][0]['line']);

        $with = PaystackOutcome::pendingOrder(self::REF, 12, self::PAID, $this->facts(array('orders' => array(array('id' => 44, 'module' => 'paystack', 'state' => 2, 'has_payment' => false)))));
        $line = $with['logs'][0]['line'];
        $this->assertStringStartsWith('[PAID_PENDING_ORDER] ref=' . self::REF . ' cart=12 | reason=cart_busy paid=' . self::PAID . ' orders=44 modules=paystack states=2 ', $line);
        $this->assertSame(1, substr_count($line, 'paid='));
        $this->assertSame('processing', $with['msg']);
        $this->assertSame(0, strpos($line, $with['logs'][0]['needle']));
    }

    private function fresh(array $overrides = array())
    {
        return array_merge(array(
            'loaded' => true,
            'iso' => 'NGN',
            'id_currency' => 1,
            'secure_key' => 'key123',
            'customer' => 7,
            'minor_before' => 1890,
            'minor_after' => 1890,
            'rules_before' => '',
            'rules_after' => '',
            'invalid_rule' => 0,
            'guards' => array('session_cart' => true, 'customer' => true, 'secure_key' => true, 'address' => true, 'currency' => true, 'state' => true),
        ), $overrides);
    }

    private function response($amount = 1890, $currency = 'NGN')
    {
        return $this->body(true, array('currency' => $currency, 'amount' => $amount));
    }

    private function guards($failing = null)
    {
        $guards = array('session_cart' => true, 'customer' => true, 'secure_key' => true, 'address' => true, 'currency' => true, 'state' => true);
        if ($failing !== null) {
            $guards[$failing] = false;
        }

        return $guards;
    }

    public function testPrecheckLetsACleanCartThrough()
    {
        $this->assertNull(PaystackOutcome::precheck($this->fresh(), $this->response(), self::REF));
    }

    public function testPrecheckOfACartThatCouldNotBeLoaded()
    {
        $refusal = PaystackOutcome::precheck($this->fresh(array('loaded' => false, 'minor_before' => 0, 'minor_after' => 0, 'iso' => '')), $this->response(), self::REF);

        $this->assertSame('cart_not_found', $refusal['reason']);
        $this->assertSame(array(), $refusal['facts']);
    }

    public function testPrecheckComparesThePaymentWithTheTotalBeforeTheRulesWereRevalidated()
    {
        $refusal = PaystackOutcome::precheck($this->fresh(array('minor_before' => 1890, 'minor_after' => 2000, 'rules_before' => '5', 'rules_after' => '')), $this->response(1890), self::REF);

        $this->assertSame('cart_rule_invalid', $refusal['reason'], 'a rule core withdrew is not a payment mismatch');
        $this->assertSame(array('customer' => 7, 'due_minor' => 1890, 'iso' => 'NGN', 'rules_before' => '5', 'rules_after' => '', 'minor_before' => 1890, 'minor_after' => 2000), $refusal['facts']);

        $refusal = PaystackOutcome::precheck($this->fresh(array('minor_before' => 2000, 'minor_after' => 1890)), $this->response(1890), self::REF);

        $this->assertSame('amount_mismatch', $refusal['reason'], 'the payment was never for the total the cart had before the rules changed');
        $this->assertSame(2000, $refusal['facts']['due_minor']);
    }

    public function testPrecheckRefusesAChangedRuleSetOrTotalEvenWhenThePaymentMatches()
    {
        foreach (array(
            array('rules_before' => '5', 'rules_after' => '5,6'),
            array('minor_after' => 1891),
            array('invalid_rule' => 9),
        ) as $override) {
            $refusal = PaystackOutcome::precheck($this->fresh($override), $this->response(), self::REF);

            $this->assertSame('cart_rule_invalid', $refusal['reason'], json_encode($override));
        }

        $refusal = PaystackOutcome::precheck($this->fresh(array('invalid_rule' => 9)), $this->response(), self::REF);
        $this->assertSame(9, $refusal['facts']['invalid_rule']);
        $this->assertSame(1890, $refusal['facts']['minor_before']);
    }

    public function testPrecheckLetsAMismatchBeatEveryOtherRefusal()
    {
        foreach (array('session_cart', 'customer', 'secure_key', 'address', 'currency', 'state') as $guard) {
            $refusal = PaystackOutcome::precheck($this->fresh(array('guards' => $this->guards($guard))), $this->response(1), self::REF);
            $this->assertSame('amount_mismatch', $refusal['reason'], $guard);
        }
        $refusal = PaystackOutcome::precheck($this->fresh(array('invalid_rule' => 9, 'rules_before' => '1', 'rules_after' => '')), $this->response(1), self::REF);
        $this->assertSame('amount_mismatch', $refusal['reason']);

        $refusal = PaystackOutcome::precheck($this->fresh(array('guards' => $this->guards('customer'))), $this->response(1890, 'USD'), self::REF);
        $this->assertSame('currency_mismatch', $refusal['reason']);
    }

    public function testPrecheckRefusesAGuardFailureBeforeARuleProblem()
    {
        $refusal = PaystackOutcome::precheck($this->fresh(array('invalid_rule' => 9, 'guards' => $this->guards('address'))), $this->response(), self::REF);

        $this->assertSame('address_missing', $refusal['reason'], 'rules are only revalidated for a cart every guard accepted');
        $this->assertArrayNotHasKey('invalid_rule', $refusal['facts']);

        $refusal = PaystackOutcome::precheck($this->fresh(array('invalid_rule' => 9)), $this->response(), self::REF);
        $this->assertSame('cart_rule_invalid', $refusal['reason']);
    }

    public function testPrecheckMismatchCarriesTheCartRulesAsTheyStandAfterCoreRanItsAutomaticRules()
    {
        $refusal = PaystackOutcome::precheck($this->fresh(array('minor_before' => 1790, 'minor_after' => 1790, 'rules_before' => '5,9', 'rules_after' => '5,9')), $this->response(1890), self::REF);
        $this->assertSame('amount_mismatch', $refusal['reason']);
        $this->assertSame(array('customer' => 7, 'due_minor' => 1790, 'iso' => 'NGN', 'rules' => '5,9'), $refusal['facts']);

        $refusal = PaystackOutcome::precheck($this->fresh(array('minor_before' => 1990, 'minor_after' => 1990)), $this->response(1890), self::REF);
        $this->assertSame('-', $refusal['facts']['rules'], 'no rule is shown as a dash');

        $refusal = PaystackOutcome::precheck($this->fresh(array('guards' => $this->guards('customer'))), $this->response(), self::REF);
        $this->assertArrayNotHasKey('rules', $refusal['facts']);

        $o = PaystackOutcome::noOrder('amount_mismatch', self::REF, 12, array('paid' => 'p') + PaystackOutcome::precheck($this->fresh(array('minor_before' => 1790, 'minor_after' => 1790, 'rules_before' => '5')), $this->response(1890), self::REF)['facts']);
        $this->assertStringContainsString('due_minor=1790 iso=NGN rules=5 |', $o['logs'][0]['line']);
    }

    public function testPrecheckGuardsInTheOrderTheyAreChecked()
    {
        $expected = array(
            'session_cart' => 'session_cart_mismatch',
            'customer' => 'customer_mismatch',
            'secure_key' => 'secure_key_mismatch',
            'address' => 'address_missing',
            'currency' => 'currency_not_allowed',
            'state' => 'order_state_invalid',
        );
        foreach ($expected as $guard => $reason) {
            $refusal = PaystackOutcome::precheck($this->fresh(array('guards' => $this->guards($guard))), $this->response(), self::REF);

            $this->assertSame($reason, $refusal['reason'], $guard);
            $this->assertSame(array('customer' => 7, 'due_minor' => 1890, 'iso' => 'NGN'), $refusal['facts']);
        }

        $all = array_fill_keys(array_keys($expected), false);
        $this->assertSame('session_cart_mismatch', PaystackOutcome::precheck($this->fresh(array('guards' => $all)), $this->response(), self::REF)['reason']);
        $this->assertSame('customer_mismatch', PaystackOutcome::precheck($this->fresh(array('guards' => array('session_cart' => true) + $all)), $this->response(), self::REF)['reason']);
    }

    public function testPrecheckPassesOnAnyOtherReasonTheValidatorGives()
    {
        $refusal = PaystackOutcome::precheck($this->fresh(), $this->body(true, array('status' => 'pending')), self::REF);

        $this->assertSame('not_success', $refusal['reason']);
        $this->assertSame('verify_failed', PaystackOutcome::precheck($this->fresh(), null, self::REF)['reason']);
        $this->assertSame('session_cart_mismatch', PaystackOutcome::precheck($this->fresh(array('guards' => $this->guards('session_cart'))), null, self::REF)['reason'], 'a guard is named before the validator\'s own reason');
    }

    public function testFactsCarryTheErrorStateIdForMade()
    {
        $this->assertSame(8, $this->build(array(), array())['error_state']);
    }

    public function testFactsTakeTheReferenceFromTheFirstPaymentRowThatHasIt()
    {
        $facts = $this->build(
            array($this->order(40, 'REFA'), $this->order(41, 'REFB', '18.900000', 'paystack', 2, 9)),
            array($this->payment(1, 'REFB', self::REF), $this->payment(2, 'REFA', self::REF))
        );

        $this->assertSame(41, $facts['ref_order']);
        $this->assertSame(9, $facts['ref_customer']);

        $reversed = $this->build(
            array($this->order(41, 'REFB', '18.900000', 'paystack', 2, 9), $this->order(40, 'REFA')),
            array($this->payment(2, 'REFA', self::REF), $this->payment(1, 'REFB', self::REF))
        );
        $this->assertSame(40, $reversed['ref_order'], 'the payment row order decides, not the order row order');
        $this->assertSame(7, $reversed['ref_customer']);
    }

    public function testLineValuesAreCutAt200Characters()
    {
        $line = PaystackOutcome::line('TAG', 'R', 3, array('a' => str_repeat('x', 250), 'b' => str_repeat('y', 200), 'c' => str_repeat('z', 199)), 'act');

        $this->assertSame('[TAG] ref=R cart=3 | a=' . str_repeat('x', 200) . ' b=' . str_repeat('y', 200) . ' c=' . str_repeat('z', 199) . ' | act', $line);
        $this->assertStringStartsWith('[TAG] ref=' . str_repeat('r', 200) . ' cart=3 |', PaystackOutcome::needle('TAG', str_repeat('r', 300), 3));
    }

    public function testLineWithoutFactsIsTheNeedleAndTheAction()
    {
        $this->assertSame('[TAG] ref=R cart=3 | do it', PaystackOutcome::line('TAG', 'R', 3, array(), 'do it'));
        $this->assertSame(0, strpos(PaystackOutcome::line('TAG', 'R', 3, array(), 'do it'), PaystackOutcome::needle('TAG', 'R', 3)));
    }
}

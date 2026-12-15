<?php

use PHPUnit\Framework\TestCase;

class FakePaystackPorts implements PaystackPorts
{
    const ERROR_STATE = 8;

    public $calls = array();
    public $snapshots = array();
    public $recorded = array();
    public $locked = false;
    public $armed = false;

    public $signed = 12;
    public $legacy = null;
    public $sessionCartId = 12;
    public $session = array('iso' => 'NGN', 'minor' => 1890);
    public $windowOpen = true;
    // The cart's rows when the request started; core drops the session cart whenever they hold an order.
    public $rows = null;
    public $rowsAfterVerify = null;
    public $rowsAfterLockAttempt = null;
    public $rowsAfterLock = null;
    public $rowsAfterFresh = null;
    public $rowsAfterCreate = null;
    public $rowsThrows = null;
    public $verifyResult;
    public $lockResult = '1';
    public $fresh = array(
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
    );
    public $freshThrows = false;
    public $orderId = 40;
    public $createThrows = false;

    public function __construct()
    {
        $this->verifyResult = array('http' => 200, 'errno' => 0, 'response' => self::success());
        $this->rows = self::noOrders();
    }

    public static function success($overrides = array())
    {
        $data = array_merge(array(
            'status' => 'success',
            'reference' => PaystackFlowTest::REF,
            'currency' => 'NGN',
            'amount' => 1890,
        ), $overrides);

        return json_decode(json_encode(array('status' => true, 'data' => $data)));
    }

    public static function build(array $orders, array $payments, $readOk = true, $viewer = 7)
    {
        return PaystackOutcome::facts(12, PaystackFlowTest::REF, $viewer, self::ERROR_STATE, $orders, $payments, $orders ? 'NGN' : '', $readOk);
    }

    public static function orderRow($id = 40, $module = 'ps_wirepayment', $state = 10, $reference = 'ABCDEFGHI', $total = '18.900000')
    {
        return array('id_order' => $id, 'id_customer' => 7, 'reference' => $reference, 'current_state' => $state, 'module' => $module, 'total_paid_tax_incl' => $total);
    }

    public static function paymentRow($id = 1, $reference = 'ABCDEFGHI', $txn = 'order_9_1_other')
    {
        return array('id_order_payment' => $id, 'order_reference' => $reference, 'amount' => '18.900000', 'transaction_id' => $txn);
    }

    public static function noOrders()
    {
        return self::build(array(), array());
    }

    public static function unreadable()
    {
        return self::build(array(), array(), false);
    }

    // An order of another module, with no payment row for this reference.
    public static function withOrder($module = 'ps_wirepayment', $hasPayment = false)
    {
        return self::build(array(self::orderRow(40, $module)), $hasPayment ? array(self::paymentRow()) : array());
    }

    // The reference is on a payment row of order 40, owned by customer 7.
    public static function placedByRef($viewer = 7, $state = 10)
    {
        return self::build(array(self::orderRow(40, 'paystack', $state)), array(self::paymentRow(1, 'ABCDEFGHI', PaystackFlowTest::REF)), true, $viewer);
    }

    // What the order step leaves behind: a paystack order that carries the reference on its payment row.
    public static function created($state = 10, $total = '18.900000')
    {
        return self::build(array(self::orderRow(40, 'paystack', $state, 'ABCDEFGHI', $total)), array(self::paymentRow(1, 'ABCDEFGHI', PaystackFlowTest::REF)));
    }

    public function failGuard($guard)
    {
        $this->fresh['guards'][$guard] = false;
    }

    public function freshMinor($minor)
    {
        $this->fresh['minor_before'] = $minor;
        $this->fresh['minor_after'] = $minor;
    }

    public function names()
    {
        return array_map(function ($call) {
            return $call[0];
        }, $this->calls);
    }

    public function count($name)
    {
        return count(array_keys($this->names(), $name, true));
    }

    public function indexOf($name)
    {
        $index = array_search($name, $this->names(), true);

        return $index === false ? -1 : $index;
    }

    private function record($name, $args = array())
    {
        $this->calls[] = array_merge(array($name), $args);
        $this->snapshots[] = array($name, $this->locked, $this->armed);
    }

    // The lock and arm state each call of this name saw.
    public function statesAt($name)
    {
        $states = array();
        foreach ($this->snapshots as $snap) {
            if ($snap[0] === $name) {
                $states[] = array('locked' => $snap[1], 'armed' => $snap[2]);
            }
        }

        return $states;
    }

    public function signedCart($ref)
    {
        $this->record('signedCart');

        return $this->signed;
    }

    public function legacyCart($ref)
    {
        $this->record('legacyCart');

        return $this->legacy;
    }

    // sessionCartId() without recording a call. Core drops the session cart only when the session's own cart has orders.
    public function sessionCartIdOf()
    {
        return $this->sessionCartId === $this->rows['cart'] && $this->rows['orders'] ? 0 : $this->sessionCartId;
    }

    public function sessionCartId()
    {
        $this->record('sessionCartId');

        return $this->sessionCartIdOf();
    }

    public function sessionCart()
    {
        $this->record('sessionCart');

        return $this->session;
    }

    public function legacyWindowOpen()
    {
        $this->record('legacyWindowOpen');

        return $this->windowOpen;
    }

    public function rowsFor($cart, $ref)
    {
        $this->record('rowsFor');
        if ($this->rowsThrows !== null && call_user_func($this->rowsThrows, $this)) {
            throw new RuntimeException('db gone');
        }
        // The latest stage that has rows of its own wins.
        if ($this->count('createOrder') > 0) {
            if ($this->rowsAfterCreate !== null) {
                return $this->rowsAfterCreate;
            }
            if (!$this->createThrows) {
                return self::created();
            }
        }
        if ($this->count('freshCart') > 0 && $this->rowsAfterFresh !== null) {
            return $this->rowsAfterFresh;
        }
        if ($this->locked && $this->rowsAfterLock !== null) {
            return $this->rowsAfterLock;
        }
        if ($this->count('lock') > 0 && $this->rowsAfterLockAttempt !== null) {
            return $this->rowsAfterLockAttempt;
        }
        if ($this->count('verify') > 0 && $this->rowsAfterVerify !== null) {
            return $this->rowsAfterVerify;
        }

        return $this->rows;
    }

    public function verify($ref)
    {
        $this->record('verify');

        return $this->verifyResult;
    }

    public function halt($seconds)
    {
        $this->record('halt', array($seconds));
    }

    public function lock($cart, $waitSeconds)
    {
        $this->record('lock', array($cart, $waitSeconds));
        $this->locked = PaystackOutcome::lockResult($this->lockResult) === 'acquired';

        return $this->lockResult;
    }

    public function unlock()
    {
        $this->record('unlock');
        $this->locked = false;
    }

    public function armShutdown($cart, $ref, $paid)
    {
        $this->record('armShutdown', array($cart, $ref, $paid));
        $this->armed = true;
    }

    public function disarmShutdown()
    {
        $this->record('disarmShutdown');
        $this->armed = false;
    }

    public function freshCart($cart)
    {
        $this->record('freshCart', array($this->locked));
        if ($this->freshThrows) {
            throw new RuntimeException('cart load failed');
        }

        $fresh = $this->fresh;
        if (isset($fresh['guards']['session_cart'])) {
            $fresh['guards']['session_cart'] = $fresh['guards']['session_cart'] && $this->sessionCartIdOf() === (int) $cart;
        }

        return $fresh;
    }

    public function createOrder($cart, $ref, $minor, $idCurrency, $secureKey)
    {
        $this->record('createOrder', array($this->locked, $this->count('freshCart') > 0, $minor, $idCurrency, $secureKey, $this->armed));
        if ($this->createThrows) {
            throw new RuntimeException('boom');
        }

        return $this->orderId;
    }

    public function log($line, $severity, $needle, $cart)
    {
        $this->record('log', array($line, $severity, $needle, $cart));
    }

    public function respond($outcome)
    {
        $this->record('respond');
        $this->recorded[] = $outcome;
    }

    public function logLines()
    {
        $lines = array();
        foreach ($this->calls as $call) {
            if ($call[0] === 'log') {
                $lines[] = $call[1];
            }
        }

        return $lines;
    }

    public function logNeedles()
    {
        $needles = array();
        foreach ($this->calls as $call) {
            if ($call[0] === 'log') {
                $needles[] = $call[3];
            }
        }

        return $needles;
    }
}

class PaystackFlowTest extends TestCase
{
    const REF = 'order_12_1700000000_0123456789abcdef';
    const PAID = 'paid=requested_amount=n/a,amount=1890,currency=NGN';

    private function go(FakePaystackPorts $p, $ref = self::REF)
    {
        PaystackFlow::run($ref, $p);

        return $p;
    }

    private function legacyPorts()
    {
        $p = new FakePaystackPorts();
        $p->signed = null;
        $p->legacy = 12;

        return $p;
    }

    private function assertSingleRespond(FakePaystackPorts $p)
    {
        $this->assertSame(1, $p->count('respond'));
        $this->assertSame('respond', end($p->calls)[0], 'respond must be the last call');
    }

    // A legacy reference's line is keyed by cart only (so is its needle), and carries the reference among the facts.
    private function assertTag(FakePaystackPorts $p, $tag, $reason = null, $legacy = false)
    {
        $lines = $p->logLines();
        $this->assertCount(1, $lines, implode("\n", $lines));
        if ($legacy) {
            $this->assertStringStartsWith('[' . $tag . '] cart=12 |', $lines[0]);
            $this->assertStringContainsString(' ref=' . self::REF . ' |', $lines[0]);
            $this->assertStringNotContainsString('ref=', $p->logNeedles()[0]);
        } else {
            $this->assertStringStartsWith('[' . $tag . '] ref=' . self::REF . ' cart=12 |', $lines[0]);
        }
        if ($reason !== null) {
            $this->assertStringContainsString('reason=' . $reason, $lines[0]);
        }
        $this->assertSame(0, strpos($lines[0], $p->logNeedles()[0]), 'the line must contain the needle handed to log()');
    }

    private function assertAnsweredDisarmedAndUnlocked(FakePaystackPorts $p)
    {
        foreach ($p->statesAt('respond') as $state) {
            $this->assertFalse($state['armed'], 'respond must run disarmed');
            $this->assertFalse($state['locked'], 'respond must run unlocked');
        }
        foreach ($p->statesAt('log') as $state) {
            $this->assertFalse($state['locked'], 'a log row must never be written while the lock is held');
        }
    }

    public function testHappyPathSequence()
    {
        $p = $this->go(new FakePaystackPorts());

        $this->assertSame(
            array('signedCart', 'rowsFor', 'verify', 'lock', 'armShutdown', 'rowsFor', 'freshCart', 'createOrder', 'rowsFor', 'disarmShutdown', 'unlock', 'respond'),
            $p->names()
        );
        $this->assertSame(array(12, PaystackFlow::LOCK_WAIT_SECONDS), array_slice($p->calls[3], 1));
        $this->assertSame(array(12, self::REF, 'requested_amount=n/a,amount=1890,currency=NGN'), array_slice($p->calls[4], 1));
        $this->assertSame(15, PaystackFlow::LOCK_WAIT_SECONDS);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertTrue($p->recorded[0]['track']);
    }

    public function testCreateOrderRunsOnlyWhileLockedAndArmedAndAfterFreshCart()
    {
        $p = $this->go(new FakePaystackPorts());

        $create = $p->calls[$p->indexOf('createOrder')];
        $this->assertTrue($create[1], 'createOrder must run while the lock is held');
        $this->assertTrue($create[2], 'createOrder must follow freshCart');
        $this->assertTrue($create[6], 'createOrder must run while the shutdown handler is armed');
        $this->assertTrue($p->calls[$p->indexOf('freshCart')][1], 'freshCart must run while the lock is held');
        $this->assertLessThan($p->indexOf('createOrder'), $p->indexOf('lock'));
        $this->assertLessThan($p->indexOf('lock') + 2, $p->indexOf('armShutdown'));
        $this->assertGreaterThan($p->indexOf('lock'), $p->indexOf('armShutdown'));
    }

    public function testCreateOrderGetsTheFreshCartTotalCurrencyAndKeyNotTheVerifyAmount()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 200, 'errno' => 0, 'response' => FakePaystackPorts::success(array('requested_amount' => 1890, 'amount' => 1925)));
        $p->fresh['id_currency'] = 3;
        $p->fresh['secure_key'] = 'abc';
        $this->go($p);

        $create = $p->calls[$p->indexOf('createOrder')];
        $this->assertSame(1890, $create[3]);
        $this->assertSame(3, $create[4]);
        $this->assertSame('abc', $create[5]);
    }

    public function testFreshCartTotalIsWhatGetsChargedAndChecked()
    {
        $p = new FakePaystackPorts();
        $p->freshMinor(2000);
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAYMENT_MISMATCH', 'amount_mismatch');
        $this->assertStringContainsString('due_minor=2000', $p->logLines()[0]);
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringContainsString('customer=7', $p->logLines()[0]);
    }

    public function testNonSignedGarbageNeverTouchesTheDatabaseOrPaystack()
    {
        $p = new FakePaystackPorts();
        $p->signed = null;
        $this->go($p, array('x'));

        $this->assertSame(array('signedCart', 'legacyCart', 'disarmShutdown', 'unlock', 'respond'), $p->names());
        $this->assertSame('not_confirmed', $p->recorded[0]['msg']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testPlacedReferenceIsAnsweredBeforeAnyVerifyOrLock()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::placedByRef();
        $this->go($p);

        $this->assertSame(array('signedCart', 'rowsFor', 'disarmShutdown', 'unlock', 'respond'), $p->names());
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testPlacedReferenceForAnotherViewerGetsNoticeAndNoLog()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::placedByRef(99);
        $this->go($p);

        $this->assertSame('already', $p->recorded[0]['msg']);
        $this->assertSame('info', $p->recorded[0]['level']);
        $this->assertSame(0, $p->count('verify'));
        $this->assertSame(0, $p->count('lock'));
        $this->assertSame(array(), $p->logLines());
    }

    public function testPlacedReferenceInErrorStateForAnotherViewerAsksToContactTheShop()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::placedByRef(99, FakePaystackPorts::ERROR_STATE);
        $this->go($p);

        $this->assertSame('already_check', $p->recorded[0]['msg']);
        $this->assertSame('info', $p->recorded[0]['level']);
        $this->assertSame('home', $p->recorded[0]['to']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testAnOrderForThisCartWithoutTheReferenceDoesNotStopTheFlowBeforeVerify()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(1, $p->count('verify'));
    }

    public function testAnUnreadablePlacementCheckFallsThroughToVerify()
    {
        $p = new FakePaystackPorts();
        $p->rowsThrows = function ($p) {
            return !$p->locked;
        };
        $this->go($p);

        $this->assertSame(1, $p->count('verify'));
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSingleRespond($p);
    }

    public function testUnpaidTakesNoLockAndWritesNoLog()
    {
        foreach (array(
            array('http' => 404, 'errno' => 0, 'response' => json_decode('{"status":false}')),
            array('http' => 200, 'errno' => 0, 'response' => FakePaystackPorts::success(array('status' => 'abandoned'))),
        ) as $verify) {
            $p = new FakePaystackPorts();
            $p->verifyResult = $verify;
            $this->go($p);

            $this->assertSame(array('signedCart', 'rowsFor', 'verify', 'disarmShutdown', 'unlock', 'respond'), $p->names());
            $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
            $this->assertSame(self::REF, $p->recorded[0]['ref']);
            $this->assertSame(array(), $p->logLines());
        }
    }

    public function testKeyRejectedHaltsAndLogsWithoutALock()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));
        $this->go($p);

        $this->assertSame(array('halt', 600), $p->calls[$p->indexOf('halt')]);
        $this->assertSame(0, $p->count('lock'));
        $this->assertTag($p, 'KEY_REJECTED');
        $this->assertSingleRespond($p);
    }

    public function testMaybeLogsWithoutALockAndAddsFactsOnlyWhenOrdersExist()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $this->go($p);

        $this->assertSame(0, $p->count('lock'));
        $this->assertTag($p, 'MAYBE_PAID');
        $this->assertStringContainsString('http=503 errno=0 status=unknown paid=', $p->logLines()[0]);
        $this->assertStringNotContainsString('orders=', $p->logLines()[0]);
        $this->assertSame('cart', $p->recorded[0]['to']);

        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 0, 'errno' => 28, 'response' => null);
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(0, $p->count('lock'));
        $this->assertStringContainsString('errno=28', $p->logLines()[0]);
        $this->assertStringContainsString('orders=40', $p->logLines()[0]);
        $this->assertSame('home', $p->recorded[0]['to']);
    }

    public function testMaybeForAnotherCartThanTheSessionWritesNoLogAndReadsNoRows()
    {
        foreach (array(5, 0) as $sessionCart) {
            $p = new FakePaystackPorts();
            $p->sessionCartId = $sessionCart;
            $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
            $this->go($p);

            $this->assertSame(array(), $p->logLines());
            $this->assertSame(1, $p->count('rowsFor'), 'only the placement check reads rows');
            $this->assertSame('maybe', $p->recorded[0]['msg']);
            $this->assertSame(self::REF, $p->recorded[0]['ref']);
            $this->assertSingleRespond($p);
        }
    }

    public function testMaybeStillAnswersWhenTheRowsCannotBeRead()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $p->rowsThrows = function ($p) {
            return $p->count('verify') > 0;
        };
        $this->go($p);

        $this->assertTag($p, 'MAYBE_PAID');
        $this->assertStringNotContainsString('orders=', $p->logLines()[0]);
        $this->assertSingleRespond($p);
    }

    public function testNoLockUnlessConfirmed()
    {
        $verifies = array(
            array('http' => 404, 'errno' => 0, 'response' => json_decode('{"status":false}')),
            array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}')),
            array('http' => 500, 'errno' => 0, 'response' => FakePaystackPorts::success()),
            array('http' => 200, 'errno' => 0, 'response' => FakePaystackPorts::success(array('status' => 'pending'))),
            array('http' => 0, 'errno' => 6, 'response' => null),
        );
        foreach ($verifies as $verify) {
            $p = new FakePaystackPorts();
            $p->verifyResult = $verify;
            $this->go($p);

            $this->assertSame(0, $p->count('lock'), json_encode($verify));
            $this->assertSame(0, $p->count('createOrder'));
        }
    }

    public function testLockTimeoutRereadsRowsAndReportsPendingOrder()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $this->go($p);

        $this->assertSame(2, $p->count('rowsFor'));
        $this->assertSame(0, $p->count('armShutdown'));
        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_PENDING_ORDER');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertSame('processing', $p->recorded[0]['msg']);
    }

    public function testLockTimeoutAfterTheOtherRequestPlacedTheOrderIsPlaced()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = 0;
        $p->rowsAfterLockAttempt = FakePaystackPorts::placedByRef();
        $this->go($p);

        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(array(), $p->logLines());

        $p = new FakePaystackPorts();
        $p->lockResult = 0;
        $p->rowsAfterLockAttempt = FakePaystackPorts::withOrder('ps_wirepayment', false);
        $this->go($p);
        $this->assertTag($p, 'PAYMENT_ON_PLACED_CART');
    }

    public function testLockTimeoutWithAPaystackOrderThatHasNoPaymentRowYetIsPendingNotPartial()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsAfterLockAttempt = FakePaystackPorts::withOrder('paystack', false);
        $this->go($p);

        $this->assertTag($p, 'PAID_PENDING_ORDER');
        $this->assertStringContainsString('reason=cart_busy', $p->logLines()[0]);
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringContainsString('orders=40 modules=paystack', $p->logLines()[0]);
        $this->assertSame('processing', $p->recorded[0]['msg']);
        $this->assertSame(0, $p->count('createOrder'));
    }

    public function testLockErrorWithAPaystackOrderThatHasNoPaymentRowIsStillPartial()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = null;
        $p->rowsAfterLockAttempt = FakePaystackPorts::withOrder('paystack', false);
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'partial_order');
        $this->assertStringContainsString('order=40', $p->logLines()[0]);
    }

    public function testLockTimeoutWhereThePaymentRowAppearedIsAnAlreadyPlacedPaystackOrder()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsAfterLockAttempt = FakePaystackPorts::placedByRef(99);
        $this->go($p);

        $this->assertSame('already', $p->recorded[0]['msg']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testLockTimeoutWithTheReferenceOnAnOrderAndAPartialPaystackOrderIsPlacedNotPending()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsAfterLockAttempt = FakePaystackPorts::build(
            array(FakePaystackPorts::orderRow(40, 'paystack', 10, 'ABCDEFGHI'), FakePaystackPorts::orderRow(41, 'paystack', 10, 'JKLMNOPQR')),
            array(FakePaystackPorts::paymentRow(1, 'ABCDEFGHI', self::REF))
        );
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertSame(array(), $p->logLines(), 'the reference is on an order, so another order without a payment row is not pending');
        $this->assertSingleRespond($p);

        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsAfterLockAttempt = FakePaystackPorts::build(
            array(FakePaystackPorts::orderRow(40, 'paystack', 10, 'ABCDEFGHI'), FakePaystackPorts::orderRow(41, 'paystack', 10, 'JKLMNOPQR')),
            array(FakePaystackPorts::paymentRow(1, 'ABCDEFGHI', self::REF)),
            true,
            99
        );
        $this->go($p);

        $this->assertSame('already', $p->recorded[0]['msg']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testLockErrorRereadsRowsAndFailsClosed()
    {
        foreach (array(null, false, '') as $raw) {
            $p = new FakePaystackPorts();
            $p->lockResult = $raw;
            $this->go($p);

            $this->assertSame(2, $p->count('rowsFor'), var_export($raw, true));
            $this->assertSame(0, $p->count('createOrder'));
            $this->assertTag($p, 'PAID_NO_ORDER', 'lock_unavailable');
            $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
            $this->assertStringContainsString('amount=unchecked', $p->logLines()[0]);
            $this->assertStringContainsString("compare paid with cart 12's total before creating an order", $p->logLines()[0]);
            $this->assertSame('maybe', $p->recorded[0]['msg'], 'the amount was never compared, so the shopper is not told the payment was received');
            $this->assertSame('[PAID_NO_ORDER] ref=' . self::REF . ' cart=12 | reason=lock_unavailable ', $p->logNeedles()[0]);
        }

        $p = new FakePaystackPorts();
        $p->lockResult = null;
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);
        $this->assertTag($p, 'PAYMENT_ON_PLACED_CART');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
    }

    public function testLockFailureWithUnreadableRowsStillAnswersAndLogs()
    {
        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsThrows = function ($p) {
            return $p->count('lock') > 0;
        };
        $this->go($p);

        $this->assertTag($p, 'PAID_PENDING_ORDER');
        $this->assertSingleRespond($p);
    }

    public function testOrdersUnderTheLockMeanPlacedAndTakePrecedenceOverMismatch()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 200, 'errno' => 0, 'response' => FakePaystackPorts::success(array('amount' => 1, 'currency' => 'USD')));
        $p->rowsAfterLock = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(0, $p->count('freshCart'));
        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAYMENT_ON_PLACED_CART');
        $this->assertStringContainsString('amount=1,currency=USD', $p->logLines()[0]);
    }

    public function testUnreadableRowsUnderTheLockFailClosedBeforeFreshCart()
    {
        $p = new FakePaystackPorts();
        $p->rowsAfterLock = FakePaystackPorts::unreadable();
        $this->go($p);

        $this->assertSame(0, $p->count('freshCart'));
        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'rows_unreadable');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringContainsString('amount=unchecked', $p->logLines()[0]);
        $this->assertSame('maybe', $p->recorded[0]['msg']);
    }

    public function testRowsForThrowingUnderTheLockIsLoggedAndAnswered()
    {
        $p = new FakePaystackPorts();
        $p->rowsThrows = function ($p) {
            return $p->locked;
        };
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'rows_unreadable');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertSingleRespond($p);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testFreshCartThrowingIsLoggedAsAnInternalError()
    {
        $p = new FakePaystackPorts();
        $p->freshThrows = true;
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertSame(3, $p->count('rowsFor'), 'placement check, under the lock, and the re-read after the throw');
        $this->assertTag($p, 'PAID_NO_ORDER', 'internal_error');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringContainsString('amount=unchecked', $p->logLines()[0]);
        $this->assertSame('maybe', $p->recorded[0]['msg']);
        $this->assertSingleRespond($p);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testFreshCartThrowingWithAnOrderThatAppearedIsClassifiedByTheRows()
    {
        $p = new FakePaystackPorts();
        $p->freshThrows = true;
        $p->rowsAfterFresh = FakePaystackPorts::placedByRef();
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'internal_error');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertSingleRespond($p);
    }

    public function testTheReReadAfterAThrowFailingToo()
    {
        $p = new FakePaystackPorts();
        $p->freshThrows = true;
        $p->rowsThrows = function ($p) {
            return $p->count('freshCart') > 0;
        };
        $this->go($p);

        $this->assertTag($p, 'PAID_NO_ORDER', 'rows_unreadable');
        $this->assertSingleRespond($p);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testARuleCoreChangedIsCartRuleInvalidWithTheBeforeAndAfterFacts()
    {
        $p = new FakePaystackPorts();
        $p->fresh['rules_before'] = '5';
        $p->fresh['rules_after'] = '';
        $p->fresh['minor_after'] = 2000;
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'cart_rule_invalid');
        $this->assertStringContainsString('customer=7', $p->logLines()[0]);
        $this->assertStringContainsString('rules_before=5 rules_after= minor_before=1890 minor_after=2000', $p->logLines()[0]);
        $this->assertSame('paid_no_order', $p->recorded[0]['msg']);
    }

    public function testAnInvalidRuleIsCartRuleInvalidAndNamesTheRule()
    {
        $p = new FakePaystackPorts();
        $p->fresh['invalid_rule'] = 9;
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'cart_rule_invalid');
        $this->assertStringContainsString('invalid_rule=9', $p->logLines()[0]);
    }

    public function testThePaymentIsComparedWithTheTotalBeforeTheRulesWereRevalidated()
    {
        $p = new FakePaystackPorts();
        $p->fresh['minor_before'] = 1890;
        $p->fresh['minor_after'] = 2000;
        $this->go($p);

        $this->assertTag($p, 'PAID_NO_ORDER', 'cart_rule_invalid');
        $this->assertSame(0, $p->count('createOrder'));

        $p = new FakePaystackPorts();
        $p->fresh['minor_before'] = 2000;
        $p->fresh['minor_after'] = 1890;
        $this->go($p);

        $this->assertTag($p, 'PAYMENT_MISMATCH', 'amount_mismatch');
        $this->assertStringContainsString('due_minor=2000', $p->logLines()[0]);
    }

    public function testOrderIsCreatedForTheTotalAfterRevalidationWhichEqualsTheOneBefore()
    {
        $p = new FakePaystackPorts();
        $p->freshMinor(1890);
        $this->go($p);

        $this->assertSame(1890, $p->calls[$p->indexOf('createOrder')][3]);
    }

    public function testAGuardFailureLogsPaidNoOrderNamingTheGuard()
    {
        foreach (array(
            'session_cart' => 'session_cart_mismatch',
            'customer' => 'customer_mismatch',
            'secure_key' => 'secure_key_mismatch',
            'address' => 'address_missing',
            'currency' => 'currency_not_allowed',
            'state' => 'order_state_invalid',
        ) as $guard => $reason) {
            $p = new FakePaystackPorts();
            $p->failGuard($guard);
            $this->go($p);

            $this->assertSame(0, $p->count('createOrder'), $guard);
            $this->assertTag($p, 'PAID_NO_ORDER', $reason);
            $this->assertStringContainsString('customer=7 due_minor=1890 iso=NGN', $p->logLines()[0]);
            $this->assertSame('paid_no_order', $p->recorded[0]['msg']);
        }
    }

    public function testAnAmountMismatchBeatsAGuardFailure()
    {
        foreach (array('session_cart', 'customer', 'secure_key', 'address', 'currency', 'state') as $guard) {
            $p = new FakePaystackPorts();
            $p->failGuard($guard);
            $p->freshMinor(2000);
            $this->go($p);

            $this->assertSame(0, $p->count('createOrder'), $guard);
            $this->assertTag($p, 'PAYMENT_MISMATCH', 'amount_mismatch');
            $this->assertSame('mismatch', $p->recorded[0]['msg'], $guard);
        }

        $p = new FakePaystackPorts();
        $p->failGuard('customer');
        $p->fresh['iso'] = 'USD';
        $this->go($p);
        $this->assertTag($p, 'PAYMENT_MISMATCH', 'currency_mismatch');
    }

    public function testAnUnloadedCartIsCartNotFoundNotAMismatch()
    {
        $p = new FakePaystackPorts();
        $p->fresh = array('loaded' => false, 'iso' => '', 'id_currency' => 0, 'secure_key' => '', 'customer' => 0, 'minor_before' => 0, 'minor_after' => 0, 'rules_before' => '', 'rules_after' => '', 'invalid_rule' => 0, 'guards' => array());
        $this->go($p);

        $this->assertTag($p, 'PAID_NO_ORDER', 'cart_not_found');
        $this->assertSame(0, $p->count('createOrder'));
        $this->assertSame('maybe', $p->recorded[0]['msg']);
        $this->assertStringContainsString('amount=unchecked', $p->logLines()[0]);
        $this->assertStringContainsString('| cart 12 no longer exists: look ' . self::REF . ' up in Paystack, then refund it or create the order manually for the paid amount', $p->logLines()[0]);
    }

    public function testAMismatchLineNamesTheCartRulesAsTheyStandAndDoesNotAssertARefund()
    {
        $p = new FakePaystackPorts();
        $p->freshMinor(2000);
        $p->fresh['rules_before'] = '5,9';
        $p->fresh['rules_after'] = '5,9';
        $this->go($p);

        $this->assertTag($p, 'PAYMENT_MISMATCH', 'amount_mismatch');
        $this->assertStringContainsString('due_minor=2000 iso=NGN rules=5,9 |', $p->logLines()[0]);
        $this->assertStringContainsString('the cart may have changed after payment (voucher expired or automatic discount applied)', $p->logLines()[0]);
        $this->assertStringNotContainsString('do not fulfil', $p->logLines()[0]);
    }

    public function testTheFakeDropsTheSessionCartOnlyWhenTheSessionsOwnCartHasOrders()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::withOrder();

        $p->sessionCartId = 12;
        $this->assertSame(0, $p->sessionCartIdOf());
        $p->sessionCartId = 5;
        $this->assertSame(5, $p->sessionCartIdOf(), 'an order of another cart leaves the session cart alone');
        $p->rows = FakePaystackPorts::noOrders();
        $p->sessionCartId = 12;
        $this->assertSame(12, $p->sessionCartIdOf());
    }

    public function testTheSessionCartGuardFollowsTheSessionCart()
    {
        $p = new FakePaystackPorts();
        $p->sessionCartId = 5;
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'session_cart_mismatch');
    }

    public function testCurrencyMismatchOnTheFreshCartLogsMismatch()
    {
        $p = new FakePaystackPorts();
        $p->fresh['iso'] = 'USD';
        $this->go($p);

        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAYMENT_MISMATCH', 'currency_mismatch');
        $this->assertSame('mismatch', $p->recorded[0]['msg']);
    }

    public function testCreateOrderThrowWithOrderForThisReferenceIsAnAnomalyAndConfirmation()
    {
        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $p->rowsAfterCreate = FakePaystackPorts::placedByRef();
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'created_despite_exception');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringContainsString('order=40', $p->logLines()[0]);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertSingleRespond($p);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testCreateOrderThrowWithTheOrderOfAnotherCustomerDoesNotRedirectToItsConfirmation()
    {
        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $p->rowsAfterCreate = FakePaystackPorts::placedByRef(99);
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'created_despite_exception');
        $this->assertSame('home', $p->recorded[0]['to']);
        $this->assertSame(0, $p->recorded[0]['order']);
        $this->assertFalse($p->recorded[0]['track']);
    }

    public function testCreateOrderThrowWithoutAnyOrderIsPaidNoOrder()
    {
        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $this->go($p);

        $this->assertSame(3, $p->count('rowsFor'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'order_creation_failed');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testCreateOrderThrowWithAnotherOrderIsPaymentOnPlacedCart()
    {
        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $p->rowsAfterCreate = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertTag($p, 'PAYMENT_ON_PLACED_CART');
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
    }

    public function testCreatedOrderInErrorStateOrUnderpaidIsLogged()
    {
        $p = new FakePaystackPorts();
        $p->rowsAfterCreate = FakePaystackPorts::created(FakePaystackPorts::ERROR_STATE, '37.800000');
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'underpaid,error_state');
        $this->assertStringContainsString('order=40', $p->logLines()[0]);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
    }

    public function testAnOrderCreatedForLessThanWasPaidIsOverpaid()
    {
        $p = new FakePaystackPorts();
        $p->rowsAfterCreate = FakePaystackPorts::created(10, '10.000000');
        $this->go($p);

        $this->assertTag($p, 'ORDER_ANOMALY', 'overpaid');
        $this->assertStringContainsString('due_minor=1000 expected_minor=1890', $p->logLines()[0]);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
    }

    public function testACreatedOrderIsReadBackThroughTheSafeReadAndAFailedReadIsAnAnomalyNotASilentSuccess()
    {
        $p = new FakePaystackPorts();
        $p->rowsThrows = function ($p) {
            return $p->count('createOrder') > 0;
        };
        $this->go($p);

        $this->assertSame(3, $p->count('rowsFor'), 'placement, under the lock, and the read after the order step');
        $this->assertTag($p, 'ORDER_ANOMALY', 'rows_unreadable');
        $this->assertStringContainsString('order=40', $p->logLines()[0]);
        $this->assertStringContainsString(self::PAID, $p->logLines()[0]);
        $this->assertStringNotContainsString('overpaid', $p->logLines()[0]);
        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertTrue($p->recorded[0]['track']);
        $this->assertSingleRespond($p);
        $this->assertAnsweredDisarmedAndUnlocked($p);
    }

    public function testAnOrderStepThatThrewAfterTheAmountWasCheckedNeverClaimsTheAmountIsUnchecked()
    {
        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $p->rowsThrows = function ($p) {
            return $p->count('createOrder') > 0;
        };
        $this->go($p);

        $this->assertTag($p, 'PAID_NO_ORDER', 'rows_unreadable');
        $this->assertStringNotContainsString('amount=unchecked', $p->logLines()[0]);
        $this->assertStringContainsString('check cart 12 for a later order before creating one or refunding', $p->logLines()[0]);
        $this->assertSame('paid_no_order', $p->recorded[0]['msg']);
        $this->assertSingleRespond($p);
    }

    public function testACleanCreatedOrderLogsNothing()
    {
        $p = $this->go(new FakePaystackPorts());

        $this->assertSame(array(), $p->logLines());
    }

    public function testTerminalOrderIsDisarmUnlockThenLogThenRespond()
    {
        $p = new FakePaystackPorts();
        $p->failGuard('address');
        $this->go($p);

        $names = $p->names();
        $n = count($names);
        $this->assertSame(array('disarmShutdown', 'unlock', 'log', 'respond'), array_slice($names, $n - 4));
    }

    public function testEveryScenarioRespondsExactlyOnceLastDisarmedUnlockedAndNeverLogsLocked()
    {
        $scenarios = array();

        $scenarios['happy'] = new FakePaystackPorts();

        $p = new FakePaystackPorts();
        $p->signed = null;
        $scenarios['garbage'] = $p;

        $p = new FakePaystackPorts();
        $p->lockResult = null;
        $scenarios['lock error'] = $p;

        $p = new FakePaystackPorts();
        $p->lockResult = 0;
        $scenarios['lock timeout'] = $p;

        $p = new FakePaystackPorts();
        $p->createThrows = true;
        $scenarios['create throws'] = $p;

        $p = new FakePaystackPorts();
        $p->freshThrows = true;
        $scenarios['fresh throws'] = $p;

        $p = new FakePaystackPorts();
        $p->rowsThrows = function ($p) {
            return $p->locked;
        };
        $scenarios['rows throw locked'] = $p;

        $p = new FakePaystackPorts();
        $p->rowsThrows = function () {
            return true;
        };
        $scenarios['rows throw always'] = $p;

        $p = new FakePaystackPorts();
        $p->failGuard('address');
        $scenarios['guard'] = $p;

        $p = new FakePaystackPorts();
        $p->freshMinor(2000);
        $scenarios['mismatch'] = $p;

        $p = new FakePaystackPorts();
        $p->rowsAfterLock = FakePaystackPorts::withOrder();
        $scenarios['placed under lock'] = $p;

        $p = new FakePaystackPorts();
        $p->rowsAfterCreate = FakePaystackPorts::created(FakePaystackPorts::ERROR_STATE);
        $scenarios['anomaly'] = $p;

        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));
        $p->sessionCartId = 5;
        $scenarios['key rejected, other cart'] = $p;

        $p = new FakePaystackPorts();
        $p->lockResult = '0';
        $p->rowsAfterLockAttempt = FakePaystackPorts::withOrder('paystack', false);
        $scenarios['lock timeout, partial order'] = $p;

        $p = $this->legacyPorts();
        $p->sessionCartId = 5;
        $scenarios['legacy foreign cart'] = $p;

        $p = $this->legacyPorts();
        $p->verifyResult = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));
        $scenarios['legacy key rejected'] = $p;

        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 500, 'errno' => 0, 'response' => null);
        $scenarios['maybe'] = $p;

        foreach ($scenarios as $name => $p) {
            $this->go($p);
            $this->assertSame(1, $p->count('respond'), $name);
            $this->assertSame('respond', end($p->calls)[0], $name);
            $this->assertAnsweredDisarmedAndUnlocked($p);
            $this->assertFalse($p->armed, $name);
            $this->assertFalse($p->locked, $name);
        }
    }

    public function testEveryLogLineStartsWithTheNeedleHandedToLog()
    {
        $p = new FakePaystackPorts();
        $p->rowsAfterCreate = FakePaystackPorts::created(FakePaystackPorts::ERROR_STATE);
        $this->go($p);

        $this->assertSame(array('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 | reason=error_state '), $p->logNeedles());
        $this->assertSame(0, strpos($p->logLines()[0], $p->logNeedles()[0]));
    }

    public function testShutdownOnlyReadsLogsAndUnlocks()
    {
        $p = new FakePaystackPorts();
        $p->rows = FakePaystackPorts::placedByRef();
        PaystackFlow::shutdown(self::REF, 12, 'amount=1890', $p);

        $this->assertSame(array('rowsFor', 'unlock', 'log'), $p->names());
        $this->assertStringContainsString('reason=request_ended', $p->logLines()[0]);
        $this->assertStringContainsString('paid=amount=1890', $p->logLines()[0]);
        $this->assertStringStartsWith('[ORDER_ANOMALY] ref=' . self::REF . ' cart=12 |', $p->logLines()[0]);
    }

    public function testShutdownWithNoOrderLogsPaidNoOrder()
    {
        $p = new FakePaystackPorts();
        PaystackFlow::shutdown(self::REF, 12, 'amount=1890', $p);

        $this->assertSame(array('rowsFor', 'unlock', 'log'), $p->names());
        $this->assertStringStartsWith('[PAID_NO_ORDER]', $p->logLines()[0]);
        $this->assertStringContainsString('reason=request_ended', $p->logLines()[0]);
        $this->assertStringContainsString('amount=unchecked', $p->logLines()[0], 'the request ended before it is known whether the amount was compared');
        $this->assertFalse($p->statesAt('log')[0]['locked']);
    }

    public function testShutdownStillUnlocksAndLogsRowsUnreadableWhenTheReadFails()
    {
        $p = new FakePaystackPorts();
        $p->rowsThrows = function () {
            return true;
        };
        PaystackFlow::shutdown(self::REF, 12, 'x', $p);

        $this->assertSame(array('rowsFor', 'unlock', 'log'), $p->names());
        $this->assertStringStartsWith('[PAID_NO_ORDER]', $p->logLines()[0]);
        $this->assertStringContainsString('reason=rows_unreadable', $p->logLines()[0]);
        $this->assertFalse($p->statesAt('log')[0]['locked']);
    }

    public function testLegacyReferenceOfAnotherCartGetsOneCartScopedReadAndTheNoticeWithoutVerifyOrLog()
    {
        $p = $this->legacyPorts();
        $p->sessionCartId = 5;
        $this->go($p);

        $this->assertSame(1, $p->count('rowsFor'));
        $this->assertSame(0, $p->count('verify'));
        $this->assertSame(0, $p->count('lock'));
        $this->assertSame(0, $p->count('legacyWindowOpen'), 'the window check writes config, so it only runs for the session cart');
        $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
        $this->assertSame(self::REF, $p->recorded[0]['ref']);
        $this->assertSame(array(), $p->logLines());
        $this->assertSingleRespond($p);
    }

    public function testLegacyReferenceWithAClosedWindowNeedsNoDatabaseReadOrVerify()
    {
        $p = $this->legacyPorts();
        $p->windowOpen = false;
        $this->go($p);

        $this->assertSame(0, $p->count('rowsFor'));
        $this->assertSame(0, $p->count('verify'));
        $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
        $this->assertSame(self::REF, $p->recorded[0]['ref']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testPlacedLegacyReferenceRefreshedByItsOwnerGoesToTheConfirmationWhateverTheWindow()
    {
        foreach (array(true, false) as $open) {
            $p = $this->legacyPorts();
            $p->windowOpen = $open;
            $p->rows = FakePaystackPorts::placedByRef();
            $this->go($p);

            $this->assertSame(0, $p->sessionCartIdOf(), 'core drops the session cart of a placed cart');
            $this->assertSame('confirmation', $p->recorded[0]['to']);
            $this->assertSame(40, $p->recorded[0]['order']);
            $this->assertFalse($p->recorded[0]['track']);
            $this->assertSame(1, $p->count('rowsFor'));
            $this->assertSame(0, $p->count('verify'));
            $this->assertSame(0, $p->count('legacyWindowOpen'));
            $this->assertSame(array(), $p->logLines());
        }
    }

    public function testPlacedLegacyReferenceIsNotAnOracleForAnyoneButItsOwner()
    {
        foreach (array(99, 0) as $viewer) {
            $p = $this->legacyPorts();
            $p->rows = FakePaystackPorts::placedByRef($viewer);
            $this->go($p);

            $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg'], 'viewer ' . $viewer);
            $this->assertSame('cart', $p->recorded[0]['to']);
            $this->assertSame('error', $p->recorded[0]['level']);
            $this->assertSame(self::REF, $p->recorded[0]['ref']);
            $this->assertSame(0, $p->count('verify'));
            $this->assertSame(array(), $p->logLines());
        }

        $p = $this->legacyPorts();
        $p->rows = FakePaystackPorts::placedByRef(99, FakePaystackPorts::ERROR_STATE);
        $this->go($p);
        $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
    }

    public function testLegacyReferenceOfAnotherCartWithAnOrderThatLacksTheReferenceIsTheSameNotice()
    {
        $p = $this->legacyPorts();
        $p->rows = FakePaystackPorts::withOrder('paystack', true);
        $this->go($p);

        $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testLegacyReferenceOfAnotherCartWithUnreadableRowsIsTheSameNotice()
    {
        $p = $this->legacyPorts();
        $p->sessionCartId = 5;
        $p->rowsThrows = function () {
            return true;
        };
        $this->go($p);

        $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
        $this->assertSingleRespond($p);
    }

    public function testLegacyReferenceIsCheckedForPlacementAfterTheGateAndBeforeVerify()
    {
        $p = $this->go($this->legacyPorts());

        $this->assertLessThan($p->indexOf('rowsFor'), $p->indexOf('legacyWindowOpen'));
        $this->assertLessThan($p->indexOf('rowsFor'), $p->indexOf('sessionCartId'));
        $this->assertLessThan($p->indexOf('verify'), $p->indexOf('rowsFor'));
    }

    public function testLegacyConfirmedPaymentNeverCreatesAnOrderAndLogsOnce()
    {
        $p = $this->legacyPorts();
        $this->go($p);

        $this->assertSame(0, $p->count('lock'));
        $this->assertSame(0, $p->count('createOrder'));
        $this->assertTag($p, 'PAID_NO_ORDER', 'legacy', true);
        $this->assertSame(array('[PAID_NO_ORDER] cart=12 | reason=legacy '), $p->logNeedles());
    }

    public function testLegacyConfirmedWithWrongAmountIsAMismatch()
    {
        $p = $this->legacyPorts();
        $p->session = array('iso' => 'NGN', 'minor' => 99999);
        $this->go($p);

        $this->assertTag($p, 'PAYMENT_MISMATCH', 'amount_mismatch', true);
        $this->assertSame('mismatch', $p->recorded[0]['msg']);
    }

    public function testLegacyNotPaidWritesNoLogAndCarriesTheReference()
    {
        foreach (array(
            array('http' => 404, 'errno' => 0, 'response' => json_decode('{"status":false}')),
            array('http' => 200, 'errno' => 0, 'response' => FakePaystackPorts::success(array('status' => 'abandoned'))),
        ) as $verify) {
            $p = $this->legacyPorts();
            $p->verifyResult = $verify;
            $this->go($p);

            $this->assertSame(array(), $p->logLines());
            $this->assertSame(0, $p->count('halt'));
            $this->assertSame('not_confirmed_ref', $p->recorded[0]['msg']);
            $this->assertSame(self::REF, $p->recorded[0]['ref']);
            $this->assertSingleRespond($p);
        }
    }

    public function testLegacyOutcomesOfDifferentReferencesForOneCartShareTheirNeedle()
    {
        $needles = array();
        foreach (array(self::REF, 'order_12_1700000000_ffffffffffffffff') as $ref) {
            $p = $this->legacyPorts();
            $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
            $this->go($p, $ref);

            $needles[] = $p->logNeedles()[0];
            $this->assertStringContainsString(' ref=' . $ref . ' |', $p->logLines()[0]);
        }

        $this->assertSame($needles[0], $needles[1]);
        $this->assertSame('[MAYBE_PAID] cart=12 |', $needles[0]);
    }

    public function testLegacyKeyRejectedHaltsAndWritesKeyRejectedBecauseTheGatePassed()
    {
        $p = $this->legacyPorts();
        $p->verifyResult = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));
        $this->go($p);

        $this->assertSame(array('halt', 600), $p->calls[$p->indexOf('halt')]);
        $this->assertTag($p, 'KEY_REJECTED', null, true);
        $this->assertSame('maybe', $p->recorded[0]['msg']);
        $this->assertSame(0, $p->count('lock'));
        $this->assertSingleRespond($p);
    }

    public function testLegacyMaybeWritesMaybePaidBecauseTheGatePassed()
    {
        $p = $this->legacyPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $this->go($p);

        $this->assertTag($p, 'MAYBE_PAID', null, true);
        $this->assertSame(0, $p->count('halt'));
        $this->assertSame('maybe', $p->recorded[0]['msg']);
        $this->assertSingleRespond($p);
    }

    public function testMaybePaidIsWrittenForAPlacedCartEvenThoughCoreDroppedTheSessionCart()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(0, $p->sessionCartIdOf());
        $this->assertTag($p, 'MAYBE_PAID');
        $this->assertStringContainsString('orders=40', $p->logLines()[0]);
        $this->assertSame('home', $p->recorded[0]['to']);
    }

    public function testMaybeRereadShowingTheReferenceOnAnOrderIsPlacedNotMaybePaid()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $p->rowsAfterVerify = FakePaystackPorts::placedByRef();
        $this->go($p);

        $this->assertSame('confirmation', $p->recorded[0]['to']);
        $this->assertSame(40, $p->recorded[0]['order']);
        $this->assertSame(array(), $p->logLines());
        $this->assertSame(2, $p->count('rowsFor'));

        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'errno' => 0, 'response' => null);
        $p->rowsAfterVerify = FakePaystackPorts::placedByRef(99);
        $this->go($p);

        $this->assertSame('already', $p->recorded[0]['msg']);
        $this->assertSame(array(), $p->logLines());
    }

    public function testKeyRejectedHaltsWhateverTheCartButOnlyWritesARowForTheSessionCartOrAPlacedCart()
    {
        $rejected = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));

        foreach (array(5, 0) as $sessionCart) {
            $p = new FakePaystackPorts();
            $p->verifyResult = $rejected;
            $p->sessionCartId = $sessionCart;
            $this->go($p);

            $this->assertSame(array('halt', 600), $p->calls[$p->indexOf('halt')]);
            $this->assertSame(array(), $p->logLines());
            $this->assertSame('maybe', $p->recorded[0]['msg']);
            $this->assertSame('cart', $p->recorded[0]['to']);
            $this->assertSame(self::REF, $p->recorded[0]['ref']);
            $this->assertSame(1, $p->count('rowsFor'));
            $this->assertSingleRespond($p);
        }

        $p = new FakePaystackPorts();
        $p->verifyResult = $rejected;
        $p->sessionCartId = 5;
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(1, $p->count('halt'));
        $this->assertTag($p, 'KEY_REJECTED');
    }

    public function testKeyRejectedOnAPlacedCartWithNoSessionCartIsLogged()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 401, 'errno' => 0, 'response' => json_decode('{"status":false}'));
        $p->rows = FakePaystackPorts::withOrder();
        $this->go($p);

        $this->assertSame(0, $p->sessionCartIdOf());
        $this->assertTag($p, 'KEY_REJECTED');
    }

    public function testAVerifyResultWithoutAnErrnoIsLoggedAsErrnoZero()
    {
        $p = new FakePaystackPorts();
        $p->verifyResult = array('http' => 503, 'response' => null);
        $this->go($p);

        $this->assertTag($p, 'MAYBE_PAID');
        $this->assertStringContainsString('http=503 errno=0 ', $p->logLines()[0]);
    }

    public function testShutdownNeverThrowsAndStillUnlocksWhenTheRowsAreNotUsable()
    {
        $p = new FakePaystackPorts();
        $p->rows = null;
        PaystackFlow::shutdown(self::REF, 12, 'x', $p);

        $this->assertSame(array('rowsFor', 'unlock'), $p->names());
    }
}

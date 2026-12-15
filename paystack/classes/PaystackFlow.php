<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

// run() returns right after respond(), which exits in production, so fake ports can record without exiting.
class PaystackFlow
{
    const LOCK_WAIT_SECONDS = 15;
    const HALT_SECONDS = 600;

    /**
     * @param mixed $ref raw request value, any type
     */
    public static function run($ref, PaystackPorts $p)
    {
        $signed = $p->signedCart($ref);
        $isLegacy = $signed === null;
        $legacy = $isLegacy ? $p->legacyCart($ref) : null;
        if ($isLegacy && $legacy === null) {
            self::finish($p, PaystackOutcome::notice(PaystackOutcome::M_NOT_CONFIRMED));

            return;
        }

        $ref = (string) $ref;
        $cart = (int) ($isLegacy ? $legacy : $signed);

        // A legacy reference can be minted by anyone, so it is gated before any unscoped work; the window check writes config, so it comes last.
        if ($isLegacy) {
            if ($cart !== $p->sessionCartId()) {
                self::finish($p, self::foreignLegacy($p, $cart, $ref));

                return;
            }
            if (!$p->legacyWindowOpen()) {
                self::finish($p, PaystackOutcome::notice(PaystackOutcome::M_NOT_CONFIRMED_REF, PaystackOutcome::TO_CART, $ref));

                return;
            }
        }

        $before = self::safeRows($p, $cart, $ref);
        if (!empty($before['ref_found'])) {
            self::finish($p, PaystackOutcome::placedCart($before, $ref, PaystackOutcome::PAID_UNKNOWN));

            return;
        }

        if ($isLegacy) {
            self::runLegacy($ref, $cart, $p, $before);

            return;
        }

        $verify = $p->verify($ref);
        $class = PaystackOutcome::verifyClass($verify['http'], $verify['response'], $ref);
        $paid = PaystackOutcome::paidSummary($verify['response']);

        if ($class === PaystackOutcome::V_UNPAID) {
            self::finish($p, PaystackOutcome::notice(PaystackOutcome::M_NOT_CONFIRMED_REF, PaystackOutcome::TO_CART, $ref));

            return;
        }
        if ($class === PaystackOutcome::V_KEY_REJECTED) {
            self::finish($p, self::rejectedOutcome($p, $ref, $cart, $verify, $before, false));

            return;
        }
        if ($class === PaystackOutcome::V_MAYBE) {
            self::finish($p, self::maybeOutcome($p, $ref, $cart, $verify, $paid, $before, false));

            return;
        }

        $lock = PaystackOutcome::lockResult($p->lock($cart, self::LOCK_WAIT_SECONDS));
        if ($lock !== PaystackOutcome::LOCK_ACQUIRED) {
            self::finish($p, self::lockFailed($p, $ref, $cart, $paid, $lock));

            return;
        }

        // Nothing that responds may run inside the try: a second finish() would answer twice.
        $creating = false;
        try {
            $p->armShutdown($cart, $ref, $paid);
            $outcome = self::underLock($p, $ref, $cart, $verify['response'], $paid, $creating);
        } catch (\Throwable $e) {
            $facts = self::safeRows($p, $cart, $ref);
            $outcome = $creating
                ? PaystackOutcome::afterFailure($facts, $ref, $paid, 'created_despite_exception', 'order_creation_failed', true)
                : PaystackOutcome::afterFailure($facts, $ref, $paid, 'internal_error', 'internal_error');
        }

        self::finish($p, $outcome);
    }

    /**
     * Abnormal end during the locked section (a die or redirect inside core): classify and log only.
     */
    public static function shutdown($ref, $cart, $paid, PaystackPorts $p)
    {
        $outcome = null;
        try {
            $outcome = PaystackOutcome::afterFailure(self::safeRows($p, $cart, $ref), $ref, $paid, 'request_ended', 'request_ended');
        } catch (\Throwable $e) {
        }

        $p->unlock();
        if ($outcome !== null) {
            self::logAll($p, $outcome);
        }
    }

    private static function lockFailed(PaystackPorts $p, $ref, $cart, $paid, $lock)
    {
        $facts = self::safeRows($p, $cart, $ref);
        // The holder may be between writing the order and its payment row, which a partial order cannot be told from.
        if ($lock === PaystackOutcome::LOCK_TIMEOUT && empty($facts['ref_found']) && PaystackOutcome::partialOrderId($facts) > 0) {
            return PaystackOutcome::pendingOrder($ref, $cart, $paid, $facts);
        }
        if (PaystackOutcome::isPlaced($facts)) {
            return PaystackOutcome::placedCart($facts, $ref, $paid);
        }
        if ($lock === PaystackOutcome::LOCK_TIMEOUT) {
            return PaystackOutcome::pendingOrder($ref, $cart, $paid);
        }

        return PaystackOutcome::noOrder('lock_unavailable', $ref, $cart, array('paid' => $paid));
    }

    private static function underLock(PaystackPorts $p, $ref, $cart, $response, $paid, &$creating)
    {
        $facts = self::safeRows($p, $cart, $ref);
        if (empty($facts['read_ok'])) {
            return PaystackOutcome::noOrder('rows_unreadable', $ref, $cart, array('paid' => $paid));
        }
        if (PaystackOutcome::isPlaced($facts)) {
            return PaystackOutcome::placedCart($facts, $ref, $paid);
        }

        $fresh = $p->freshCart($cart);
        $refusal = PaystackOutcome::precheck($fresh, $response, $ref);
        if ($refusal !== null) {
            return PaystackOutcome::noOrder($refusal['reason'], $ref, $cart, array('paid' => $paid) + $refusal['facts']);
        }

        $minor = (int) $fresh['minor_after'];
        $creating = true;
        $orderId = $p->createOrder($cart, $ref, $minor, (int) $fresh['id_currency'], (string) $fresh['secure_key']);
        $creating = false;

        return PaystackOutcome::created($cart, $ref, PaystackOutcome::made(self::safeRows($p, $cart, $ref), (int) $orderId), $minor, $paid);
    }

    private static function runLegacy($ref, $cart, PaystackPorts $p, array $before)
    {
        $verify = $p->verify($ref);
        $class = PaystackOutcome::verifyClass($verify['http'], $verify['response'], $ref);
        $paid = PaystackOutcome::paidSummary($verify['response']);
        if ($class === PaystackOutcome::V_MAYBE) {
            self::finish($p, self::maybeOutcome($p, $ref, $cart, $verify, $paid, $before, true));

            return;
        }
        if ($class === PaystackOutcome::V_KEY_REJECTED) {
            self::finish($p, self::rejectedOutcome($p, $ref, $cart, $verify, $before, true));

            return;
        }
        if ($class !== PaystackOutcome::V_CONFIRMED) {
            self::finish($p, PaystackOutcome::notice(PaystackOutcome::M_NOT_CONFIRMED_REF, PaystackOutcome::TO_CART, $ref));

            return;
        }

        $session = $p->sessionCart();
        $reason = PaystackTransactionValidator::check($verify['response'], $ref, $session['iso'], (int) $session['minor']);
        $facts = array('paid' => $paid, 'due_minor' => (int) $session['minor'], 'iso' => $session['iso']);
        self::finish($p, PaystackOutcome::noOrder(PaystackOutcome::isMismatch($reason) ? $reason : 'legacy', $ref, $cart, $facts, false, true));
    }

    /**
     * A legacy reference of a cart that is not the session cart: core drops the session cart once it has an order,
     * so only its owner is told it was placed and everyone else gets the notice of any unconfirmed reference.
     */
    private static function foreignLegacy(PaystackPorts $p, $cart, $ref)
    {
        $facts = self::safeRows($p, $cart, $ref);
        if (PaystackOutcome::ownsPlaced($facts)) {
            return PaystackOutcome::placedCart($facts, $ref, PaystackOutcome::PAID_UNKNOWN);
        }

        return PaystackOutcome::notice(PaystackOutcome::M_NOT_CONFIRMED_REF, PaystackOutcome::TO_CART, $ref);
    }

    /**
     * A log row is written only for the shopper's own cart or a cart that already has orders, since core
     * drops the session cart then: any visitor can hold a signed reference of another cart.
     *
     * @param array $before facts of the read before verify
     */
    private static function mayWriteLogRow(PaystackPorts $p, $cart, array $before)
    {
        return $cart === $p->sessionCartId() || PaystackOutcome::isPlaced($before);
    }

    private static function maybeOutcome(PaystackPorts $p, $ref, $cart, array $verify, $paid, array $before, $legacy)
    {
        if (!self::mayWriteLogRow($p, $cart, $before)) {
            return PaystackOutcome::notice(PaystackOutcome::M_MAYBE, PaystackOutcome::TO_CART, $ref);
        }

        $facts = self::safeRows($p, $cart, $ref);
        if (!empty($facts['ref_found'])) {
            return PaystackOutcome::placedCart($facts, $ref, $paid);
        }

        return PaystackOutcome::maybePaid(
            $ref,
            $cart,
            $verify['http'],
            isset($verify['errno']) ? $verify['errno'] : 0,
            PaystackTransactionValidator::paymentStatus($verify['response']),
            $paid,
            PaystackOutcome::isPlaced($facts) ? $facts : null,
            $legacy
        );
    }

    private static function rejectedOutcome(PaystackPorts $p, $ref, $cart, array $verify, array $before, $legacy)
    {
        $p->halt(self::HALT_SECONDS);
        if (!self::mayWriteLogRow($p, $cart, $before)) {
            return PaystackOutcome::notice(PaystackOutcome::M_MAYBE, PaystackOutcome::TO_CART, $ref);
        }

        return PaystackOutcome::keyRejected($ref, $cart, $verify['http'], $legacy);
    }

    /**
     * A failed read comes back as read_ok=false facts: callers must not take empty rows for an empty cart.
     */
    private static function safeRows(PaystackPorts $p, $cart, $ref)
    {
        try {
            return $p->rowsFor($cart, $ref);
        } catch (\Throwable $e) {
            return PaystackOutcome::facts((int) $cart, (string) $ref, 0, 0, array(), array(), '', false);
        }
    }

    private static function finish(PaystackPorts $p, array $outcome)
    {
        $p->disarmShutdown();
        $p->unlock();
        self::logAll($p, $outcome);
        $p->respond($outcome);
    }

    private static function logAll(PaystackPorts $p, array $outcome)
    {
        foreach ($outcome['logs'] as $entry) {
            $p->log($entry['line'], $entry['sev'], $entry['needle'], $entry['cart']);
        }
    }
}

<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

// Untyped on purpose: the implementing adapter sits in a controller file that must still parse on PHP 5.6.
interface PaystackPorts
{
    /** @return int|null cart id the reference was signed for */
    public function signedCart($ref);

    /** @return int|null cart id of an unsigned pre-1.3.4 reference */
    public function legacyCart($ref);

    /** @return int 0 when there is no session cart */
    public function sessionCartId();

    /** @return array iso and minor of the session cart total */
    public function sessionCart();

    /** @return bool true while PAYSTACK_SIGNED_SINCE is recent; opens the window when it was never set */
    public function legacyWindowOpen();

    /** @return array PaystackOutcome::facts() of the cart's orders and payments, read uncached */
    public function rowsFor($cart, $ref);

    /** @return array http, errno and the decoded response */
    public function verify($ref);

    public function halt($seconds);

    /** @return mixed the raw GET_LOCK result, null when the query failed */
    public function lock($cart, $waitSeconds);

    public function unlock();

    /** Remembers the attempt and registers the abnormal-end handler (once) for as long as the lock is held. */
    public function armShutdown($cart, $ref, $paid);

    public function disarmShutdown();

    /**
     * @return array the raw facts PaystackOutcome::precheck() decides on: loaded, iso, id_currency, secure_key, customer,
     *               minor_before and minor_after (the total around the cart rule revalidation), rules_before,
     *               rules_after, invalid_rule and guards
     */
    public function freshCart($cart);

    /**
     * @return int the id of the created order
     *
     * @throws \Throwable when the order could not be created
     */
    public function createOrder($cart, $ref, $minor, $idCurrency, $secureKey);

    public function log($line, $severity, $needle, $cart);

    /** Never returns: redirects and exits. */
    public function respond($outcome);
}

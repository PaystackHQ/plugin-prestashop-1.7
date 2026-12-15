<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

// An outcome is array(to, level, msg, ref, cart, order, track, logs); to is cart, home or confirmation.
class PaystackOutcome
{
    const V_CONFIRMED = 'confirmed';
    const V_UNPAID = 'unpaid';
    const V_KEY_REJECTED = 'key_rejected';
    const V_MAYBE = 'maybe';

    const LOCK_ACQUIRED = 'acquired';
    const LOCK_TIMEOUT = 'timeout';
    const LOCK_ERROR = 'error';

    const M_NOT_CONFIRMED = 'not_confirmed';
    const M_NOT_CONFIRMED_REF = 'not_confirmed_ref';
    const M_MAYBE = 'maybe';
    const M_PAID_NO_ORDER = 'paid_no_order';
    const M_PROCESSING = 'processing';
    const M_ALREADY = 'already';
    const M_ALREADY_CHECK = 'already_check';
    const M_PLACED_RECEIVED = 'placed_received';
    const M_MISMATCH = 'mismatch';

    const TO_CART = 'cart';
    const TO_HOME = 'home';
    const TO_CONFIRMATION = 'confirmation';

    const SEVERITY = PaystackConfig::LOG_SEVERITY;
    const LEGACY_WINDOW_SECONDS = 604800;
    const MODULE_NAME = 'paystack';
    const PAID_UNKNOWN = 'n/a';
    // The paid amount was never compared with the cart total.
    const UNCHECKED_REASONS = array('lock_unavailable', 'rows_unreadable', 'internal_error', 'cart_not_found', 'request_ended');

    /**
     * @param mixed $http
     * @param mixed $response json_decode() result of the verify call, any type
     */
    public static function verifyClass($http, $response, string $ref): string
    {
        $http = (int) $http;
        $known = is_object($response) && isset($response->status);

        if ($http === 200) {
            if (PaystackTransactionValidator::isConfirmedPayment($response, $ref)) {
                return self::V_CONFIRMED;
            }
            if (in_array(PaystackTransactionValidator::paymentStatus($response), array('failed', 'abandoned', 'reversed'), true)) {
                return self::V_UNPAID;
            }
        }
        if ($known && $response->status === false) {
            if ($http === 400 || $http === 404) {
                return self::V_UNPAID;
            }
            if ($http === 401) {
                return self::V_KEY_REJECTED;
            }
        }

        return self::V_MAYBE;
    }

    /**
     * @param mixed $result raw GET_LOCK value; an int cast would read null and false as a timeout
     */
    public static function lockResult($result): string
    {
        if ($result === 1 || $result === '1') {
            return self::LOCK_ACQUIRED;
        }
        if ($result === 0 || $result === '0') {
            return self::LOCK_TIMEOUT;
        }

        return self::LOCK_ERROR;
    }

    /**
     * @param int $signedSince PAYSTACK_SIGNED_SINCE; 0 means never set, which closes the window
     */
    public static function legacyWindowOpen(int $signedSince, int $now): bool
    {
        return $signedSince > 0 && $now <= $signedSince + self::LEGACY_WINDOW_SECONDS;
    }

    public static function isMismatch(?string $reason): bool
    {
        return $reason === PaystackTransactionValidator::REASON_AMOUNT_MISMATCH
            || $reason === PaystackTransactionValidator::REASON_CURRENCY_MISMATCH;
    }

    /**
     * @param mixed $response json_decode() result of the verify call, any type
     */
    public static function paidSummary($response): string
    {
        $data = isset($response->data) ? $response->data : null;

        return 'requested_amount=' . self::field($data, 'requested_amount')
            . ',amount=' . self::field($data, 'amount')
            . ',currency=' . self::field($data, 'currency');
    }

    /**
     * @param string|null $reason when set the needle also pins the reason; the trailing space stops a prefix match on a longer reason
     * @param bool $perCart true drops the reference from the needle: a legacy reference can be minted by anyone, so one row per cart and tag
     */
    public static function needle(string $tag, string $ref, int $cart, ?string $reason = null, bool $perCart = false): string
    {
        return '[' . $tag . ']' . ($perCart ? '' : ' ref=' . self::clean($ref)) . ' cart=' . $cart . ' |'
            . ($reason !== null ? ' reason=' . self::clean($reason) . ' ' : '');
    }

    /**
     * @param bool $perCart see needle(); the reference then ends the facts so the line still carries it and starts with the needle
     */
    public static function line(string $tag, string $ref, int $cart, array $facts, string $action, bool $perCart = false): string
    {
        $pairs = array();
        foreach ($facts as $key => $value) {
            $pairs[] = $key . '=' . self::clean($value);
        }
        if ($perCart) {
            $pairs[] = 'ref=' . self::clean($ref);
        }

        return self::needle($tag, $ref, $cart, null, $perCart)
            . ($pairs ? ' ' . implode(' ', $pairs) . ' |' : '')
            . ' ' . $action;
    }

    /**
     * @param array $orderRows id_order, id_customer, reference, current_state, module, total_paid_tax_incl
     * @param array $paymentRows id_order_payment, order_reference, amount, transaction_id
     * @param int $errorStateId carried in the facts so made() can flag an order that landed in it
     * @param bool $readOk false when a read failed, so empty rows mean nothing
     */
    public static function facts(int $cart, string $ref, int $viewer, int $errorStateId, array $orderRows, array $paymentRows, string $iso, bool $readOk): array
    {
        $facts = array(
            'cart' => $cart,
            'ref_found' => false,
            'ref_order' => 0,
            'ref_customer' => 0,
            'viewer' => $viewer,
            'is_error' => false,
            'orders' => array(),
            'due_minor' => 0,
            'payments' => array(),
            'iso' => $iso,
            'error_state' => $errorStateId,
            'read_ok' => $readOk,
        );

        $seenPayments = array();
        $paidReferences = array();
        $refReference = null;
        foreach ($paymentRows as $row) {
            $id = (int) $row['id_order_payment'];
            if (isset($seenPayments[$id])) {
                continue;
            }
            $seenPayments[$id] = true;
            $paidReferences[(string) $row['order_reference']] = true;
            $facts['payments'][] = array('amount' => (string) $row['amount'], 'txn' => (string) $row['transaction_id']);
            if ($refReference === null && (string) $row['transaction_id'] === $ref) {
                $refReference = (string) $row['order_reference'];
            }
        }

        $seenOrders = array();
        foreach ($orderRows as $row) {
            $id = (int) $row['id_order'];
            if (isset($seenOrders[$id])) {
                continue;
            }
            $seenOrders[$id] = true;
            $facts['orders'][] = array(
                'id' => $id,
                'module' => (string) $row['module'],
                'state' => (int) $row['current_state'],
                'has_payment' => isset($paidReferences[(string) $row['reference']]),
            );
            $facts['due_minor'] += PaystackTransactionValidator::toMinorUnits((float) $row['total_paid_tax_incl']);
            if ($refReference !== null && !$facts['ref_found'] && (string) $row['reference'] === $refReference) {
                $facts['ref_found'] = true;
                $facts['ref_order'] = $id;
                $facts['ref_customer'] = (int) $row['id_customer'];
                $facts['is_error'] = (int) $row['current_state'] === $errorStateId;
            }
        }

        return $facts;
    }

    public static function isPlaced(array $facts): bool
    {
        return !empty($facts['ref_found']) || !empty($facts['orders']);
    }

    /**
     * @param array $facts facts() of the cart after validateOrder returned
     *
     * @return array order, is_error, due_minor, orders (count) and read_ok for created()
     */
    public static function made(array $facts, int $orderId): array
    {
        if (empty($facts['read_ok'])) {
            return array('order' => $orderId, 'is_error' => false, 'due_minor' => 0, 'orders' => 0, 'read_ok' => false);
        }

        $isError = false;
        foreach ($facts['orders'] as $order) {
            if ($order['id'] === $orderId && $order['state'] === (int) $facts['error_state']) {
                $isError = true;
            }
        }

        return array('order' => $orderId, 'is_error' => $isError, 'due_minor' => (int) $facts['due_minor'], 'orders' => count($facts['orders']), 'read_ok' => true);
    }

    /**
     * @return int id of a paystack order of the cart that has no payment row, 0 when there is none
     */
    public static function partialOrderId(array $facts): int
    {
        foreach ($facts['orders'] as $order) {
            if ($order['module'] === self::MODULE_NAME && empty($order['has_payment'])) {
                return (int) $order['id'];
            }
        }

        return 0;
    }

    /**
     * @return bool true when the reference is on an order of the viewer
     */
    public static function ownsPlaced(array $facts): bool
    {
        return !empty($facts['ref_found']) && self::isOwner($facts);
    }

    /**
     * @param array $facts after the cart's precheck: loaded, minor_before, minor_after, rules_before, rules_after,
     *                     invalid_rule, guards (session_cart, customer, secure_key, address, currency, state: true when
     *                     passed), iso and customer; rules_after, minor_after and invalid_rule are only measured once every guard passed
     * @param mixed $response json_decode() result of the verify call, any type
     *
     * @return array|null reason and the facts to show, or null when an order may be created
     */
    public static function precheck(array $fresh, $response, string $ref): ?array
    {
        if (empty($fresh['loaded'])) {
            return array('reason' => 'cart_not_found', 'facts' => array());
        }

        // The total before our own rule revalidation: core's FrontController::init already withdrew or added automatic
        // rules before this request, so a voucher that lapsed during payment is a mismatch here, not cart_rule_invalid.
        $minor = (int) $fresh['minor_before'];
        $facts = array('customer' => (int) $fresh['customer'], 'due_minor' => $minor, 'iso' => $fresh['iso']);
        $reason = PaystackTransactionValidator::check($response, $ref, $fresh['iso'], $minor);
        if (self::isMismatch($reason)) {
            return array('reason' => $reason, 'facts' => $facts + array('rules' => $fresh['rules_before'] === '' ? '-' : $fresh['rules_before']));
        }

        $failures = array(
            'session_cart' => 'session_cart_mismatch',
            'customer' => 'customer_mismatch',
            'secure_key' => 'secure_key_mismatch',
            'address' => 'address_missing',
            'currency' => 'currency_not_allowed',
            'state' => 'order_state_invalid',
        );
        foreach ($failures as $guard => $failure) {
            if (empty($fresh['guards'][$guard])) {
                return array('reason' => $failure, 'facts' => $facts);
            }
        }

        // Rule changes are only measured for a cart every guard accepted, so this cannot come before the guards.
        $invalidRule = (int) $fresh['invalid_rule'];
        if ($invalidRule > 0 || $fresh['rules_before'] !== $fresh['rules_after'] || $minor !== (int) $fresh['minor_after']) {
            $facts += array('rules_before' => $fresh['rules_before'], 'rules_after' => $fresh['rules_after'], 'minor_before' => $minor, 'minor_after' => (int) $fresh['minor_after']);
            if ($invalidRule > 0) {
                $facts['invalid_rule'] = $invalidRule;
            }

            return array('reason' => 'cart_rule_invalid', 'facts' => $facts);
        }

        return $reason === null ? null : array('reason' => $reason, 'facts' => $facts);
    }

    public static function notice(string $msg, string $to = self::TO_CART, string $ref = ''): array
    {
        $info = array(self::M_ALREADY, self::M_ALREADY_CHECK, self::M_PLACED_RECEIVED);

        return self::make($to, in_array($msg, $info, true) ? 'info' : 'error', $msg, $ref, 0, array());
    }

    public static function confirmation(int $cart, int $order, string $ref, bool $track, array $logs = array()): array
    {
        $outcome = self::make(self::TO_CONFIRMATION, 'info', '', $ref, $cart, $logs);
        $outcome['order'] = $order;
        $outcome['track'] = $track;

        return $outcome;
    }

    /**
     * @param array $facts facts() of the cart, which has an order or the reference
     * @param string $paid paidSummary() of the verify response, PAID_UNKNOWN when none
     */
    public static function placedCart(array $facts, string $ref, string $paid): array
    {
        $cart = (int) $facts['cart'];

        if (!empty($facts['ref_found'])) {
            if (self::isOwner($facts)) {
                return self::confirmation($cart, (int) $facts['ref_order'], $ref, false);
            }

            return self::notice(empty($facts['is_error']) ? self::M_ALREADY : self::M_ALREADY_CHECK, self::TO_HOME, $ref);
        }

        $partial = self::partialOrderId($facts);
        if ($partial > 0) {
            return self::anomaly(array('partial_order'), $ref, $cart, self::placedFacts($facts, $paid), $partial);
        }

        return self::row(self::TO_HOME, 'info', self::M_PLACED_RECEIVED, $ref, $cart, 'PAYMENT_ON_PLACED_CART', self::placedFacts($facts, $paid), 'check before refunding or attaching');
    }

    /**
     * @param array|null $facts facts() when the cart already has orders
     * @param bool $legacy the reference is an unsigned one: the dedup needle is per cart, see needle()
     */
    public static function maybePaid(string $ref, int $cart, $http, $errno, string $status, string $paid, ?array $facts, bool $legacy = false): array
    {
        $pairs = array('http' => (int) $http, 'errno' => (int) $errno, 'status' => $status, 'paid' => $paid);
        if ($facts !== null) {
            $pairs += self::placedFacts($facts, $paid);
        }

        return self::row(
            $facts !== null ? self::TO_HOME : self::TO_CART,
            'error',
            self::M_MAYBE,
            $ref,
            $cart,
            'MAYBE_PAID',
            $pairs,
            'look this reference up in Paystack and check cart ' . $cart . ' for an order before refunding or fulfilling',
            null,
            $legacy
        );
    }

    public static function keyRejected(string $ref, int $cart, $http, bool $legacy = false): array
    {
        return self::row(
            self::TO_CART,
            'error',
            self::M_MAYBE,
            $ref,
            $cart,
            'KEY_REJECTED',
            array('http' => (int) $http),
            'Paystack rejected the secret key: check the keys (Paystack is hidden at checkout for 10 minutes), then look this reference up in Paystack and check cart ' . $cart . ' for an order before refunding',
            null,
            $legacy
        );
    }

    /**
     * @param array|null $facts facts() when the cart already has orders, which another request may still be completing
     */
    public static function pendingOrder(string $ref, int $cart, string $paid, ?array $facts = null): array
    {
        $pairs = array('reason' => 'cart_busy', 'paid' => $paid);
        if ($facts !== null) {
            $pairs += self::placedFacts($facts, $paid);
        }

        return self::row(self::TO_CART, 'error', self::M_PROCESSING, $ref, $cart, 'PAID_PENDING_ORDER', $pairs, 'another request holds cart ' . $cart . '; check it for an order before creating one or refunding');
    }

    /**
     * @param array $facts paid, and optionally customer, due_minor, iso and any other facts to show
     * @param bool $amountChecked true when the paid amount was already compared with the cart total
     * @param bool $legacy the reference is an unsigned one: the dedup needle is per cart, see needle()
     */
    public static function noOrder(string $reason, string $ref, int $cart, array $facts, bool $amountChecked = false, bool $legacy = false): array
    {
        $unchecked = !$amountChecked && in_array($reason, self::UNCHECKED_REASONS, true);
        $pairs = array('reason' => $reason, 'paid' => isset($facts['paid']) ? $facts['paid'] : self::PAID_UNKNOWN);
        if ($unchecked) {
            $pairs['amount'] = 'unchecked';
        }
        foreach ($facts as $key => $value) {
            if (!isset($pairs[$key])) {
                $pairs[$key] = $value;
            }
        }

        if (self::isMismatch($reason)) {
            return self::row(self::TO_CART, 'error', self::M_MISMATCH, $ref, $cart, 'PAYMENT_MISMATCH', $pairs, 'paid and due differ; the cart may have changed after payment (voucher expired or automatic discount applied): check cart ' . $cart . ' for an order paid with ' . $ref . ' first; if none, create the order for the paid amount or refund ' . $ref, null, $legacy);
        }

        if ($unchecked) {
            $action = $reason === 'cart_not_found'
                ? 'cart ' . $cart . ' no longer exists: look ' . $ref . ' up in Paystack, then refund it or create the order manually for the paid amount'
                : 'check cart ' . $cart . ' for a later order, then compare paid with cart ' . $cart . '\'s total before creating an order';

            return self::row(self::TO_CART, 'error', self::M_MAYBE, $ref, $cart, 'PAID_NO_ORDER', $pairs, $action, $reason, $legacy);
        }

        return self::row(self::TO_CART, 'error', self::M_PAID_NO_ORDER, $ref, $cart, 'PAID_NO_ORDER', $pairs, 'check cart ' . $cart . ' for a later order before creating one or refunding', $reason, $legacy);
    }

    /**
     * @param string[] $reasons
     * @param array $pairs facts to append to the line
     */
    public static function anomaly(array $reasons, string $ref, int $cart, array $pairs, int $order): array
    {
        $reason = implode(',', $reasons);
        $pairs = array('reason' => $reason, 'order' => $order) + $pairs;

        return self::row(self::TO_HOME, 'info', self::M_PLACED_RECEIVED, $ref, $cart, 'ORDER_ANOMALY', $pairs, 'check the order against Paystack reference ' . $ref . ' before shipping', $reason);
    }

    /**
     * @param array $made made(): order, is_error, due_minor (sum over the cart's distinct orders), orders (count) and read_ok
     */
    public static function created(int $cart, string $ref, array $made, int $expectedMinor, string $paid): array
    {
        $order = (int) $made['order'];
        $reasons = array();
        $pairs = array('paid' => $paid);

        if (empty($made['read_ok'])) {
            $reasons[] = 'rows_unreadable';
        } else {
            $pairs['due_minor'] = (int) $made['due_minor'];
            // Each order's total is rounded on its own, so the sum may differ from the cart total by a minor unit per order.
            $tolerance = max(1, (int) $made['orders']);
            if ((int) $made['due_minor'] > $expectedMinor + $tolerance) {
                $reasons[] = 'underpaid';
            }
            // An order total below what was paid leaves the customer owed the difference.
            if ((int) $made['due_minor'] < $expectedMinor - $tolerance) {
                $reasons[] = 'overpaid';
            }
            if (!empty($made['is_error'])) {
                $reasons[] = 'error_state';
            }
        }

        $pairs['expected_minor'] = $expectedMinor;
        $logs = $reasons ? self::anomaly($reasons, $ref, $cart, $pairs, $order)['logs'] : array();

        return self::confirmation($cart, $order, $ref, true, $logs);
    }

    /**
     * Classifies the cart after the order step threw or the request ended during it.
     *
     * @param array $facts facts() of the cart, read after the failure
     * @param string $reason logged when the reference is already on an order
     * @param string $noOrderReason logged when the cart has no order
     * @param bool $amountChecked true when the failure came after the paid amount was compared with the cart total
     */
    public static function afterFailure(array $facts, string $ref, string $paid, string $reason, string $noOrderReason = 'order_creation_failed', bool $amountChecked = false): array
    {
        $cart = (int) $facts['cart'];

        if (empty($facts['read_ok'])) {
            return self::noOrder('rows_unreadable', $ref, $cart, array('paid' => $paid), $amountChecked);
        }
        if (!empty($facts['ref_found'])) {
            $outcome = self::anomaly(array($reason), $ref, $cart, self::placedFacts($facts, $paid), (int) $facts['ref_order']);
            if (self::isOwner($facts)) {
                $outcome['to'] = self::TO_CONFIRMATION;
                $outcome['order'] = (int) $facts['ref_order'];
                $outcome['track'] = true;
            }

            return $outcome;
        }
        if ($facts['orders']) {
            return self::placedCart($facts, $ref, $paid);
        }

        return self::noOrder($noOrderReason, $ref, $cart, array('paid' => $paid));
    }

    private static function isOwner(array $facts): bool
    {
        $viewer = (int) $facts['viewer'];

        return $viewer > 0 && $viewer === (int) $facts['ref_customer'];
    }

    private static function placedFacts(array $facts, string $paid): array
    {
        $ids = array();
        $modules = array();
        $states = array();
        foreach ($facts['orders'] as $order) {
            $ids[] = (int) $order['id'];
            $modules[] = self::clean($order['module']);
            $states[] = (int) $order['state'];
        }
        $payments = array();
        foreach ($facts['payments'] as $payment) {
            $payments[] = self::clean($payment['amount']) . ':' . ($payment['txn'] === '' ? '-' : self::clean($payment['txn']));
        }

        return array(
            'paid' => $paid,
            'orders' => implode(',', $ids),
            'modules' => implode(',', $modules),
            'states' => implode(',', $states),
            'due_minor' => (int) $facts['due_minor'],
            'iso' => $facts['iso'],
            'payments' => $payments ? implode(',', $payments) : '-',
        );
    }

    private static function make(string $to, string $level, string $msg, string $ref, int $cart, array $logs): array
    {
        return array(
            'to' => $to,
            'level' => $level,
            'msg' => $msg,
            'ref' => $ref,
            'cart' => $cart,
            'order' => 0,
            'track' => false,
            'logs' => $logs,
        );
    }

    private static function row(string $to, string $level, string $msg, string $ref, int $cart, string $tag, array $facts, string $action, ?string $reason = null, bool $perCart = false): array
    {
        $line = self::line($tag, $ref, $cart, $facts, $action, $perCart);

        return self::make($to, $level, $msg, $ref, $cart, array(self::entry($line, $cart, $ref, $tag, $reason, $perCart)));
    }

    private static function entry(string $line, int $cart, string $ref, string $tag, ?string $reason = null, bool $perCart = false): array
    {
        return array(
            'line' => $line,
            'sev' => self::SEVERITY,
            'needle' => self::needle($tag, $ref, $cart, $reason, $perCart),
            'cart' => $cart,
        );
    }

    private static function field($data, string $name): string
    {
        if (!is_object($data) || !isset($data->$name) || !is_scalar($data->$name)) {
            return 'n/a';
        }

        return self::clean((string) $data->$name);
    }

    /**
     * @param mixed $value
     */
    private static function clean($value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.:=,\/-]/', '?', (string) $value), 0, 200);
    }
}

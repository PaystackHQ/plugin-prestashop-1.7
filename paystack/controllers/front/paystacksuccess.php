<?php
/*
* 2007-2015 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author PrestaShop SA <contact@prestashop.com>
*  @copyright  2007-2015 PrestaShop SA
*  @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

/**
 * @since 1.5.0
 */

if (PHP_VERSION_ID >= 70100) {
    require_once dirname(__FILE__) . '/../../classes/PaystackTransactionValidator.php';
    require_once dirname(__FILE__) . '/../../classes/PaystackReference.php';
    require_once dirname(__FILE__) . '/../../classes/PaystackConfig.php';
    require_once dirname(__FILE__) . '/../../classes/PaystackOutcome.php';
    require_once dirname(__FILE__) . '/../../classes/PaystackPorts.php';
    require_once dirname(__FILE__) . '/../../classes/PaystackFlow.php';
}
include_once dirname(__FILE__) . "/class-paystack-plugin-tracker.php";

class PaystackPaystacksuccessModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        if (PHP_VERSION_ID < 70100) {
            $this->errors[] = $this->module->getTranslator()->trans('We could not confirm a payment for this order. If you were charged, do not pay again: contact the shop.', array(), 'Modules.Paystack.Shop');
            $this->redirectWithNotifications($this->context->link->getPageLink('cart', true, null, array('action' => 'show')));
            exit;
        }

        PaystackFlow::run(Tools::getValue('reference'), new PaystackSuccessPorts($this, $this->context));
    }

    // redirectWithNotifications() is protected in some PrestaShop 1.7 releases, and the ports adapter is another class.
    public function paystackRedirect($url)
    {
        $this->redirectWithNotifications($url);
    }

    // One literal trans() per message; %reference% is substituted afterwards so a fallback translator cannot leave it in.
    public function paystackMessage($msg, $ref)
    {
        switch ($msg) {
            case PaystackOutcome::M_NOT_CONFIRMED_REF:
                $text = $this->module->getTranslator()->trans('We could not confirm a payment for reference %reference%. If you were charged, do not pay again: contact the shop quoting this reference.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_MAYBE:
                $text = $this->module->getTranslator()->trans('We could not confirm your payment yet. Do not pay again: contact the shop quoting reference %reference% so they can check it.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_PAID_NO_ORDER:
                $text = $this->module->getTranslator()->trans('Your payment was received but we could not complete your order. Do not pay again: contact the shop quoting reference %reference%.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_PROCESSING:
                $text = $this->module->getTranslator()->trans('Your payment is being processed. Do not pay again: check your order history in a few minutes, or contact the shop quoting reference %reference%.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_ALREADY:
                $text = $this->module->getTranslator()->trans('This payment has already been processed. Check your email for the order confirmation.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_ALREADY_CHECK:
                $text = $this->module->getTranslator()->trans('This payment has already been processed. Contact the shop quoting reference %reference% for the status of your order.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_PLACED_RECEIVED:
                $text = $this->module->getTranslator()->trans('Your payment (reference %reference%) was received. Contact the shop quoting this reference if you have any question about your order.', array(), 'Modules.Paystack.Shop');
                break;
            case PaystackOutcome::M_MISMATCH:
                $text = $this->module->getTranslator()->trans('We could not complete your order with this payment. Do not pay again: contact the shop quoting reference %reference%.', array(), 'Modules.Paystack.Shop');
                break;
            default:
                $text = $this->module->getTranslator()->trans('We could not confirm a payment for this order. If you were charged, do not pay again: contact the shop.', array(), 'Modules.Paystack.Shop');
                break;
        }

        return strtr($text, array('%reference%' => $ref));
    }
}

// Declared conditionally: on PHP < 7.1 PaystackPorts is never loaded, and an unconditional "implements" would fatal.
if (PHP_VERSION_ID >= 70100) {
    class PaystackSuccessPorts implements PaystackPorts
    {
        private $controller;
        private $context;
        private $lockName = '';
        private $armed = false;
        private $attemptCartId = 0;
        private $attemptRef = '';
        private $attemptPaid = '';

        // Controller::$context is protected, so it is handed in.
        public function __construct($controller, $context)
        {
            $this->controller = $controller;
            $this->context = $context;
        }

        public function signedCart($ref)
        {
            return PaystackReference::cartFor($ref);
        }

        public function legacyCart($ref)
        {
            return PaystackReference::parseLegacy($ref);
        }

        public function sessionCartId()
        {
            $cart = $this->context->cart;

            return Validate::isLoadedObject($cart) ? (int)$cart->id : 0;
        }

        public function sessionCart()
        {
            $cart = $this->context->cart;
            if (!Validate::isLoadedObject($cart)) {
                return array('iso' => '', 'minor' => 0);
            }
            $currency = new Currency((int)$cart->id_currency);

            return array(
                'iso' => (string)$currency->iso_code,
                'minor' => PaystackTransactionValidator::toMinorUnits((float)$cart->getOrderTotal(true, Cart::BOTH)),
            );
        }

        public function legacyWindowOpen()
        {
            $since = (int)Configuration::get('PAYSTACK_SIGNED_SINCE');
            if ($since === 0) {
                // Reached only for the session cart, so the window opens for a shop whose checkout never issued a signed reference.
                Configuration::updateGlobalValue('PAYSTACK_SIGNED_SINCE', time());

                return true;
            }

            return PaystackOutcome::legacyWindowOpen($since, time());
        }

        public function rowsFor($cart, $ref)
        {
            $db = Db::getInstance();
            $orders = $db->executeS(
                'SELECT id_order, id_customer, id_currency, reference, current_state, module, total_paid_tax_incl FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart = ' . (int)$cart,
                true,
                false
            );

            $references = array();
            foreach (is_array($orders) ? $orders : array() as $order) {
                $references[] = '\'' . pSQL($order['reference']) . '\'';
            }
            $payments = array();
            if ($references) {
                $payments = $db->executeS(
                    'SELECT id_order_payment, order_reference, amount, transaction_id FROM ' . _DB_PREFIX_ . 'order_payment WHERE order_reference IN (' . implode(',', $references) . ')',
                    true,
                    false
                );
            }

            $readOk = is_array($orders) && is_array($payments);
            $iso = '';
            if ($readOk && $orders) {
                $currency = new Currency((int)$orders[0]['id_currency']);
                $iso = (string)$currency->iso_code;
            }
            $customer = $this->context->customer;

            return PaystackOutcome::facts(
                (int)$cart,
                (string)$ref,
                $customer ? (int)$customer->id : 0,
                (int)Configuration::get('PS_OS_ERROR'),
                $readOk ? $orders : array(),
                $readOk ? $payments : array(),
                $iso,
                $readOk
            );
        }

        public function verify($ref)
        {
            $result = array('response' => null, 'http' => 0, 'errno' => 0);

            $key = PaystackConfig::secretKey();
            if ($key === '') {
                return $result;
            }

            $ch = curl_init('https://api.paystack.co/transaction/verify/' . rawurlencode($ref));
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $key),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false,
            ));
            $body = curl_exec($ch);
            $result['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $result['errno'] = (int)curl_errno($ch);
            // curl_close() is a no-op since PHP 8.0 and deprecated from 8.5.
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            $http = $result['http'];
            if ($body === false || ($http !== 200 && ($http < 400 || $http >= 500))) {
                return $result;
            }
            $decoded = json_decode($body);
            $result['response'] = is_object($decoded) ? $decoded : null;

            return $result;
        }

        public function halt($seconds)
        {
            try {
                $key = PaystackConfig::secretKey();
                // Every rejected verify would otherwise rewrite the shared config row while a halt is still running.
                if (PaystackConfig::isHalted((string)Configuration::get('PAYSTACK_HALT_UNTIL'), $key, time() + 60)) {
                    return;
                }
                Configuration::updateGlobalValue('PAYSTACK_HALT_UNTIL', PaystackConfig::haltValue(time() + (int)$seconds, $key));
            } catch (\Throwable $e) {
            }
        }

        public function lock($cart, $waitSeconds)
        {
            $name = $this->lockNameFor('pstk_', $cart);
            $result = $this->dbGetLock($name, $waitSeconds);
            if (PaystackOutcome::lockResult($result) === PaystackOutcome::LOCK_ACQUIRED) {
                $this->lockName = $name;
            }

            return $result;
        }

        public function unlock()
        {
            if ($this->lockName === '') {
                return;
            }
            $name = $this->lockName;
            $this->lockName = '';
            $this->dbReleaseLock($name);
        }

        public function armShutdown($cart, $ref, $paid)
        {
            $this->attemptCartId = (int)$cart;
            $this->attemptRef = (string)$ref;
            $this->attemptPaid = (string)$paid;
            if (!$this->armed) {
                $this->armed = true;
                register_shutdown_function(array($this, 'onShutdown'));
            }
        }

        public function disarmShutdown()
        {
            $this->attemptCartId = 0;
        }

        public function onShutdown()
        {
            if ($this->attemptCartId) {
                $cart = $this->attemptCartId;
                $this->attemptCartId = 0;
                try {
                    PaystackFlow::shutdown($this->attemptRef, $cart, $this->attemptPaid, $this);
                } catch (\Throwable $e) {
                }
            }
            $this->unlock();
        }

        public function freshCart($cartId)
        {
            $cartId = (int)$cartId;
            $this->clearCaches($cartId);
            $fresh = new Cart($cartId);
            $result = array(
                'loaded' => false,
                'iso' => '',
                'id_currency' => 0,
                'secure_key' => '',
                'customer' => 0,
                'minor_before' => 0,
                'minor_after' => 0,
                'rules_before' => '',
                'rules_after' => '',
                'invalid_rule' => 0,
                'guards' => array(),
            );
            if (!Validate::isLoadedObject($fresh)) {
                return $result;
            }

            $customerId = (int)$fresh->id_customer;
            $customer = new Customer($customerId);
            $sessionCustomerId = $this->context->customer ? (int)$this->context->customer->id : 0;
            $currency = new Currency((int)$fresh->id_currency);
            $guards = array(
                'session_cart' => $this->sessionCartId() === $cartId,
                'customer' => $customerId > 0 && $customerId === $sessionCustomerId && Validate::isLoadedObject($customer),
                'secure_key' => (string)$fresh->secure_key === (string)$customer->secure_key,
                'address' => (int)$fresh->id_address_delivery !== 0 && (int)$fresh->id_address_invoice !== 0,
                'currency' => (bool)$this->controller->module->checkCurrency($fresh),
                'state' => PaystackConfig::paidStateUsable(new OrderState((int)Configuration::get('PS_OS_PAYSTACK'))),
            );

            // Revalidating the rules touches the cart, so it only runs for a cart every guard accepted.
            $rules = $this->cartRuleFacts($fresh, !in_array(false, $guards, true));

            return array(
                'loaded' => true,
                'iso' => (string)$currency->iso_code,
                'id_currency' => (int)$fresh->id_currency,
                'secure_key' => (string)$customer->secure_key,
                'customer' => $customerId,
                'guards' => $guards,
            ) + $rules;
        }

        public function createOrder($cart, $ref, $minor, $idCurrency, $secureKey)
        {
            $module = $this->controller->module;

            $module->validateOrder(
                (int)$cart,
                (int)Configuration::get('PS_OS_PAYSTACK'),
                $minor / 100,
                $module->displayName,
                'Paystack Reference: ' . $ref,
                array('transaction_id' => $ref),
                (int)$idCurrency,
                false,
                (string)$secureKey
            );

            $orderId = (int)$module->currentOrder;
            if ($orderId <= 0) {
                throw new \RuntimeException('validateOrder returned without creating an order');
            }

            return $orderId;
        }

        public function log($line, $severity, $needle, $cart)
        {
            // Concurrent unlocked outcomes for one cart would all miss each other's row, so check and insert share a short lock.
            $name = $this->lockNameFor('pstklog_', $cart);
            $held = PaystackOutcome::lockResult($this->dbGetLock($name, 2)) === PaystackOutcome::LOCK_ACQUIRED;

            try {
                try {
                    // The floor is computed here: id_log is unsigned, so MAX(id_log) - 10000 errors on a young log table.
                    $max = (int)Db::getInstance()->getValue('SELECT MAX(id_log) FROM ' . _DB_PREFIX_ . 'log', false);
                    $seen = Db::getInstance()->getValue(
                        'SELECT 1 FROM ' . _DB_PREFIX_ . 'log WHERE id_log > ' . max(0, $max - 10000) . ' AND object_type = \'Cart\' AND object_id = ' . (int)$cart . ' AND INSTR(message, \'' . pSQL($needle) . '\') > 0',
                        false
                    );
                } catch (\Throwable $e) {
                    $seen = false;
                }
                if (!$seen) {
                    try {
                        PrestaShopLogger::addLog(str_replace(array('<', '>', '{', '}'), '', $line), (int)$severity, null, 'Cart', (int)$cart, true);
                    } catch (\Throwable $e) {
                    }
                }
            } finally {
                if ($held) {
                    $this->dbReleaseLock($name);
                }
            }
        }

        public function respond($outcome)
        {
            $controller = $this->controller;

            if ($outcome['to'] === PaystackOutcome::TO_CONFIRMATION) {
                if ($outcome['track']) {
                    $this->trackSuccess($outcome['ref']);
                }
                $key = (string)Db::getInstance()->getValue('SELECT secure_key FROM ' . _DB_PREFIX_ . 'orders WHERE id_order = ' . (int)$outcome['order'], false);
                Tools::redirect('index.php?controller=order-confirmation&id_cart=' . (int)$outcome['cart'] . '&id_module=' . (int)$controller->module->id . '&id_order=' . (int)$outcome['order'] . '&key=' . rawurlencode($key) . '&reference=' . rawurlencode($outcome['ref']));
                exit;
            }

            $text = $controller->paystackMessage($outcome['msg'], $outcome['ref']);
            if ($outcome['level'] === 'info') {
                $controller->info[] = $text;
            } else {
                $controller->errors[] = $text;
            }
            $page = $outcome['to'] === PaystackOutcome::TO_HOME ? $this->context->link->getPageLink('index', true) : $this->context->link->getPageLink('cart', true, null, array('action' => 'show'));
            $controller->paystackRedirect($page);
            exit;
        }

        // A failed query reads as null, which lockResult() classes as an error.
        private function dbGetLock($name, $waitSeconds)
        {
            try {
                return Db::getInstance()->getValue("SELECT GET_LOCK('" . $name . "', " . (int)$waitSeconds . ')', false);
            } catch (\Throwable $e) {
                return null;
            }
        }

        private function dbReleaseLock($name)
        {
            try {
                Db::getInstance()->getValue("SELECT RELEASE_LOCK('" . $name . "')", false);
            } catch (\Throwable $e) {
            }
        }

        private function lockNameFor($prefix, $cart)
        {
            return $prefix . substr(hash_hmac('sha256', _DB_NAME_ . _DB_PREFIX_, _COOKIE_KEY_), 0, 12) . '_' . (int)$cart;
        }

        private function clearCaches($cartId)
        {
            if (method_exists('Cache', 'clear')) {
                Cache::clear();
            } else {
                foreach (array('objectmodel_Cart_' . $cartId . '_*', 'Cart::getCartRules_' . $cartId . '-*', 'Cart::getOrderedCartRulesIds_' . $cartId . '-*', 'getContextualValue_*', 'getPackageShippingCost_' . $cartId . '_*') as $pattern) {
                    Cache::clean($pattern);
                }
            }
            if (method_exists('Cart', 'resetStaticCache')) {
                Cart::resetStaticCache();
            }
            if (method_exists('CartRule', 'resetStaticCache')) {
                CartRule::resetStaticCache();
            }
        }

        // Mirrors the revalidation in PaymentModule::validateOrder(), which redirects for an invalid rule that has a code
        // (inviting a second payment) and withdraws and logs one without. A changed rule set or total counts as invalid.
        // FrontController::init already ran autoRemoveFromCart/autoAddToCart, so a rule that lapsed earlier is not seen as a change here.
        private function cartRuleFacts($fresh, $revalidate)
        {
            $context = $this->context;
            $sessionCart = $context->cart;
            $context->cart = $fresh;
            try {
                if (method_exists('CartRule', 'cleanCache')) {
                    CartRule::cleanCache();
                }
                $idsBefore = $this->cartRuleIds($fresh);
                $minorBefore = PaystackTransactionValidator::toMinorUnits((float)$fresh->getOrderTotal(true, Cart::BOTH));
                $facts = array('minor_before' => $minorBefore, 'minor_after' => $minorBefore, 'rules_before' => implode(',', $idsBefore), 'rules_after' => implode(',', $idsBefore), 'invalid_rule' => 0);
                if (!$revalidate) {
                    return $facts;
                }

                foreach ($fresh->getCartRules(CartRule::FILTER_ACTION_ALL, false) as $row) {
                    $rule = new CartRule((int)$row['obj']->id);
                    // checkValidity() returns an error text for an invalid rule and null or false for a valid one.
                    if (Validate::isLoadedObject($rule) && $rule->checkValidity($context, true, true)) {
                        $facts['invalid_rule'] = (int)$rule->id;

                        return $facts;
                    }
                }

                $this->clearCaches((int)$fresh->id);
                $facts['rules_after'] = implode(',', $this->cartRuleIds($fresh));
                $facts['minor_after'] = PaystackTransactionValidator::toMinorUnits((float)$fresh->getOrderTotal(true, Cart::BOTH));

                return $facts;
            } finally {
                $context->cart = $sessionCart;
            }
        }

        private function cartRuleIds($cart)
        {
            $ids = array();
            foreach ($cart->getCartRules(CartRule::FILTER_ACTION_ALL, false) as $row) {
                $ids[] = (int)$row['obj']->id;
            }
            sort($ids);

            return $ids;
        }

        private function trackSuccess($reference)
        {
            try {
                $tracker = new presta_1_7_paystack_plugin_tracker('presta-1.7', PaystackConfig::publicKey());
                $tracker->log_transaction_success($reference);
            } catch (\Throwable $e) {
            }
        }
    }
}

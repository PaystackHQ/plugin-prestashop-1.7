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

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_')) {
    exit;
}

if (PHP_VERSION_ID >= 70100) {
    require_once dirname(__FILE__) . '/classes/PaystackTransactionValidator.php';
    require_once dirname(__FILE__) . '/classes/PaystackReference.php';
    require_once dirname(__FILE__) . '/classes/PaystackConfig.php';
}

class Paystack extends PaymentModule
{
    private $_html = '';
    private $_postErrors = array();

    public $details;
    public $owner;
    public $address;
    public $extra_mail_vars;
    public $is_eu_compatible;
    public $fields_form;

    public function __construct()
    {
        $this->name = 'paystack';
        $this->tab = 'payments_gateways';
        $this->version = '1.3.3';
        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
        $this->author = 'Paystack';
        $this->controllers = array('payment', 'validation');
        $this->is_eu_compatible = 0;
        $this->module_key = '7bd648045911885fe8a9a3c6f550d76e';

        $this->currencies = true;
        $this->currencies_mode = 'checkbox';

        $config = Configuration::getMultiple(array('PAYSTACK_TEST_SECRETKEY', 'PAYSTACK_TEST_PUBLICKEY', 'PAYSTACK_LIVE_SECRETKEY', 'PAYSTACK_LIVE_PUBLICKEY', 'PAYSTACK_MODE'));

        $this->bootstrap = true;
        parent::__construct();

        $this->displayName = $this->trans('Paystack', array(), 'Modules.Paystack.Admin');
        $this->description = $this->trans('Accept payments for your products via Paystack transfer.', array(), 'Modules.Paystack.Admin');
        $this->confirmUninstall = $this->trans('Are you sure about removing these details?', array(), 'Modules.Paystack.Admin');

        if (!isset($this->owner) || !isset($this->details) || !isset($this->address)) {
            $this->warning = $this->trans('Account owner and account details must be configured before using this module.', array(), 'Modules.Paystack.Admin');
        }
        if (!count(Currency::checkPaymentCurrencies($this->id))) {
            $this->warning = $this->trans('No currency has been set for this module.', array(), 'Modules.Paystack.Admin');
        }

        $this->extra_mail_vars = array(
            '{paystack_owner}' => Configuration::get('PAYSTACK_USERNAME'),
            '{paystack_details}' => nl2br(Configuration::get('PAYSTACK_DETAILS')),
            //'{paystack_address}' => nl2br(Configuration::get('PAYSTACK_ADDRESS'))
        );
    }

    public function install()
    {
        if (!parent::install() || !$this->registerHook('displayPaymentReturn') || !$this->registerHook('paymentOptions') || !$this->registerHook('displayHeader')) {
            return false;
        }

        // TODO : Cek insert new state, Custom CSS
        $newState = new OrderState();

        $newState->send_email = true;
        $newState->module_name = $this->name;
        $newState->invoice = true;
        $newState->color = "#04b404";
        $newState->unremovable = false;
        $newState->logable = true;
        $newState->delivery = false;
        $newState->hidden = false;
        $newState->shipped = false;
        $newState->paid = true;

        $languages = Language::getLanguages(true);
        foreach ($languages as $lang) {
            if ($lang['iso_code'] == 'id') {
                $newState->name[(int)$lang['id_lang']] = 'Menunggu pembayaran via Paystack';
            } else {
                $newState->name[(int)$lang['id_lang']] = 'Payment successful';
            }
            $newState->template = "paystack";
        }

        if ($newState->add()) {
            Configuration::updateValue('PS_OS_PAYSTACK', $newState->id);
            copy(dirname(__FILE__) . '/logo.png', _PS_IMG_DIR_ . 'tmp/order_state_mini_' . (int)$newState->id . '_1.png');
        } else {
            return false;
        }

        // A fresh install never issued an unsigned reference, so 1 (long past) keeps the legacy window closed; 0 would let it open lazily.
        Configuration::updateGlobalValue('PAYSTACK_SIGNED_SINCE', 1);

        return true;
    }

    public function uninstall()
    {
        Configuration::deleteByName('PAYSTACK_SIGNED_SINCE');
        Configuration::deleteByName('PAYSTACK_HALT_UNTIL');
        Configuration::deleteByName('PAYSTACK_MODE');

        if (
            !Configuration::deleteByName('PAYSTACK_TEST_SECRETKEY')
            || !Configuration::deleteByName('PAYSTACK_TEST_PUBLICKEY')
            || !Configuration::deleteByName('PAYSTACK_LIVE_PUBLICKEY')
            || !Configuration::deleteByName('PAYSTACK_LIVE_SECRETKEY')
            || !parent::uninstall()
        ) {
            return false;
        }
        return true;
    }

    protected function _postProcess()
    {
        if (Tools::isSubmit('btnSubmit')) {
            $rejected = false;
            $current = PHP_VERSION_ID >= 70100 ? array(PaystackConfig::isTestMode(), PaystackConfig::secretKey()) : null;
            foreach (array('PAYSTACK_TEST_SECRETKEY', 'PAYSTACK_TEST_PUBLICKEY', 'PAYSTACK_LIVE_SECRETKEY', 'PAYSTACK_LIVE_PUBLICKEY') as $field) {
                $value = (string)Tools::getValue($field);
                if (PHP_VERSION_ID >= 70100 && !PaystackConfig::fieldPrefixValid($field, $value)) {
                    $rejected = true;
                    $this->_html .= $this->displayError($this->keyPrefixError($field, PaystackConfig::prefixFor($field)));
                    continue;
                }
                Configuration::updateValue($field, $value);
            }
            Configuration::updateValue('PAYSTACK_MODE', Tools::getValue('PAYSTACK_MODE'));
            if ($current !== null && PaystackConfig::haltClearedBySave($current[0], $current[1], PaystackConfig::isTestMode(), PaystackConfig::secretKey())) {
                Configuration::deleteByName('PAYSTACK_HALT_UNTIL');
            }
            if ($rejected) {
                return;
            }
        }
        $this->_html .= $this->displayConfirmation($this->trans('Settings updated', array(), 'Admin.Global'));
    }

    // One literal trans() per field so the translation extractor sees every text.
    private function keyPrefixError($field, $prefix)
    {
        switch ($field) {
            case 'PAYSTACK_TEST_SECRETKEY':
                $text = $this->trans('The Test Secret key was not saved: it must start with %prefix%.', array(), 'Modules.Paystack.Admin');
                break;
            case 'PAYSTACK_TEST_PUBLICKEY':
                $text = $this->trans('The Test Public key was not saved: it must start with %prefix%.', array(), 'Modules.Paystack.Admin');
                break;
            case 'PAYSTACK_LIVE_SECRETKEY':
                $text = $this->trans('The Live Secret key was not saved: it must start with %prefix%.', array(), 'Modules.Paystack.Admin');
                break;
            default:
                $text = $this->trans('The Live Public key was not saved: it must start with %prefix%.', array(), 'Modules.Paystack.Admin');
                break;
        }

        return strtr($text, array('%prefix%' => $prefix));
    }

    // One literal trans() per reason so the translation extractor sees every text.
    private function unavailableWarning()
    {
        if (PHP_VERSION_ID < 70100) {
            return $this->trans('Paystack is hidden at checkout: this module needs PHP 7.1 or newer.', array(), 'Modules.Paystack.Admin');
        }
        switch (PaystackConfig::unavailableReason()) {
            case 'keys_missing':
                return $this->trans('Paystack is hidden at checkout: the public and secret key for the selected mode are not both set.', array(), 'Modules.Paystack.Admin');
            case 'key_mismatch':
                return $this->trans('Paystack is hidden at checkout: the saved keys do not match the selected mode (test keys start with pk_test_ and sk_test_, live keys with pk_live_ and sk_live_).', array(), 'Modules.Paystack.Admin');
            case 'halted':
                return $this->trans('Paystack is hidden at checkout for a few minutes because Paystack rejected the secret key. Check that the keys are correct and the live or test mode is right.', array(), 'Modules.Paystack.Admin');
        }
        if (!PaystackConfig::paidStateUsable(new OrderState((int)Configuration::get('PS_OS_PAYSTACK')))) {
            return $this->trans('Paystack is hidden at checkout: its "Payment successful" order state is missing or no longer marked as validated (logable). Restore it, or reset the module.', array(), 'Modules.Paystack.Admin');
        }

        return '';
    }

    // Warns only: the payment itself works, but its log rows would be dropped.
    private function logLevelWarning()
    {
        if (PHP_VERSION_ID >= 70100 && PaystackConfig::logRowsDropped((int)Configuration::get('PS_MIN_LOGGER_LEVEL_IN_DB'))) {
            return $this->trans('The shop minimum log severity (Advanced Parameters > Logs) is above 3, so Paystack payment alerts are not recorded. Set it to 3 or lower, or a payment that fails to create an order will leave nothing in the log to follow up.', array(), 'Modules.Paystack.Admin');
        }

        return '';
    }

    private function _displayPaystack()
    {
        return $this->display(__FILE__, 'infos.tpl');
    }

    public function addJsRC($js_uri)
    {
        $this->context->controller->addJS($js_uri);
    }

    public function getContent()
    {
        if (Tools::isSubmit('btnSubmit')) {
            if (!count($this->_postErrors)) {
                $this->_postProcess();
            } else {
                foreach ($this->_postErrors as $err) {
                    $this->_html .= $this->displayError($err);
                }
            }
        } else {
            $this->_html .= '<br />';
        }

        $warning = $this->unavailableWarning();
        if ($warning !== '') {
            $this->_html .= $this->displayWarning($warning);
        }
        $warning = $this->logLevelWarning();
        if ($warning !== '') {
            $this->_html .= $this->displayWarning($warning);
        }
        $this->_html .= $this->_displayPaystack();
        $this->_html .= $this->renderForm();

        return $this->_html;
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active || PHP_VERSION_ID < 70100) {
            return;
        }

        if (!$this->checkCurrency($params['cart'])) {
            return;
        }
        if (!$this->checkCurrencyNGN($params['cart'])) {
            return;
        }
        if (PaystackConfig::unavailableReason() !== null) {
            return;
        }
        // Not getConfigFieldsValues(): it lets request parameters override the stored keys.
        $key = PaystackConfig::publicKey();
        if (!PaystackConfig::paidStateUsable(new OrderState((int)Configuration::get('PS_OS_PAYSTACK')))) {
            return;
        }
        $gateway_chosen = 'none';
        if (Tools::getValue('gateway') == 'paystack') {
            $cart = $this->context->cart;
            $gateway_chosen = 'paystack';
            $customer = new Customer((int)($cart->id_customer));
            $amount = $cart->getOrderTotal(true, Cart::BOTH);
            $currency_order = new Currency($cart->id_currency);
            // Opens the window in which unsigned pre-upgrade references are still honoured, including after a file-copy upgrade.
            if ((int)Configuration::get('PAYSTACK_SIGNED_SINCE') === 0) {
                Configuration::updateGlobalValue('PAYSTACK_SIGNED_SINCE', time());
            }
            $reference = PaystackReference::issue((int)$params['cart']->id);
            $params = array(
                "reference"   => $reference,
                "amount"      => number_format($amount, 2),
                "pcolor"      => '',
                "scolor"      => '',
                "total_amount" => PaystackTransactionValidator::toMinorUnits($amount),
                "key"         => $key,
                "currency"    => $currency_order->iso_code,
                "currencies"  => $this->getCurrency((int)$cart->id_currency),
                "email"       => $customer->email,
            );
            $this->context->smarty->assign(
                array(
                    'gateway_chosen' => 'paystack',
                    'form_url'       => $this->context->link->getModuleLink($this->name, 'paystacksuccess', array(), true),
                )
            );
            $this->context->smarty->assign(
                $params
            );
        }

        $newOption = new PaymentOption();
        $newOption->setCallToActionText($this->trans('Paystack (Debit/credit cards)', array(), 'Modules.Paystack.Shop'))
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true))
            ->setAdditionalInformation($this->context->smarty->fetch('module:paystack/views/templates/hook/intro.tpl'))
            ->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/card-logos.png'))
            ->setInputs(
                array(
                    'wcst_iframe' => array(
                        'name' => 'wcst_iframe',
                        'type' => 'hidden',
                        'value' => '1',
                    )
                )
            );
        if ($gateway_chosen == 'paystack') {
            $newOption->setAdditionalInformation(
                $this->context->smarty->fetch('module:paystack/views/templates/front/embedded.tpl')
            );
        }
        $payment_options = [
            $newOption,
        ];

        return $payment_options;
    }

    public function hookDisplayPaymentReturn($params)
    {
        return $this->hookPaymentReturn($params);
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return;
        }

        $state = $params['order']->getCurrentState();
        $reference = Tools::getValue('reference');
        if ($reference == "" || $reference == NULL) {
            $reference = $params['order']->reference;
        }
        if (in_array(
            $state,
            array(
                Configuration::get('PS_OS_PAYSTACK'),
                Configuration::get('PS_OS_OUTOFSTOCK'),
                Configuration::get('PS_OS_OUTOFSTOCK_UNPAID'),
            )
        )) {
            $paystackOwner = $this->owner;

            $this->smarty->assign(
                array(
                    'shop_name' => $this->context->shop->name,
                    'total' => $this->formatPrice(
                        $params['order']->getOrdersTotalPaid(),
                        (int)$params['order']->id_currency
                    ),
                    'paystackOwner' => $paystackOwner,
                    'status' => 'ok',
                    'reference' => $reference,
                    'contact_url' => $this->context->link->getPageLink('contact', true)
                )
            );
        } else {
            $this->smarty->assign(
                array(
                    'status' => 'failed',
                    'contact_url' => $this->context->link->getPageLink('contact', true),
                )
            );
        }

        return $this->fetch('module:paystack/views/templates/hook/payment_return.tpl');
    }

    // Context::getCurrentLocale() is missing on some 1.7.x releases
    public function formatPrice($amount, $idCurrency)
    {
        $currency = new Currency((int)$idCurrency);
        if (method_exists($this->context, 'getCurrentLocale')) {
            $locale = $this->context->getCurrentLocale();
            if ($locale) {
                return $locale->formatPrice($amount, $currency->iso_code);
            }
        }

        if (method_exists('Tools', 'getContextLocale')) {
            return Tools::getContextLocale($this->context)->formatPrice($amount, $currency->iso_code);
        }
        if (method_exists('Tools', 'displayPrice')) {
            return Tools::displayPrice($amount, $currency);
        }

        return number_format($amount, 2) . ' ' . $currency->iso_code;
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);

        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }
        return false;
    }

    public function checkCurrencyNGN($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        if ($currency_order->iso_code == 'NGN' || $currency_order->iso_code == 'GHS' || $currency_order->iso_code == 'ZAR' || $currency_order->iso_code == 'USD' || $currency_order->iso_code == 'XOF' || $currency_order->iso_code == 'KES' || $currency_order->iso_code == 'EGP') {
            return true;
        }
        return false;
    }

    public function renderForm()
    {
        $fields_form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->trans('User details', array(), 'Modules.Paystack.Admin'),
                    'icon' => 'icon-user'
                ),

                'input' => array(
                    array(
                        'type' => 'switch',
                        'label' => $this->trans('Test Mode', array(), 'Modules.Paystack.Admin'),
                        'name' => 'PAYSTACK_MODE',
                        'is_bool' => true,
                        'required' => true,
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->trans('Test', array(), 'Modules.Paystack.Admin')
                            ), array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->trans('False', array(), 'Modules.Paystack.Admin')
                            )
                        ),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->trans('Test Secret key', array(), 'Modules.Paystack.Admin'),
                        'name' => 'PAYSTACK_TEST_SECRETKEY',

                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->trans('Test Public key', array(), 'Modules.Paystack.Admin'),
                        'name' => 'PAYSTACK_TEST_PUBLICKEY',
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->trans('Live Secret key', array(), 'Modules.Paystack.Admin'),
                        'name' => 'PAYSTACK_LIVE_SECRETKEY',

                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->trans('Live Public key', array(), 'Modules.Paystack.Admin'),
                        'name' => 'PAYSTACK_LIVE_PUBLICKEY',
                    ),
                ),
                'submit' => array(
                    'title' => $this->trans('Save', array(), 'Admin.Actions'),
                )
            ),
        );
        $fields_form_customization = array();

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $lang = new Language((int)Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ?: 0;
        $this->fields_form = array();
        $helper->id = (int)Tools::getValue('id_carrier');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'btnSubmit';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure='
            . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFieldsValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id
        );

        return $helper->generateForm(array($fields_form, $fields_form_customization));
    }

    public function getConfigFieldsValues()
    {
        return array(
            'PAYSTACK_TEST_SECRETKEY' => Tools::getValue('PAYSTACK_TEST_SECRETKEY', Configuration::get('PAYSTACK_TEST_SECRETKEY')),
            'PAYSTACK_TEST_PUBLICKEY' => Tools::getValue('PAYSTACK_TEST_PUBLICKEY', Configuration::get('PAYSTACK_TEST_PUBLICKEY')),
            'PAYSTACK_LIVE_SECRETKEY' => Tools::getValue('PAYSTACK_LIVE_SECRETKEY', Configuration::get('PAYSTACK_LIVE_SECRETKEY')),
            'PAYSTACK_LIVE_PUBLICKEY' => Tools::getValue('PAYSTACK_LIVE_PUBLICKEY', Configuration::get('PAYSTACK_LIVE_PUBLICKEY')),
            'PAYSTACK_MODE' => Tools::getValue('PAYSTACK_MODE', Configuration::get('PAYSTACK_MODE')),
        );
    }
}

<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Paystack $module
 */
function upgrade_module_1_3_4($module)
{
    // Core records 1.3.4 even when this returns false, so these steps run before anything that can fail.
    // Unsigned references issued before the upgrade stay honoured for 7 days from here.
    if ((int)Configuration::get('PAYSTACK_SIGNED_SINCE') === 0) {
        Configuration::updateGlobalValue('PAYSTACK_SIGNED_SINCE', time());
    }
    // Optional: a failure here must not fail the upgrade.
    $module->registerHook('displayPaymentReturn');

    // The package keeps redirect stubs so a file-copy upgrade is safe; a real upgrade removes them.
    foreach (array('validation.php', 'payment.php') as $legacy) {
        $path = _PS_MODULE_DIR_ . $module->name . '/' . $legacy;
        @unlink($path);
        // A pre-1.3.3 script that could be neither overwritten nor removed still creates unpaid orders,
        // and it only refuses to run while the module is off: core's own disable covers the current shop only.
        if (file_exists($path) && strpos((string)@file_get_contents($path), 'validateOrder') !== false) {
            $module->disable(true);
            PrestaShopLogger::addLog('[PAYSTACK_UPGRADE] ' . $legacy . ' could not be removed: delete modules/' . $module->name . '/' . $legacy . ', then enable Paystack', 4);

            return false;
        }
    }

    return true;
}

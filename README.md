# Paystack Gateway for Prestashop 1.7

The Paystack Gateway for Prestashop is a module that allows customers to make payments via their card or bank details using Paystack on [Prestashop](https://www.prestashop.com/)

## Requirements

- PHP with the 17 Dec 2026 security fixes, which include critical flaws in the Apache module (mod_php), MySQL string escaping and shell escaping (CVE-2026-151113, CVE-2026-150630, CVE-2026-151070, CVE-2026-128988; [php.net announcement](https://www.php.net/archive/2026.php#2026-12-17-1), [ChangeLog](https://www.php.net/ChangeLog-8.php)): **8.2.37, 8.3.38, 8.4.29, 8.5.14, 8.6.1 or later**. These releases also include the 19 Nov and 21 Oct 2026 fixes. PHP 8.1 and older no longer receive security fixes, and PHP 8.2 reaches end of life on 31 Dec 2026.
- PrestaShop 1.7 (PHP 7.4 at most) and PrestaShop 8.x (PHP 8.1 at most) cannot run a PHP version that has these fixes. PrestaShop 9.0 supports PHP 8.1 to 8.4 and PrestaShop 9.1 supports PHP 8.1 to 8.5, so use PrestaShop 9 with one of the patched PHP versions above. See the official system requirements for [PrestaShop 9](https://devdocs.prestashop-project.org/9/basics/installation/system-requirements/), [PrestaShop 8](https://devdocs.prestashop-project.org/8/basics/installation/system-requirements/) and [PrestaShop 1.7](https://devdocs.prestashop-project.org/1.7/basics/installation/system-requirements/).
- Despite the repository name, this module was tested on PrestaShop 9.1.5 with PHP 8.3.36 (install, payment option on the checkout page, and the payment verification and order confirmation flow against a local stub of the Paystack API). It was not re-tested on PrestaShop 1.7 or 8.x.

## Installation

1. Download the zip folder for this repository to get the PrestaShop module. Unzip the zip file and zip the folder titled `paystack`. Ignore the `screenshots` and `README.md` file.

2. Zip the Paystack folder contained within. This is the file you will be uploading as the Paystack module.

3. In your PrestaShop back office, click the *Modules* link on the left side menu of your dashboard.
   ![Prestashop Dashboard](/screenshots/prestashop-dashboard.png)

4. Click the *Upload A Module* button. A dialog box will pop up, asking you to upload a file. 

   Drag the paystack.zip file to this dialog box or click 'Select A File' to select from your file picker and choose select paystack.zip.
   ![Prestashop Modules](/screenshots/prestashop-modules.png)
   ![Upload Module](/screenshots/upload-module.png)

   You will receive a success message.
   ![Upload Complet](/screenshots/upload-complete.png)

5. If you are not automatically redirected on successful installation, manually navigate to the Installed Modules tab. Click 'Configure' on the Paystack module.
   ![Paystack Module](/screenshots/paystack-module.png)

6. You will be directed to an interface where you can input your API keys. These keys are available on your Paystack dashboard at <https://dashboard.paystack.co/#/settings/developer>.
   ![Paystack Module Configuration](/screenshots/paystack-module-config.png)

   The Paystack module will work when the Test (Public and Secret) Keys and/or Live (Public and Secret) Keys are inserted.

   Use Test Keys to test payments on your sites without incurring a charge, and use Live Keys when you are ready to start accepting payments from customers.
   
## Documentation
* [Paystack Documentation](https://developers.paystack.co/v2.0/docs/)
* [Paystack Helpdesk](https://paystack.com/help)

## Support
For bug reports and feature requests directly related to this plugin, please use the [issue tracker](https://github.com/PaystackHQ/plugin-prestashop-1.7/issues). 

For general support or questions about your Paystack account, you can reach out by sending a message from [our website](https://paystack.com/contact).

## Community
If you are a developer, please join our Developer Community on [Slack](https://slack.paystack.com).

## Contributing to Payment Forms for Paystack

If you have a patch or have stumbled upon an issue with the Paystack Gateway for Paid Membership Pro plugin, you can contribute this back to the code. Please read our [contributor guidelines](https://github.com/PaystackHQ/plugin-prestashop-1.7/blob/master/CONTRIBUTING.md) for more information how you can do this.

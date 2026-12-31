
# Paystack Abantecart Plugin

Welcome to the Paystack Abantecart plugin repository on GitHub. 

Here you can browse the source code, look at open issues and keep track of development.

## Installation 

### Minimum Requirements

* Confirm that your server can conclude a TLSv1.2 connection to Paystack's servers. More information about this requirement can be gleaned here: [TLS v1.2 requirement](https://developers.paystack.co/blog/tls-v12-requirement).
* PHP with the 17 Dec 2026 security fixes, which include critical flaws in the Apache module (mod_php), MySQL string escaping and shell escaping (CVE-2026-151113, CVE-2026-150630, CVE-2026-151070, CVE-2026-128988; [php.net announcement](https://www.php.net/archive/2026.php#2026-12-17-1), [ChangeLog](https://www.php.net/ChangeLog-8.php)): **8.2.37, 8.3.38, 8.4.29, 8.5.14, 8.6.1 or later**. These releases also include the 19 Nov and 21 Oct 2026 fixes. PHP 8.1 and older no longer receive security fixes, and PHP 8.2 reaches end of life on 31 Dec 2026.
* AbanteCart 1.4.x or later is recommended for PHP 8.2+. AbanteCart [1.3.4](https://www.abantecart.com/shopping-cart-news/abantecart-134-release) only set PHP 8.0 as its minimum, [1.4.0](https://www.abantecart.com/shopping-cart-news/abantecart-140-released) added PHP 8.3 support and [1.4.2](https://www.abantecart.com/shopping-cart-news/abantecart-142-release) added PHP 8.4 support; AbanteCart does not document PHP 8.5 support. The extension manifest (`config.xml`, `package.xml`) declares compatibility with AbanteCart 1.3 and 1.4. Release 1.2.2 was tested on AbanteCart 1.4.4; 1.3.x was checked by reading its source only. If you are on 1.3.x and cannot run a patched PHP 8.2+, upgrade AbanteCart first.
* At least version 4.0.0 of the WPJobster theme

### Automatic installation

Automatic installation is the easiest option as Abantecart handles the file transfers itself and you don’t need to leave your web browser. To do an automatic install of Abantecart Paystack Gateway, log in to your Abantecart dashboard, navigate to the Integrations menu and click "Payments".

In the search field type “Paystack” and click Search Plugins. Once you’ve found our payment plugin you can view details about it such as the point release, rating and description. Most importantly of course, you can install it by simply clicking “Add to cart”, then complete the checkout process.


## 1.2.2

Security and reliability release. Please upgrade as soon as possible.

After upgrading:

* Clear the store cache.
* If your theme has its own copy of `responses/paystack_payments.tpl`, replace it with the one in this release.
* Watch the admin messages for Paystack payments that need to be checked by hand.

Compare your Paystack Dashboard with your orders regularly: a shopper who closes the page or the payment window before the payment is confirmed may leave no paid order.

## Documentation

* [Paystack Documentation](https://paystack.com/docs/)
* [Paystack Helpdesk](https://paystack.com/help)

## Support

For bug reports and feature requests directly related to this plugin, please use the [issue tracker](https://github.com/PaystackHQ/plugin-abantecart/issues). 

For general support or questions about your Paystack account, you can reach out by sending a message from [our website](https://paystack.com/contact).

## Community

If you are a developer, please join our Developer Community on [Slack](https://slack.payslack.com).

## Contributing to the Abantecart plugin

If you have a patch or have stumbled upon an issue with the Abantecart plugin, you can contribute this back to the code. Please read our [contributor guidelines](https://github.com/PaystackHQ/plugin-abantecart/blob/master/CONTRIBUTING.md) for more information how you can do this.

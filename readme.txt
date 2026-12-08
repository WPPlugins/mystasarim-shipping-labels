=== MYS Kargo Takip ve Etiket for WooCommerce ===
Contributors: mystasarim
Tags: kargo takip, woocommerce, shipping labels, shipment tracking, türkiye
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 2.4.35
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Free WooCommerce shipping plugin with shipment tracking, barcode labels, packing slips, CSV reports and Türkiye checkout fields.

== Description ==

**MYS Kargo Takip ve Etiket for WooCommerce** provides free WooCommerce shipment tracking, printable Code 128 labels, packing slips and CSV shipping reports. Its interface is in Turkish. Optional carrier, ERP and messaging integrations are configured separately.

**MYS Kargo Takip ve Etiket for WooCommerce**, Türkiye’deki mağazalar için ücretsiz ve açık kaynak bir kargo eklentisidir. Siparişe kargo takip numarası ekleyin, barkodlu kargo etiketi ve hazırlık fişi yazdırın, sevkiyatları CSV raporlarıyla yönetin. Manuel takip için üyelik, lisans anahtarı veya e-posta doğrulaması gerekmez.

Türkiye'deki WooCommerce mağazaları için ücretsiz kargo takibi: siparişe takip numarası ekleyin, müşteriye Hesabım sayfasında kargo durumunu gösterin ve kargo operasyonlarını CSV olarak dışa aktarın. İsteğe bağlı olarak ödeme ekranında il, ilçe, mahalle ve fatura alanlarını düzenleyin.

* Choose manual tracking, a direct carrier connection or an Entegra/ERP workflow from the setup screen.
* Print Code 128 labels and packing slips, and export the shipping report as CSV.
* Track shipments from the WooCommerce customer account.
* Import supported existing tracking records from the setup screen.
* Configure Türkiye checkout address and invoice fields, with country-specific number-format checks.
* Optionally connect Yurtiçi Kargo or hepsiJET through KargoKit, use Entegra for supported workflows, or configure email, SMS and WhatsApp shipment notifications.

WooCommerce High-Performance Order Storage (HPOS) is supported. Checkout Blocks capabilities depend on the Checkout API available in the installed WooCommerce version. Invoice fields perform format checks. Configuration thresholds are set by the merchant.

External carrier, ERP and messaging providers may charge for their services or require their own credentials. Those requirements apply only to the integration in use.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate MYS Kargo Takip ve Etiket.
3. Go to **MYS Kargo Takip ve Etiket → Kurulum** and choose manual, direct carrier or external ERP shipment management.
4. Review the settings in **MYS Kargo Takip ve Etiket → Ayarlar**. Carrier connections, Entegra XML and messaging channels require explicit configuration. Manual tracking is available without an external account.
5. Use a test order before enabling a live connection. PHP SOAP is needed for Yurtiçi Kargo. PHP DOM is needed for the optional XML feed. PHP OpenSSL is needed to save API secrets.

== External services ==

All carrier, ERP and messaging connections are optional. They stay off until a merchant configures and enables them. Installing the plugin or opening its settings does not send order data to a provider. Manual records and offline locality lookup work locally. The plugin does not collect usage analytics.

= Yurtiçi Kargo =

When the direct carrier connection is enabled, order processing and administrator actions can send shipment creation, query and cancellation requests. Background jobs can query existing shipments. Requests go to ws.yurticikargo.com or testws.yurticikargo.com over HTTPS SOAP.

Creation sends service credentials, shipment and invoice references, recipient name, postal address, province and district, phone, email when available, parcel quantities, weight/volume and applicable shipment fields. Query/cancellation sends credentials and shipment references. A connection test sends the entered credentials and a random test reference to queryShipment. A carrier account and production IP authorization may be required.

[Carriage terms](https://www.yurticikargo.com/web_files/yurtici-kargo/Uploads/Revize-pdf/tasima-sozlesmesi.pdf) and [privacy policy](https://www.yurticikargo.com/tr/gizlilik-ve-guvenlik).

= KargoKit and hepsiJET =

When the merchant enables the KargoKit relay and performs an action, the plugin calls https://kargokit.com/wp-json/hepsijet-relay/v1 for warehouse lookup, domain registration, shipment creation, tracking, cancellation or label retrieval. Connection setup sends credentials and the store domain. Creation sends credentials, order reference, selected warehouse, package information, recipient name, address, phone and email. Queries, cancellation and label retrieval send the shipment reference and credentials. KargoKit can send HMAC-signed delivery callbacks containing account ID, order ID, tracking number and event type. The service handles hepsiJET shipments using the merchant's KargoKit account.

[KargoKit terms](https://kargokit.com/yasal/kullanim-kosullari/), [KargoKit privacy](https://kargokit.com/yasal/gizlilik-politikasi/) and [hepsiJET terms and privacy](https://www.hepsijet.com/).

= Netgsm =

When enabled, queued shipment notifications or an administrator's SMS test send credentials, sender title, recipient phone and the configured text to api.netgsm.com.tr/sms/rest/v2/send. Text can include order numbers, tracking references and shipment status. An administrator's sender-title check sends credentials to api.netgsm.com.tr/sms/rest/v2/msgheader. Netgsm requires the merchant's account and applicable SMS service.

[Service agreements](https://www.netgsm.com.tr/sozlesme-ve-formlar), [privacy policy](https://www.netgsm.com.tr/gizlilik-ve-guvenlik/) and [API documentation](https://www.netgsm.com.tr/dokuman/).

= WhatsApp / Meta =

When the merchant enables automated WhatsApp notifications and the order has opted in, the plugin sends the recipient phone, approved template name, language and template values to graph.facebook.com/{configured-version}/{phone-number-id}/messages. The request uses the merchant's access token and business phone ID. Template values can include order and tracking references or delivery instructions. The administrator's manual conversation button opens wa.me with the customer's phone only when clicked.

[WhatsApp Business terms](https://www.whatsapp.com/legal/business-terms/) and [privacy policy](https://www.whatsapp.com/legal/privacy-policy/).

= Entegra / ERP =

If the merchant supplies WooCommerce REST credentials to an ERP, that ERP can access orders through the shop's authenticated REST API. If the optional private ShopPHP feed is enabled, a request to the shop's HTTPS /wp-json/wcyk/v1/shopphp/orders endpoint with its secret key can return order references, lines, amounts, names, addresses, contact details and shipping references. The plugin does not transmit the feed URL to Entegra automatically. The merchant configures that URL in their ERP account.

When optional outbound Entegra updates are enabled, the plugin authenticates to apiv2.entegrabilisim.com using the merchant's API email/password. For a manually dispatched order it queries the configured supplier's order list, identifies an existing WooCommerce order and sends shipment status, tracking number and configured tracking link. Background retries can repeat failed updates. It does not create ERP orders.

[Entegra service terms](https://pos.entegrabilisim.com/mesafeli-satis-sozlesmesi), [privacy policy](https://www.entegrabilisim.com/kurumsal/gizlilik) and [API documentation](https://documenter.getpostman.com/view/23999845/2s84LKWZug).

= Tracking pages and email =

Clicking a tracking link opens the carrier URL recorded with the order or listed in data/carriers.json. A tracking number can be part of that URL. The browser then connects to that provider under its own terms and privacy policy. The plugin makes no background requests to these tracking pages. Email is sent through the store's configured WordPress mail service to the order's recipient with the configured shipment message.

== Source code ==

The distributed PHP, JavaScript and CSS files are the editable source. JavaScript is neither compiled nor minified and needs no build step. See SOURCES.txt for file locations, optional formatting instructions and third-party source details. The bundled Picqer barcode source and its LGPL-3.0 licence are in vendor/picqer.

== Frequently Asked Questions ==

= Is MYS Kargo Takip ve Etiket free? =

Yes. Installing the plugin and using its local features is free and does not require email verification. Optional services have their own account requirements and prices.

= Is a carrier account required? =

No account is needed for manual shipment records and the operations report. Live carrier and messaging features use the merchant’s provider accounts. The respective provider sets its service charges and terms.

= Can I use an existing MYS Tasarım Kargo installation? =

This directory release uses the `mystasarim-shipping-labels/mystasarim-shipping-labels.php` entry point. If you installed a private release or a pre-release with a different entry point, back up the site, deactivate the previous copy, then install and activate this build. The settings and order data stay in the WooCommerce database. Confirm your configured workflow after the switch.

= What data does the plugin retain? =

Tracking, invoice and optional agreement data is stored with WooCommerce orders. Optional notifications store encrypted pending delivery data and record their outcome. WordPress’s Privacy Policy Guide includes suggested text for this plugin.

== Screenshots ==

1. Manual shipment entry and tracking information in a WooCommerce order (preview with sample data).
2. The shipment card in the customer's account, with the current stage and tracking link (preview with sample data).
3. Settings for shipment events and links to carrier, Entegra and checkout configuration (preview with sample data).

== Credits ==

* The offline Türkiye district, neighborhood and village lists use the October 2025 [Turkey Administrative Units Dataset](https://github.com/sabrigunes/turkey-administrative-units-dataset/tree/359332c0270b946621ca2ff816fc120253d689c1), dedicated under CC0 1.0. See `data/PROVENANCE.txt` for the source and conversion.
* The Code 128 implementation uses the included [Picqer PHP Barcode Generator](https://github.com/picqer/php-barcode-generator) source, under LGPL-3.0. Its namespace is prefixed to avoid collisions.
* Carrier and platform names identify compatible services. MYS Kargo Takip ve Etiket is independently developed.

== Changelog ==

= 2.4.35 =
* Renamed the display name to MYS Kargo Takip ve Etiket for WooCommerce.
* Updated listing descriptions, banners, screenshots and interface labels to make the shipping features clear.
* Preserved the plugin entry point, settings and existing shipment records.

= 2.4.34 =
* Renamed the plugin to MYS Tasarım Shipping and Labels for WooCommerce.
* Replaced custom CSS input with predefined card appearance controls.
* Hardened probe inputs, manual tracking URLs and signed callback payload validation.
* Distributed readable JavaScript and CSS sources and expanded external-service documentation.
* Made setup navigation administrator initiated and limited notices to relevant screens.


= 2.4.33 =
* Replaced offline district, neighborhood and village data with a CC0 1.0 dataset and rebuilt the carrier directory from public carrier names and official tracking pages.

= 2.4.32 =
* Normalize Entegra HTTP response codes before handling API errors.

= 2.4.31 =
* Expose existing manual tracking through the authenticated AST-compatible read endpoints.

= 2.4.30 =
* Added optional Entegra Web API updates for manually dispatched WooCommerce orders, with retries and readback verification.

= 2.4.29 =
* Manual dispatch records move eligible WooCommerce orders to Kargoya Verildi.
* Refreshed the settings navigation and the order shipping panel.

= 2.4.28 =
* Renamed the directory release entry point to mystasarim-shipping-labels.php.
* Hardened request validation and documented the reviewed queue, signed link and SOAP timeout exceptions used in the source.

= 2.4.27 =
* Updated WordPress.org package metadata, external-service disclosures and privacy policy guidance.
* Prepared a directory build with the MYS Tasarım Shipping and Labels slug and default text labels for carriers.
* Preserved WooCommerce shipment records and integration settings across the directory change.

= 2.4.26 =
* Grouped Kargo Operasyonları, Kurulum and Ayarlar under MYS Tasarım Shipping and Labels.
* Excluded WooCommerce refund child records from shipment reports and CSV exports.

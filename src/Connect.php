<?php

namespace RM_PagBank;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\StoreApi\Utilities\PaymentUtils;
use Exception;
use RM_PagBank\Connect\Gateway;
use RM_PagBank\Connect\MenuPagBank;
use RM_PagBank\Connect\OrderMetaBoxes;
use RM_PagBank\Connect\OrderProcessor;
use RM_PagBank\Connect\Payments\Boleto;
use RM_PagBank\Connect\Payments\CreditCard;
use RM_PagBank\Connect\Payments\Pix;
use RM_PagBank\Connect\Standalone\Pix as StandalonePix;
use RM_PagBank\Connect\Standalone\CreditCard as StandaloneCc;
use RM_PagBank\Connect\Standalone\Boleto as StandaloneBoleto;
use RM_PagBank\Connect\Standalone\Redirect;
use RM_PagBank\Connect\Standalone\Redirect as StandaloneRedirect;
use RM_PagBank\Connect\Standalone\CheckoutPb as StandaloneCheckoutPb;
use RM_PagBank\Connect\Blocks\Boleto as BoletoBlock;
use RM_PagBank\Connect\Blocks\Redirect as RedirectBlock;
use RM_PagBank\Connect\Blocks\CheckoutPb as CheckoutPbBlock;
use RM_PagBank\Connect\Blocks\CreditCard as CreditCardBlock;
use RM_PagBank\Connect\Blocks\Pix as PixBlock;
use RM_PagBank\Cron\CancelExpiredPix;
use RM_PagBank\Cron\ForceOrderUpdate;
use RM_PagBank\Helpers\Api;
use RM_PagBank\Helpers\CreditCardDisplayTitle;
use RM_PagBank\Helpers\Functions;
use RM_PagBank\Helpers\Params;
use RM_PagBank\Helpers\Recurring;
use WC_Order;
use WP_Query;
use RM_PagBank\Helpers\OrderMeta;

/**
 * Class Connect
 *
 * @author    Ricardo Martins
 * @copyright 2023 Magenteiro
 */
class Connect
{
    public const DOMAIN = 'rm-pagbank';

    public static function init()
    {
        // Checks if WooCommerce is installed or return
        if ( !class_exists('WooCommerce')) {
            add_action('admin_notices', [__CLASS__, 'wooMissingNotice']);
            return;
        }
        add_action('wp_ajax_nopriv_ps_get_installments', [CreditCard::class, 'getAjaxInstallments']);
        add_action('wp_ajax_ps_get_installments', [CreditCard::class, 'getAjaxInstallments']);
        add_action('woocommerce_api_wc_pagseguro_info', [__CLASS__, 'configInfo']);
        add_action('woocommerce_api_rm_ps_notif', [__CLASS__, 'notification']);
        add_action('wp_ajax_get_cart_total', [CreditCard::class, 'getCartTotal']);
        add_action('wp_ajax_nopriv_get_cart_total', [CreditCard::class, 'getCartTotal']);
        add_action('wp_ajax_ps_get_recurring_terms', [CreditCard::class, 'getAjaxRecurringTerms']);
        add_action('wp_ajax_nopriv_ps_get_recurring_terms', [CreditCard::class, 'getAjaxRecurringTerms']);
        add_action('wp_ajax_ps_get_3d_session', [CreditCard::class, 'getAjax3DSession']);
        add_action('wp_ajax_nopriv_ps_get_3d_session', [CreditCard::class, 'getAjax3DSession']);
        \RM_PagBank\Connect\Payments\VindiThreeDs::register();
        \RM_PagBank\Helpers\PixQr::register();
        \RM_PagBank\Helpers\SplitIdentity::register();
        \RM_PagBank\Helpers\AdminAccess::registerOptionGuards();
        add_action('wp_ajax_ps_deactivate_feedback', [__CLASS__, 'deactivateFeedback']);
        add_action('woocommerce_api_pagbank_force_order_update', [__CLASS__, 'forceOrderUpdate']);
        add_action('woocommerce_before_template_part', [CreditCard::class, 'orderPayScript'], 10, 1);
        add_action('woocommerce_product_object_updated_props', [CreditCard::class, 'updateProductTransient'], 10, 2);
        add_action('woocommerce_update_product_variation', [CreditCard::class, 'updateProductVariationTransient'], 10, 2);
        add_action('woocommerce_after_add_to_cart_form', [CreditCard::class, 'getProductInstallments'], 25);
        add_shortcode('rm_pagbank_credit_card_installments', [CreditCard::class, 'getProductInstallments']);
        add_action('update_option', [CreditCard::class, 'deleteInstallmentsTransientIfConfigHasChanged'], 10, 3);
        add_action('wp_loaded', [__CLASS__, 'removeOtherPaymentMethodsWhenRecurring']);
        add_filter('woocommerce_available_payment_gateways', [__CLASS__, 'recurringRestrictPaymentMethod']);
        add_action('admin_notices', [\RM_PagBank\Admin\MigrationNotice::class, 'render']);
        add_action('current_screen', [\RM_PagBank\Admin\MigrationNotice::class, 'suppressWooConnectNoticeOnOurScreens']);
        // Fallback: remove immediately before the notice would print (priority 10).
        add_action('admin_notices', [\RM_PagBank\Admin\MigrationNotice::class, 'suppressWooConnectNoticeOnOurScreens'], 1);
        add_action('admin_enqueue_scripts', [\RM_PagBank\Admin\MigrationNotice::class, 'suppressWooConnectNoticeOnOurScreens'], 1);
        // Gateways may instantiate after admin_enqueue_scripts on a single section page —
        // enqueue admin CSS/JS from bootstrap so Checkout PB hero/preview always load.
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueueAdminSettingsAssets'], 5);
        add_filter('woocommerce_available_payment_gateways', [__CLASS__, 'filterGatewaysByPartner'], 20);
        // Order-pay: keep only PIX/boleto when that method's discount fee is already on the order.
        add_filter('woocommerce_available_payment_gateways', [__CLASS__, 'restrictGatewaysOnOrderPayWithMethodDiscount'], 25);
        add_action('woocommerce_checkout_create_order_fee_item', [__CLASS__, 'stampPaymentMethodDiscountFeeMeta'], 10, 4);
        add_filter('woocommerce_rest_prepare_shop_order_object', [__CLASS__, 'addOrderMetaToApiResponse'], 10, 3 );
        add_filter('woocommerce_rest_prepare_shop_order_object', [CreditCardDisplayTitle::class, 'filterRestPrepareShopOrderObject'], 20, 3);
        add_filter('woocommerce_order_get_payment_method_title', [CreditCardDisplayTitle::class, 'filterPaymentMethodTitle'], 10, 2);
        Connect\AdminOrderPayment::init();
        // Thank-you / order details: hide Pay+Cancel while awaiting PIX/boleto/card WAITING (avoids double pay).
        add_filter('woocommerce_my_account_my_orders_actions', [__CLASS__, 'hidePendingOrderPayCancelActions'], 10, 2);
        add_action('woocommerce_api_wc_order_status', [__CLASS__, 'getOrderStatus']);
        add_filter('woocommerce_order_item_needs_processing', [__CLASS__, 'orderItemNeedsProcessing'], 10, 3);
        add_filter('woocommerce_get_checkout_order_received_url', [Redirect::class, 'getOrderReceivedURL'], 100, 2);
        add_filter('woocommerce_get_checkout_payment_url', [Redirect::class, 'changePaymentLink'], 10, 2);
        add_filter('woocommerce_get_checkout_order_received_url', [StandaloneCheckoutPb::class, 'getOrderReceivedURL'], 101, 2);
        add_filter('woocommerce_get_checkout_payment_url', [StandaloneCheckoutPb::class, 'changePaymentLink'], 11, 2);
        \RM_PagBank\Connect\CheckoutPbOneClick::init();
        \RM_PagBank\Connect\CheckoutPbDefaultCheckout::init();
        \RM_PagBank\Connect\CheckoutPbPreview::init();
        add_action('rest_api_init', [CreditCard::class,'restApiInstallments']);

        // Load plugin files
        self::includes();

        \RM_PagBank\Compat\BrazilianCheckoutFields::init();
        \RM_PagBank\Compat\BrazilianAddressDisplay::init();

        // Add action links
        add_filter( 'plugin_action_links_' . plugin_basename( WC_PAGSEGURO_CONNECT_PLUGIN_FILE ), array( self::class, 'addPluginActionLinks' ) );

        // Payment method title used
        add_filter('woocommerce_gateway_title', [__CLASS__, 'getMethodTitle'], 10, 2);

        self::addPagBankMenu();
        
        // Initialize order meta boxes
        OrderMetaBoxes::init();

        if (Params::getRecurringConfig('recurring_enabled')) {
            $recurring = new Connect\Recurring();
            $recurring->init();
        }

        //if pix enabled
        if (Params::getPixConfig('enabled') === 'yes') {
            add_filter('woocommerce_get_price_html', [Pix::class, 'showPriceDiscountPixProduct'], 10, 2);
            //region cron to cancel expired pix non-paid payments
            add_action('rm_pagbank_cron_cancel_expired_pix', [CancelExpiredPix::class, 'execute']);
            if (!wp_next_scheduled('rm_pagbank_cron_cancel_expired_pix')) {
                wp_schedule_event(
                    time(),
                    'hourly',
                    'rm_pagbank_cron_cancel_expired_pix'
                );
            }
            //endregion
        }
        if ((Params::getPixConfig('enabled') === 'yes' && Params::getPixConfig('pix_discount', 0))
            || (Params::getBoletoConfig('enabled') === 'yes' && Params::getBoletoConfig('boleto_discount', 0))) {
            add_action('woocommerce_cart_calculate_fees', [__CLASS__, 'addPaymentMethodDiscountFees'], 20);
        }

        //if force order update enabled
        if (Params::getConfig('force_order_update', false)) {
            add_action('rm_pagbank_cron_force_order_update', [ForceOrderUpdate::class, 'execute']);
            if (!wp_next_scheduled('rm_pagbank_cron_force_order_update')) {
                wp_schedule_event(
                    time(),
                    'hourly',
                    'rm_pagbank_cron_force_order_update'
                );
            }
        }

        add_action('wp_ajax_pagbank_dismiss_pix_order_keys_notice', [StandalonePix::class, 'dismissPixOrderKeysNotice']);
        add_filter('woocommerce_admin_reports', [\RM_PagBank\Connect\Recurring\Admin\Reports\RecurringsReport::class, 'reportsFilter']);
    }

    public static function gatewayBlockSupport() {
        // Check if the required class exists
        if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
            return;
        }

        // Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action
        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            function( PaymentMethodRegistry $payment_method_registry ) {
                $payment_method_registry->register( new BoletoBlock() );
                $payment_method_registry->register( new PixBlock() );
                $payment_method_registry->register( new CreditCardBlock() );
                $payment_method_registry->register( new RedirectBlock() );
                $payment_method_registry->register( new CheckoutPbBlock() );
            }
        );
    }

    /**
     * WooCommerce missing notice.
     */
    public static function wooMissingNotice() {
        include WC_PAGSEGURO_CONNECT_BASE_DIR . '/admin/messages/html-notice-missing-woocommerce.php';
    }

    /**
     * Includes module files.
     *
     * @return void
     */
    public static function includes()
    {
    }

    /**
     * Admin CSS/JS for gateway settings (Checkout PB hero, preview button, etc.).
     *
     * Standalone gateways register these hooks in their constructor, which can run
     * after admin_enqueue_scripts on a single-section settings page.
     *
     * @param string $hook
     */
    public static function enqueueAdminSettingsAssets($hook): void
    {
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        $adminCss = WC_PAGSEGURO_CONNECT_BASE_DIR . '/public/css/ps-connect-admin.css';
        $adminCssVer = file_exists($adminCss)
            ? (string) filemtime($adminCss)
            : WC_PAGSEGURO_CONNECT_VERSION;

        if (!wp_style_is('pagseguro-connect-admin-css', 'enqueued')) {
            wp_enqueue_style(
                'pagseguro-connect-admin-css',
                plugins_url('public/css/ps-connect-admin.css', WC_PAGSEGURO_CONNECT_PLUGIN_FILE),
                [],
                $adminCssVer
            );
        }

        $section = sanitize_text_field(wp_unslash($_GET['section'] ?? ''));
        if ($section === '' || strpos($section, self::DOMAIN) === false) {
            return;
        }

        $adminJs = WC_PAGSEGURO_CONNECT_BASE_DIR . '/public/js/admin/ps-connect-admin.js';
        $adminJsVer = file_exists($adminJs)
            ? (string) filemtime($adminJs)
            : WC_PAGSEGURO_CONNECT_VERSION;

        if (!wp_script_is('pagseguro-connect-admin', 'enqueued')) {
            wp_enqueue_script(
                'pagseguro-connect-admin',
                plugins_url('public/js/admin/ps-connect-admin.js', WC_PAGSEGURO_CONNECT_PLUGIN_FILE),
                ['jquery'],
                $adminJsVer,
                true
            );
        }

        if ($section === 'rm-pagbank-checkout-pb') {
            wp_localize_script(
                'pagseguro-connect-admin',
                'rmPagBankCheckoutPbPreview',
                [
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'action' => Connect\CheckoutPbPreview::AJAX_ACTION,
                    'nonce' => wp_create_nonce(Connect\CheckoutPbPreview::AJAX_ACTION),
                    'label' => __('Pré-visualizar', 'pagbank-connect'),
                    'error' => __('Não foi possível gerar a pré-visualização.', 'pagbank-connect'),
                ]
            );
        }
    }

    /**
     * Add Gateway
     *
     * @param array $gateways
     *
     * @return array
     */
    public static function addGateway(array $gateways): array
    {
        $section = sanitize_text_field($_GET['section'] ?? '');
        $caps = new \RM_PagBank\Partner\Capabilities();

        if ($section !== self::DOMAIN) {// checkout / other settings sections → standalone gateways
            $pix = new StandalonePix();
            $gateways[] = $pix;

            $cc = new StandaloneCc();
            $gateways[] = $cc;

            $boleto = new StandaloneBoleto();
            $gateways[] = $boleto;

            if ($caps->hasHostedCheckout()) {
                $redirect = new StandaloneRedirect();
                $gateways[] = $redirect;
            }

            if ($caps->hasCheckoutPb()) {
                $gateways[] = new StandaloneCheckoutPb();
            }

            return $gateways;
        }

        $gateways[] = new Gateway();

        return $gateways;
    }

    /**
     * Hide PagBank-only methods when Connect Key is Vindi (checkout + leftovers).
     *
     * @param array $gateways
     * @return array
     */
    public static function filterGatewaysByPartner($gateways)
    {
        if (!is_array($gateways)) {
            return $gateways;
        }
        $caps = new \RM_PagBank\Partner\Capabilities();
        if (!$caps->hasHostedCheckout() && isset($gateways['rm-pagbank-redirect'])) {
            unset($gateways['rm-pagbank-redirect']);
        }
        if (!$caps->hasCheckoutPb() && isset($gateways['rm-pagbank-checkout-pb'])) {
            unset($gateways['rm-pagbank-checkout-pb']);
        }
        return $gateways;
    }

    /**
     * Persist cart fee id on the order fee line so order-pay can detect PIX/boleto discounts reliably.
     *
     * @param \WC_Order_Item_Fee $item
     * @param string             $fee_key Cart fee id (e.g. pagbank_pix_discount).
     * @param object             $fee
     * @param WC_Order           $order
     */
    public static function stampPaymentMethodDiscountFeeMeta($item, $fee_key, $fee, $order): void
    {
        if (!in_array($fee_key, [Pix::DISCOUNT_FEE_ID, Boleto::DISCOUNT_FEE_ID], true)) {
            return;
        }
        if (!is_object($item) || !method_exists($item, 'add_meta_data')) {
            return;
        }
        $item->add_meta_data('_pb_discount_fee_id', $fee_key, true);
    }

    /**
     * On /order-pay, if the order already has our PIX or boleto discount fee, hide our other gateways
     * so the customer cannot switch to card (etc.) while keeping the method-specific discount.
     * Does not remove third-party gateways. Does not run outside order-pay (recurring checkout untouched).
     *
     * @param array<string, \WC_Payment_Gateway> $gateways
     * @return array<string, \WC_Payment_Gateway>
     */
    public static function restrictGatewaysOnOrderPayWithMethodDiscount($gateways)
    {
        if (!is_array($gateways) || !function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
            return $gateways;
        }

        $order = self::getOrderPayOrder();
        if (!$order instanceof WC_Order) {
            return $gateways;
        }

        $feeId = self::getPaymentMethodDiscountFeeIdOnOrder($order);
        if ($feeId === null) {
            return $gateways;
        }

        $keepGatewayId = $feeId === Pix::DISCOUNT_FEE_ID
            ? self::DOMAIN . '-pix'
            : self::DOMAIN . '-boleto';

        $ourGatewayIds = [
            self::DOMAIN,
            self::DOMAIN . '-pix',
            self::DOMAIN . '-cc',
            self::DOMAIN . '-boleto',
            self::DOMAIN . '-redirect',
            self::DOMAIN . '-checkout-pb',
        ];

        foreach (array_keys($gateways) as $id) {
            if (!in_array($id, $ourGatewayIds, true)) {
                continue;
            }
            if ($id !== $keepGatewayId) {
                unset($gateways[$id]);
            }
        }

        return $gateways;
    }

    /**
     * @return WC_Order|null
     */
    private static function getOrderPayOrder(): ?WC_Order
    {
        global $wp;
        $orderId = 0;
        if (isset($wp->query_vars['order-pay'])) {
            $orderId = absint($wp->query_vars['order-pay']);
        }
        if (!$orderId && function_exists('get_query_var')) {
            $orderId = absint(get_query_var('order-pay'));
        }
        if (!$orderId) {
            return null;
        }
        $order = wc_get_order($orderId);
        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * Detect which method-specific discount fee (if any) is on the order.
     *
     * @return string|null Pix::DISCOUNT_FEE_ID, Boleto::DISCOUNT_FEE_ID, or null
     */
    public static function getPaymentMethodDiscountFeeIdOnOrder(WC_Order $order): ?string
    {
        $known = [Pix::DISCOUNT_FEE_ID, Boleto::DISCOUNT_FEE_ID];

        foreach ($order->get_items('fee') as $item) {
            $meta = method_exists($item, 'get_meta') ? $item->get_meta('_pb_discount_fee_id', true) : '';
            if (is_string($meta) && in_array($meta, $known, true)) {
                return $meta;
            }
            if (!empty($item->legacy_fee_key) && in_array($item->legacy_fee_key, $known, true)) {
                return (string) $item->legacy_fee_key;
            }
        }

        // Orders placed before meta stamp: match the fee name we generate at checkout.
        $pixLabel = __('Desconto', 'pagbank-connect') . ' ' . Params::getPixConfig('title', __('PIX', 'pagbank-connect'));
        $boletoLabel = __('Desconto', 'pagbank-connect') . ' ' . Params::getBoletoConfig('title', __('Boleto', 'pagbank-connect'));

        foreach ($order->get_items('fee') as $item) {
            if ((float) $item->get_total() >= 0) {
                continue;
            }
            $name = $item->get_name();
            if ($name === $pixLabel) {
                return Pix::DISCOUNT_FEE_ID;
            }
            if ($name === $boletoLabel) {
                return Boleto::DISCOUNT_FEE_ID;
            }
        }

        return null;
    }

    public static function addPluginActionLinks( $links ): array
    {
        $plugin_links   = array();
        $plugin_links[] = '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . self::DOMAIN ) ) . '">' . __( 'Configurações', 'pagbank-connect' ) . '</a>';
        $plugin_links[] = '<a href="' . esc_url( 'https://ajuda.pbintegracoes.com/hc/pt-br' ) . '" target="_blank">' . __( 'Documentação', 'pagbank-connect' ) . '</a>';
        $plugin_links[] = '<a href="' . esc_url( 'https://ajuda.pbintegracoes.com/hc/pt-br/requests/new' ) . '" target="_blank">' . __( 'Suporte', 'pagbank-connect' ) . '</a>';

        return array_merge( $plugin_links, $links );
    }

    /**
     * This will help our support team to detect problems in your configuration
     * @return void
     */
    public static function configInfo(): void
    {
        $api = new Api();
        $detector = \RM_PagBank\Partner\PartnerDetector::fromSettings();
        $caps = new \RM_PagBank\Partner\Capabilities($detector);
        $key = (string) Params::getConfig('connect_key');
        $isVindi = $detector->isVindi();

        $connectKeyStatus = 'Missing';
        if ($key !== '') {
            if (stripos($key, 'CON') !== 0) {
                $connectKeyStatus = 'Invalid prefix';
            } else {
                // PagBank CON… / Vindi CONVD… — new keys 40 chars; legacy shorter CONVD… OK.
                $connectKeyStatus = strlen($key) >= 20 ? 'Good' : 'Wrong size';
            }
        }

        $publicKeyStored = (string) Params::getConfig('public_key', '');
        // Never expose key material — only presence (Vindi ignores stored PagBank RSA key).
        $publicKeyStatus = $isVindi
            ? ($publicKeyStored !== '' ? 'legacy_pagbank_key_present' : 'n/a (vindi uses tokenize/config)')
            : ($publicKeyStored !== '' ? 'Present' : 'Missing');

        $hostedCheckoutAvailable = $caps->hasHostedCheckout();
        $redirectEnabled = Params::getRedirectConfig('enabled', 'yes');

        // Public endpoint (?wc-api=wc_pagseguro_info): no fingerprints, keys, e-mails,
        // account ids, webhook URLs, or other PII — only health/config flags.
        $settings = [
            'platform' => 'WordPress',
            'module_version' => [
                'Version' => WC_PAGSEGURO_CONNECT_VERSION,
            ],
            'partner' => $detector->getPartner(),
            'partner_sandbox' => $detector->isSandbox(),
            'connect_key' => $connectKeyStatus,
            'capabilities' => [
                'hosted_checkout' => $hostedCheckoutAvailable,
                'checkout_pb' => $caps->hasCheckoutPb(),
                'split' => $caps->hasSplit(),
                'uses_gateway_token' => $caps->usesGatewayToken(),
                'uses_encrypted_card' => $caps->usesEncryptedCard(),
                'has_3ds' => $caps->has3ds(),
            ],
            'extra_fields' => class_exists('Extra_Checkout_Fields_For_Brazil') || defined('CKBR_VERSION'),
            'block_checkout' => Functions::isBlockCheckoutInUse(),
            'enable_proxy' => Params::getConfig('enable_proxy', 'no'),
            'runtime' => [
                'ext_curl' => extension_loaded('curl') ? 'yes' : 'no',
                'ext_json' => extension_loaded('json') ? 'yes' : 'no',
                'ext_openssl' => extension_loaded('openssl') ? 'yes' : 'no',
                'ext_mbstring' => extension_loaded('mbstring') ? 'yes' : 'no',
                'allow_url_fopen' => ini_get('allow_url_fopen') ? 'yes' : 'no',
            ],
            'settings' => [
                'enabled' => Params::getConfig('enabled', ''),
                'cc_enabled' => Params::getCcConfig('enabled', 'yes'),
                'pix_enabled' => Params::getPixConfig('enabled', 'yes'),
                'boleto_enabled' => Params::getBoletoConfig('enabled', 'no'),
                'public_key' => $publicKeyStatus,
                'sandbox' => $api->getIsSandbox(),
                'boleto' => [
                    'enabled' => Params::getBoletoConfig('enabled', 'no'),
                    'expiry_days' => Params::getBoletoConfig('boleto_expiry_days', '7'),
                    'discount' => Params::getBoletoConfig('boleto_discount', '0'),
                ],
                'pix' => [
                    'enabled' => Params::getPixConfig('enabled', 'yes'),
                    'expiry_minutes' => Params::getPixConfig('pix_expiry_minutes', '1440'),
                    'discount' => Params::getPixConfig('pix_discount', '0'),
                ],
                'cc' => [
                    'enabled' => Params::getCcConfig('enabled', 'yes'),
                    'enabled_installment' => Params::getCcConfig('cc_installment_product_page', 'no'),
                    'installment_options' => Params::getCcConfig('cc_installment_options', ''),
                    'installment_options_fixed' => Params::getCcConfig('cc_installment_options_fixed', '3'),
                    'installments_options_min_total' => Params::getCcConfig('cc_installments_options_min_total', '50'),
                    'installments_options_max_no_interest' => Params::getCcConfig(
                        'cc_installments_options_max_no_interest',
                        ''
                    ),
                    'installments_options_limit_installments' => Params::getCcConfig(
                        'cc_installments_options_limit_installments',
                        ''
                    ),
                    'installments_options_max_installments' => Params::getCcConfig(
                        'cc_installments_options_max_installments',
                        '18'
                    ),
                    '3d_secure' => Params::getCcConfig('cc_3ds', 'yes'),
                    '3d_secure_allow_continue' => Params::getCcConfig('cc_3ds_allow_continue', 'no'),
                    '3d_secure_retry' => Params::getCcConfig('cc_3ds_retry', 'yes'),
                    // PB-1119: cached Vindi MPI floor in reais (hidden option; default 600 until learned).
                    'vindi_3ds_minimum_amount' => $isVindi
                        ? \RM_PagBank\Connect\Payments\VindiThreeDsMinimum::getReais()
                        : null,
                ],
                'recurring' => [
                    'enabled' => Params::getRecurringConfig('recurring_enabled', 'no'),
                    'recurring_process_frequency' => Params::getRecurringConfig(
                        'recurring_process_frequency',
                        'hourly'
                    ),
                    'customer_can_cancel' => Params::getRecurringConfig('recurring_customer_can_cancel', 'yes'),
                    'customer_can_pause' => Params::getRecurringConfig('recurring_customer_can_pause', 'yes'),
                    'customer_can_advance' => Params::getRecurringConfig('recurring_customer_can_advance', 'no'),
                    'customer_can_postpone' => Params::getRecurringConfig('recurring_customer_can_postpone', 'no'),
                    'clear_cart' => Params::getRecurringConfig('recurring_clear_cart', 'no'),
                    'recurring_retry_charge' => Params::getRecurringConfig('recurring_retry_charge', 'yes'),
                    'recurring_retry_attempts' => Params::getRecurringConfig('recurring_retry_attempts', '3'),
                    'billing_calendar' => \RM_PagBank\Helpers\Recurring::getBillingCalendarMode(),
                    'needs_retoken' => get_option('rm_pagbank_recurring_needs_retoken', 'no'),
                ],
                'redirect' => [
                    'available' => $hostedCheckoutAvailable,
                    'enabled' => $hostedCheckoutAvailable ? $redirectEnabled : 'no',
                    'redirect_expiry_minutes' => Params::getRedirectConfig('redirect_expiry_minutes', '120'),
                    'redirect_discount' => Params::getRedirectConfig('redirect_discount', '0'),
                    'redirect_discount_excludes_shipping' => Params::getRedirectConfig(
                        'redirect_discount_excludes_shipping',
                        'no'
                    ),
                    'redirect_payment_methods' => Params::getRedirectConfig('redirect_payment_methods', ''),
                ],
                'checkout_pb' => [
                    'available' => $caps->hasCheckoutPb(),
                    'enabled' => $caps->hasCheckoutPb() && Params::isCheckoutPbEnabled() ? 'yes' : 'no',
                    'mode' => $caps->hasCheckoutPb() ? Params::getCheckoutPbMode() : 'disabled',
                    'shipping_mode' => Params::getCheckoutPbConfig('checkout_pb_shipping_mode', 'free'),
                    'one_click_enabled' => Params::getCheckoutPbConfig('checkout_pb_one_click_enabled', 'no'),
                    'expiry_minutes' => Params::getCheckoutPbConfig('checkout_pb_expiry_minutes', '120'),
                ],
            ],
            'extra' => [
                'hpos_enabled' => Functions::isHposEnabled() ? 'yes' : 'no',
                'litespeed_cache' => is_plugin_active('litespeed-cache/litespeed-cache.php') ? 'yes' : 'no',
                'wordfence_active' => is_plugin_active('wordfence/wordfence.php') ? 'yes' : 'no',
                'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON ? 'yes' : 'no',
            ],
        ];

        // Live probes: health flags only (never echo connectInfo/tokenize bodies).
        try {
            $connectInfo = $api->get('connectInfo', [], 0);
            $settings['live_auth'] = [
                'ok' => true,
                'status' => $connectInfo['status'] ?? null,
                'private_key_ok' => $connectInfo['private_key_ok'] ?? null,
                'public_key_ok' => $connectInfo['public_key_ok'] ?? null,
                'webhook_ok' => $connectInfo['webhook_ok'] ?? null,
            ];
        } catch (Exception $e) {
            $settings['live_auth'] = ['ok' => false, 'error' => 'unreachable'];
        }

        if ($isVindi) {
            try {
                $tokenize = $api->get('tokenize/config', [], 0);
                $hasPub = !empty($tokenize['public_api_key'])
                    || !empty($tokenize['public_key'])
                    || !empty($tokenize['publicKey']);
                $settings['live_tokenize'] = [
                    'ok' => true,
                    'public_api_key' => $hasPub ? 'Present' : 'Missing',
                ];
            } catch (Exception $e) {
                $settings['live_tokenize'] = ['ok' => false, 'error' => 'unreachable'];
            }
        } else {
            try {
                $resp = $api->get('ws/public-keys/card');
                $hasPub = !empty($resp['public_key']) || !empty($resp['publicKey']);
                $settings['live_public_key_card'] = [
                    'ok' => true,
                    'public_key' => $hasPub ? 'Present' : 'Missing',
                ];
            } catch (Exception $e) {
                $settings['live_public_key_card'] = ['ok' => false, 'error' => 'unreachable'];
            }
        }

        wp_send_json($settings);
    }

    /**
     * Register the notification route to deal with PagBank notifications about order updates
     * @return void
     */
    public static function notification(): void
    {
        $gateway = new Gateway();
        $gateway->notification();
    }

    public static function loadTextDomain(): void
    {
        $dir = __DIR__ . '/../languages/';
        load_plugin_textdomain('pagbank-connect', false, $dir);
    }

    public static function getMethodTitle($title, $id){
        //get order
        if ($id == 'rm-pagbank' && wp_doing_ajax() && isset($_POST['ps_connect_method'])) //phpcs:ignore WordPress.Security.NonceVerification
        {
            $method = htmlspecialchars($_POST['ps_connect_method'], ENT_QUOTES, 'UTF-8');
            $method = Functions::getFriendlyPaymentMethodName($method);
            $title = Params::getConfig('title', __('PB Integrações', 'pagbank-connect')) . ' - ' . $method;
        }

        return $title;
    }

    public static function activate()
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        self::ensureSchemaTables();
        add_option('pagbank_db_version', '4.0');
    }

    /**
     * Check if a table exists in the database
     *
     * @param string $table_name The table name to check
     * @return bool True if table exists, false otherwise
     */
    private static function tableExists($table_name)
    {
        global $wpdb;
        $table_name = esc_sql($table_name);
        // Suppress errors to avoid warnings if table doesn't exist
        $wpdb->suppress_errors();
        $result = $wpdb->get_var("SHOW TABLES LIKE '$table_name'");
        $wpdb->suppress_errors(false);
        return $result === $table_name;
    }

    /**
     * Create/repair PagBank schema tables automatically.
     *
     * Merchants must not need phpMyAdmin, DROP TABLE, or reactivation: any WP
     * request after updating the plugin heals missing tables even when
     * pagbank_db_version is already high. Fast-path skips work when all tables exist.
     * Uses dbDelta without IF NOT EXISTS — WordPress docs forbid that combo.
     *
     * @return void
     */
    public static function ensureSchemaTables(): void
    {
        global $wpdb;

        static $done = false;
        if ($done) {
            return;
        }

        $recurringTable = $wpdb->prefix . 'pagbank_recurring';
        $contentRestrictionTable = $wpdb->prefix . 'pagbank_content_restriction';
        $boxesTable = $wpdb->prefix . 'pagbank_ef_boxes';
        $recurringLogTable = $wpdb->prefix . 'pagbank_recurring_log';

        $recurringOk = self::tableExists($recurringTable);
        $contentOk = self::tableExists($contentRestrictionTable);
        $boxesOk = self::tableExists($boxesTable);
        $logOk = self::tableExists($recurringLogTable);
        if ($recurringOk && $contentOk && $boxesOk && $logOk) {
            $done = true;
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        if (!$recurringOk) {
            // dbDelta is picky: no column COMMENTs, two spaces after PRIMARY KEY.
            $recurringSql = "CREATE TABLE $recurringTable (
                id int NOT NULL AUTO_INCREMENT,
                initial_order_id int NOT NULL,
                recurring_amount float(8,2) NOT NULL,
                recurring_initial_fee float(8,2) NULL,
                recurring_trial_period int NULL,
                recurring_discount_amount float(8,2) NULL,
                recurring_discount_cycles int NULL,
                recurring_max_cycles int NULL,
                status varchar(100) NOT NULL,
                recurring_type varchar(15) NOT NULL,
                recurring_cycle int NOT NULL DEFAULT 1,
                created_at datetime NULL,
                updated_at datetime NULL,
                paused_at datetime NULL,
                canceled_at datetime NULL,
                suspended_at datetime NULL,
                retry_attempts_remaining int NULL,
                canceled_reason text NULL,
                suspended_reason text NULL,
                next_bill_at datetime NOT NULL,
                cycle_due_at datetime NULL,
                payment_info text NULL,
                pix_link_hash varchar(64) NULL,
                pix_link_expires_at datetime NULL,
                pix_notified_for datetime NULL,
                pix_pending_order_id int NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY initial_order_id (initial_order_id)
            ) $charset;";
            self::dbDeltaOrCreate($recurringTable, $recurringSql);
        }

        if (!$contentOk) {
            $contentSql = "CREATE TABLE $contentRestrictionTable (
                user_id int NOT NULL,
                categories text NULL,
                pages text NULL,
                UNIQUE KEY pagbank_content_restriction_pk (user_id)
            ) $charset;";
            self::dbDeltaOrCreate($contentRestrictionTable, $contentSql);
        }

        if (!$boxesOk) {
            $boxesSql = "CREATE TABLE $boxesTable (
                box_id int NOT NULL AUTO_INCREMENT,
                reference varchar(30) NOT NULL,
                is_available tinyint NOT NULL DEFAULT 1,
                outer_width varchar(30) NOT NULL,
                outer_depth varchar(30) NOT NULL,
                outer_length varchar(30) NOT NULL,
                thickness varchar(30) NOT NULL DEFAULT '0.20',
                inner_length varchar(30) NOT NULL,
                inner_width varchar(30) NOT NULL,
                inner_depth decimal(30,0) NOT NULL,
                max_weight int NOT NULL,
                empty_weight int NOT NULL,
                cost float(4,2) DEFAULT 0.00,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (box_id),
                UNIQUE KEY reference (reference)
            ) $charset;";
            self::dbDeltaOrCreate($boxesTable, $boxesSql);
        }

        // PB-1126: subscription change history (admin).
        if (!$logOk) {
            \RM_PagBank\Connect\Recurring\RecurringChangelog::ensureTable();
        }

        $done = true;
    }

    /**
     * Run dbDelta and fall back to a direct CREATE if the table is still missing.
     */
    private static function dbDeltaOrCreate(string $table_name, string $sql): void
    {
        global $wpdb;

        dbDelta($sql);

        if (self::tableExists($table_name)) {
            return;
        }

        // Rare: dbDelta parsed but did not execute (host quirks). Last resort.
        $wpdb->query($sql);
        if (!self::tableExists($table_name) && $wpdb->last_error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('PagBank Connect: failed creating table ' . $table_name . ': ' . $wpdb->last_error);
        }
    }

    public static function upgrade()
    {
        global $wpdb;
        $recurringTable = $wpdb->prefix . 'pagbank_recurring';
        $stored_version = get_option('pagbank_db_version');

        // Always heal missing tables before versioned migrations.
        self::ensureSchemaTables();

        if (version_compare($stored_version, '4.12', '<')) {
            // Check if table exists before trying to modify it
            if (self::tableExists($recurringTable)) {
                if ($wpdb->get_var("SHOW COLUMNS FROM $recurringTable LIKE 'recurring_initial_fee'") !== 'recurring_initial_fee') { //if column recurring_initial_fee does not exist
                    $sql = "ALTER TABLE $recurringTable
                            ADD COLUMN recurring_initial_fee float(8, 2) null comment 'Initial fee to be charged on the first payment' AFTER recurring_amount,
                            ADD COLUMN recurring_trial_period int null comment 'Number of days to wait before charging the first fee' AFTER recurring_initial_fee,
                            ADD COLUMN recurring_discount_amount float(8, 2) null comment 'Discount amount to be applied to the recurring amount' AFTER recurring_trial_period,
                            ADD COLUMN recurring_discount_cycles int null comment 'Number of cycles to apply the discount' AFTER recurring_discount_amount;
                            ";

                    $wpdb->query($sql);
                }
            }
            update_option('pagbank_db_version', '4.12');
        }

        if (version_compare($stored_version, '4.13', '<')) {
            $settingsTable = $wpdb->prefix . 'options';
            $settings = get_option('woocommerce_rm-pagbank_settings');

            if (!$settings) {
                update_option('pagbank_db_version', '4.13');
                return;
            }

            $generalSettings = array();
            $recurringSettings = array();
            $ccSettings = array();
            $pixSettings = array();
            $boletoSettings = array();
            foreach ($settings as $key => $setting) {
                if (strpos($key,'cc_') !== false) {
                    $ccSettings[$key] = $setting;
                    continue;
                }
                if (strpos($key,'pix_') !== false) {
                    $pixSettings[$key] = $setting;
                    continue;
                }
                if (strpos($key,'boleto_') !== false) {
                    $boletoSettings[$key] = $setting;
                    continue;
                }
                if (strpos($key,'recurring_') !== false) {
                    $recurringSettings[$key] = $setting;
                    continue;
                }

                $generalSettings[$key] = $setting;
            }

            if (isset($ccSettings['cc_enabled'])) {
                $ccSettings['enabled'] = $ccSettings['cc_enabled'];
                unset($ccSettings['cc_enabled']);
            }
            if (isset($pixSettings['pix_enabled'])) {
                $pixSettings['enabled'] = $pixSettings['pix_enabled'];
                unset($pixSettings['pix_enabled']);
            }
            if (isset($boletoSettings['boleto_enabled'])) {
                $boletoSettings['enabled'] = $boletoSettings['boleto_enabled'];
                unset($boletoSettings['boleto_enabled']);
            }

            if (isset($ccSettings['cc_title'])) {
                $ccSettings['title'] = $ccSettings['cc_title'];
                unset($ccSettings['cc_title']);
            }
            if (isset($pixSettings['pix_title'])) {
                $pixSettings['title'] = $pixSettings['pix_title'];
                unset($pixSettings['pix_title']);
            }
            if (isset($boletoSettings['boleto_title'])) {
                $boletoSettings['title'] = $boletoSettings['boleto_title'];
                unset($boletoSettings['boleto_title']);
            }

            if (isset($generalSettings['hide_id_unavailable'])) {
                $generalSettings['hide_if_unavailable'] = $generalSettings['hide_id_unavailable'];
            }

            $generalSettings = serialize($generalSettings);
            $ccSettings = $ccSettings;
            $pixSettings = $pixSettings;
            $boletoSettings = $boletoSettings;

            // Idempotency: if main option was already migrated (no cc_*/pix_*/boleto_* keys), the split
            // arrays are empty. Do NOT overwrite existing gateway options with empty arrays — that would
            // wipe 'enabled' and cause payment methods to disappear from checkout. Only set DB version.
            $alreadyMigrated = (count($ccSettings) === 0 && count($pixSettings) === 0 && count($boletoSettings) === 0);
            if ($alreadyMigrated) {
                update_option('pagbank_db_version', '4.13');
                return;
            }

            $wpdb->update(
                $settingsTable,
                ['option_value' => $generalSettings],
                ['option_name' => 'woocommerce_rm-pagbank_settings']
            );

            // Use update_option which automatically handles INSERT or UPDATE
            // This prevents duplicate key errors
            update_option('woocommerce_rm-pagbank-cc_settings', $ccSettings);
            update_option('woocommerce_rm-pagbank-pix_settings', $pixSettings);
            update_option('woocommerce_rm-pagbank-boleto_settings', $boletoSettings);

            foreach ($recurringSettings as $key => $setting) {
                $key = 'woocommerce_rm-pagbank-' . $key;
                update_option($key, $setting);
            }

            update_option('pagbank_db_version', '4.13');
        }
        
        if (version_compare($stored_version, '4.25', '<')) {
            $contentRestrictionTable = $wpdb->prefix . 'pagbank_content_restriction';
            // Table creation is handled by ensureSchemaTables(); only bump when present.
            if (self::tableExists($contentRestrictionTable)) {
                update_option('pagbank_db_version', '4.25');
            }
        }

        if (version_compare($stored_version, '4.27', '<')) {
            // Check if table exists before trying to modify it
            if (self::tableExists($recurringTable)) {
                if ($wpdb->get_var("SHOW COLUMNS FROM $recurringTable LIKE 'recurring_max_cycles'") !== 'recurring_max_cycles') {
                    $sql = "ALTER TABLE $recurringTable
                        ADD COLUMN recurring_max_cycles int null comment 'Maximum number of billing cycles' AFTER recurring_discount_cycles;";
                    $wpdb->query($sql);
                }
            }
            update_option('pagbank_db_version', '4.27');
        }

        if (version_compare($stored_version, '4.28', '<')) {
            // Check if table exists before trying to modify it
            if (self::tableExists($recurringTable)) {
                // Check if column already exists to avoid errors
                if ($wpdb->get_var("SHOW COLUMNS FROM $recurringTable LIKE 'retry_attempts_remaining'") !== 'retry_attempts_remaining') {
                    $sql = "ALTER TABLE $recurringTable
                            ADD COLUMN retry_attempts_remaining int null comment 'Number of billing attempts remaining on suspended subscriptions' AFTER suspended_at;
                            ";

                    $wpdb->query($sql);
                }
            }
            update_option('pagbank_db_version', '4.28');
        }

        if (version_compare($stored_version, '4.29', '<')) {
            $boxesTable = $wpdb->prefix . 'pagbank_ef_boxes';
            // Table creation is handled by ensureSchemaTables(); only bump when present.
            if (self::tableExists($boxesTable)) {
                update_option('pagbank_db_version', '4.29');
            }
        }

        // Remove legacy installment option "external" (PagBank account settings) → buyer.
        if (version_compare((string) $stored_version, '5.0.0', '<')) {
            foreach (['woocommerce_rm-pagbank-cc_settings', 'woocommerce_rm-pagbank_settings'] as $optionName) {
                $settings = get_option($optionName);
                if (!is_array($settings)) {
                    continue;
                }
                if (($settings['cc_installment_options'] ?? '') === 'external') {
                    $settings['cc_installment_options'] = 'buyer';
                    update_option($optionName, $settings);
                }
            }
            update_option('pagbank_db_version', '5.0.0');
        }

        // PB-1114: columns used by recurring PIX (payment link e-mail + generated cycle order).
        if (version_compare((string) get_option('pagbank_db_version'), '5.2.0', '<')) {
            if (self::tableExists($recurringTable)) {
                $pixColumns = [
                    'pix_link_hash'       => 'varchar(64) NULL',
                    'pix_link_expires_at' => 'datetime NULL',
                    'pix_notified_for'    => 'datetime NULL',
                    'pix_pending_order_id' => 'int NULL',
                ];
                foreach ($pixColumns as $column => $definition) {
                    if ($wpdb->get_var("SHOW COLUMNS FROM $recurringTable LIKE '$column'") !== $column) {
                        $wpdb->query("ALTER TABLE $recurringTable ADD COLUMN $column $definition");
                    }
                }
                update_option('pagbank_db_version', '5.2.0');
            }
        }

        // PB-1125: cycle_due_at = business due date (retry cron only moves next_bill_at).
        if (version_compare((string) get_option('pagbank_db_version'), '5.2.2', '<')) {
            if (self::tableExists($recurringTable)) {
                if ($wpdb->get_var("SHOW COLUMNS FROM $recurringTable LIKE 'cycle_due_at'") !== 'cycle_due_at') {
                    $wpdb->query("ALTER TABLE $recurringTable ADD COLUMN cycle_due_at datetime NULL");
                }
                // Best-effort backfill: existing rows use current next_bill_at as due reference.
                $wpdb->query(
                    "UPDATE $recurringTable SET cycle_due_at = next_bill_at
                     WHERE cycle_due_at IS NULL OR cycle_due_at = '0000-00-00 00:00:00'"
                );
                update_option('pagbank_db_version', '5.2.2');
            }
        }

        // PB-1125: rename billing calendar option (recovery → global calendar).
        if (version_compare((string) get_option('pagbank_db_version'), '5.2.3', '<')) {
            $oldOpt = 'woocommerce_rm-pagbank-recurring_billing_date_on_recovery';
            $newOpt = 'woocommerce_rm-pagbank-recurring_billing_calendar';
            $oldVal = get_option($oldOpt, false);
            if ($oldVal !== false && get_option($newOpt, false) === false) {
                update_option($newOpt, $oldVal);
            }
            if ($oldVal !== false) {
                delete_option($oldOpt);
            }
            update_option('pagbank_db_version', '5.2.3');
        }

        // PB-1126: recurring change log table.
        if (version_compare((string) get_option('pagbank_db_version'), '5.2.4', '<')) {
            \RM_PagBank\Connect\Recurring\RecurringChangelog::ensureTable();
            if (self::tableExists($wpdb->prefix . 'pagbank_recurring_log')) {
                update_option('pagbank_db_version', '5.2.4');
            }
        }
    }

    public static function uninstall()
    {
        global $wpdb;
        $recurringTable = $wpdb->prefix . 'pagbank_recurring';
        $wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS $recurringTable"));
    }

    public static function deactivate()
    {
        $timestamp = wp_next_scheduled('rm_pagbank_cron_process_recurring_payments');
        wp_unschedule_event($timestamp, 'rm_pagbank_cron_process_recurring_payments');
    }

    /**
     * Process the feedback response from user when deactivating the plugin
     * @return void
     */
    public static function deactivateFeedback()
    {
        if (!isset($_REQUEST['nonce']) || !wp_verify_nonce($_REQUEST['nonce'], 'pagbank_connect_send_feedback')) {
            wp_send_json_error(
                [
                    'error' => __(
                        'Chave de formulário inválida. '.'Recarregue a página e tente novamente.',
                        'pagbank-connect'
                    ),
                ],
                400
            );
        }
        parse_str($_REQUEST['feedback'], $formData);

        if (isset($formData['selected-reason']) || isset($formData['comment'])) {
            $reason = $formData['selected-reason'];
            $commment = $formData['comment'] ?? '';
            $openTicket = $formData['autorizaContato'] ?? false;
            $siteUrl = get_site_url();

            /** @var WP_User $currentUser */
            $currentUser = wp_get_current_user();
            $email = $currentUser->user_email;

            $url = 'https://docs.google.com/forms/d/e/1FAIpQLSd4cTW1fWcFZwhJmoICTVc9--rEggj-aJMAqpxv6KFf9dIOjw/'
                .'formResponse?&submit=Submit?usp=pp_url';

            $params = http_build_query([
                'entry.160403419' => $reason,
                'entry.581422256' => $email,
                'entry.1295704444' => $siteUrl,
                'entry.715814172' => $openTicket ? 'Sim' : 'Não',
                'entry.1095777573' => Params::getConfig('connect_key'),
                'entry.16669314' => 'WooCommerce',
                'entry.760515818' => WC()->version,
                'entry.764056986' => WC_PAGSEGURO_CONNECT_VERSION,
                'entry.817525399' => $commment

            ]);
            $url .= '&' . $params;
            wp_remote_get($url, [
                'user-agent' => 'WooCommerce / PB Integracoes',
            ]);
        }
    }

    public static function removeOtherPaymentMethodsWhenRecurring()
    {
        // Check if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            return;
        }

        // Restriction is applied by recurringRestrictPaymentMethod (always hooked).
        // Historically this also added a second filter; keep the hook for BC.
    }

    public static function recurringRestrictPaymentMethod($gateways)
    {
        $recHelper = new Recurring();
        $isCartRecurring = $recHelper->isCartRecurring();
        if ($isCartRecurring) {
            $out = [];
            $ccId = Connect::DOMAIN . '-cc';
            $checkoutPbId = Connect::DOMAIN . '-checkout-pb';
            if (isset($gateways[$ccId])) {
                $out[$ccId] = $gateways[$ccId];
            } else {
                $cc = new StandaloneCc();
                $cc->id = $ccId;
                $out[$ccId] = $cc;
            }
            // PB-1114: PIX only when selected in the recurring settings (Vindi only).
            $pixId = Connect::DOMAIN . '-pix';
            if (isset($gateways[$pixId]) && Connect\Recurring\RecurringPix::isAcceptedForCart()) {
                $out[$pixId] = $gateways[$pixId];
            }
            // Checkout PB only when recurrence maps to API MONTH|YEAR length 1.
            if (
                isset($gateways[$checkoutPbId])
                && !$recHelper->cartHasUnsupportedCheckoutPbRecurrence()
            ) {
                $out[$checkoutPbId] = $gateways[$checkoutPbId];
            }
            return $out;
        }
        // Non-recurring cart: still hide Checkout PB if a recurring line somehow does not map.
        $checkoutPbId = Connect::DOMAIN . '-checkout-pb';
        if (
            isset($gateways[$checkoutPbId])
            && $recHelper->cartHasUnsupportedCheckoutPbRecurrence()
        ) {
            unset($gateways[$checkoutPbId]);
        }
        return $gateways;
    }

    /**
     * Add order metadata to the API response with PagBank related information
     * @param $response
     * @param $order
     * @param $request
     *
     * @return mixed
     */
    public static function addOrderMetaToApiResponse( $response, $order, $request ) {
        // Check if there's a request for the meta
        if ( empty( $request['include_meta'] ) || 'true' !== $request['include_meta'] ) {
            return $response;
        }

        // Get all metadata for the order
        $meta_data = $order->get_meta_data();
        $meta_array = array();

        foreach ( $meta_data as $meta ) {
            if (strpos($meta->key, 'pagbank') === false) {
                continue;
            }
            // Each item in meta_data is an instance of the WC_Meta_Data class
            $meta_array[ $meta->key ] = $meta->value;
        }

        // Add the meta data array to the response
        $response->data['meta_data'] = array_merge_recursive($response->data['meta_data'], $meta_array);

        return $response;
    }

    /**
     * Hide Pay/Cancel on thank-you and My Account while a PagBank/Vindi order awaits payment
     * (pending/on-hold). Customers reusing Pay were creating duplicate charges on WAITING cards.
     *
     * @param array     $actions
     * @param \WC_Order $order
     * @return array
     */
    public static function hidePendingOrderPayCancelActions($actions, $order): array
    {
        if (!is_array($actions) || !$order instanceof \WC_Order) {
            return is_array($actions) ? $actions : [];
        }

        $method = (string) $order->get_payment_method();
        if ($method === '' || strpos($method, self::DOMAIN) !== 0) {
            return $actions;
        }

        if (!$order->has_status(['pending', 'on-hold'])) {
            return $actions;
        }

        unset($actions['pay'], $actions['cancel']);

        return $actions;
    }

    /**
     * Whether a given payment method is currently selected (blocks: rm-pagbank-pix / rm-pagbank-boleto;
     * legacy: rm-pagbank + ps_connect_method=pix|boleto). Checks POST and post_data first so update_order_review
     * AJAX applies the fee before session is updated.
     *
     * @param string      $gatewayId Gateway ID (e.g. 'rm-pagbank-pix', 'rm-pagbank-boleto').
     * @param string|null $subMethod  Legacy sub-method when gateway is rm-pagbank (e.g. 'pix', 'boleto').
     * @return bool
     */
    public static function isPaymentMethodSelected(string $gatewayId, ?string $subMethod = null): bool
    {
        $post_method = null;
        $post_data_parsed = null;

        if (!empty($_POST['payment_method'])) {
            $post_method = sanitize_text_field(wp_unslash($_POST['payment_method']));
        }
        if ($post_method === null && !empty($_POST['post_data']) && is_string($_POST['post_data'])) {
            parse_str(wp_unslash($_POST['post_data']), $post_data_parsed);
            $post_method = isset($post_data_parsed['payment_method']) ? sanitize_text_field($post_data_parsed['payment_method']) : null;
        }
        if ($post_data_parsed === null && !empty($_POST['post_data']) && is_string($_POST['post_data'])) {
            parse_str(wp_unslash($_POST['post_data']), $post_data_parsed);
        }

        if ($post_method !== null) {
            if ($post_method === $gatewayId) {
                return true;
            }
            if ($post_method === self::DOMAIN && $subMethod !== null) {
                $sub = false;
                if (!empty($_POST['ps_connect_method']) && sanitize_text_field(wp_unslash($_POST['ps_connect_method'])) === $subMethod) {
                    $sub = true;
                }
                if (!$sub && is_array($post_data_parsed) && isset($post_data_parsed['ps_connect_method']) && $post_data_parsed['ps_connect_method'] === $subMethod) {
                    $sub = true;
                }
                if ($sub) {
                    return true;
                }
            }
            if ($post_method !== $gatewayId && $post_method !== self::DOMAIN) {
                return false;
            }
        }

        $chosen = WC()->session ? WC()->session->get('chosen_payment_method', '') : '';
        if ($chosen === $gatewayId) {
            return true;
        }
        // Blocks Store API: session may not have chosen_payment_method yet while the UI
        // already shows the first gateway as selected — align fees with that default.
        if ($chosen === '' && class_exists(PaymentUtils::class)) {
            $cart = WC()->cart;
            if ($cart && isset($cart->cart_context) && 'store-api' === $cart->cart_context) {
                $defaultMethod = PaymentUtils::get_default_payment_method();
                if ($defaultMethod === $gatewayId) {
                    return true;
                }
            }
        }
        if ($chosen !== self::DOMAIN) {
            return false;
        }
        if ($subMethod !== null && !empty($_POST['ps_connect_method']) && sanitize_text_field(wp_unslash($_POST['ps_connect_method'])) === $subMethod) {
            return true;
        }
        if ($subMethod !== null && is_array($post_data_parsed) && isset($post_data_parsed['ps_connect_method']) && $post_data_parsed['ps_connect_method'] === $subMethod) {
            return true;
        }
        if ($subMethod !== null && $post_data_parsed === null && !empty($_POST['post_data']) && is_string($_POST['post_data'])) {
            parse_str(wp_unslash($_POST['post_data']), $post_data_parsed);
            return is_array($post_data_parsed) && isset($post_data_parsed['ps_connect_method']) && $post_data_parsed['ps_connect_method'] === $subMethod;
        }
        return false;
    }

    /**
     * Adds PIX/Boleto discount fees when the respective method is selected at checkout.
     * Called from woocommerce_cart_calculate_fees; tries each method that has discount configured.
     *
     * @param \WC_Cart $cart Cart instance.
     * @return void
     */
    public static function addPaymentMethodDiscountFees($cart): void
    {
        self::addDiscountAsFeeForMethod($cart, 'pix');
        self::addDiscountAsFeeForMethod($cart, 'boleto');
    }

    /**
     * Adds discount as a cart fee (negative) for one payment method when it is selected.
     *
     * @param \WC_Cart $cart  Cart instance.
     * @param string   $method 'pix' or 'boleto'.
     * @return void
     */
    protected static function addDiscountAsFeeForMethod($cart, string $method): void
    {
        if (function_exists('is_cart') && is_cart()) {
            return;
        }
        // PB-1114: the PIX discount would be baked into the recurring amount of every next cycle.
        if ((new Recurring())->isCartRecurring($cart)) {
            return;
        }
        $config = [
            'pix'    => [
                'enabled'    => Params::getPixConfig('enabled') === 'yes',
                'discount'   => Params::getPixConfig('pix_discount', 0),
                'excludes'   => Params::getPixConfig('pix_discount_excludes_shipping', 'no') === 'yes',
                'title'      => Params::getPixConfig('title', __('PIX', 'pagbank-connect')),
                'gateway_id' => 'rm-pagbank-pix',
                'sub_method' => 'pix',
                'fee_id'     => Pix::DISCOUNT_FEE_ID,
            ],
            'boleto' => [
                'enabled'    => Params::getBoletoConfig('enabled') === 'yes',
                'discount'   => Params::getBoletoConfig('boleto_discount', 0),
                'excludes'   => Params::getBoletoConfig('boleto_discount_excludes_shipping', 'no') === 'yes',
                'title'      => Params::getBoletoConfig('title', __('Boleto', 'pagbank-connect')),
                'gateway_id' => 'rm-pagbank-boleto',
                'sub_method' => 'boleto',
                'fee_id'     => Boleto::DISCOUNT_FEE_ID,
            ],
        ];
        if (!isset($config[$method])) {
            return;
        }
        $c = $config[$method];
        if (!$c['enabled'] || !self::isPaymentMethodSelected($c['gateway_id'], $c['sub_method'])) {
            return;
        }
        if (!Params::getDiscountType($c['discount'])) {
            return;
        }
        $cartTotal = (float) $cart->get_cart_contents_total() + (float) $cart->get_shipping_total();
        $shippingTotal = (float) $cart->get_shipping_total();
        $discountContext = [
            'method'            => $method,
            'gateway_id'        => $c['gateway_id'],
            'sub_method'        => $c['sub_method'],
            'fee_id'            => $c['fee_id'],
            'title'             => $c['title'],
            'config_discount'   => $c['discount'],
            'excludes_shipping' => $c['excludes'],
            'cart_total'        => $cartTotal,
            'shipping_total'    => $shippingTotal,
        ];

        /** 
         * @since 4.55.0
         * @param bool                         $should_apply Default true when gateway discount applies.
         * @param \WC_Cart                     $cart
         * @param array<string, mixed>         $discountContext Keys: method (pix|boleto), gateway_id, sub_method,
         */
        if (!apply_filters('pagbank_connect_should_apply_payment_method_discount', true, $cart, $discountContext)) {
            return;
        }

        $discount = Params::getDiscountValueForTotal($c['discount'], $cartTotal, $c['excludes'], $shippingTotal);

        /** @since 4.55.0
         *
         * Override the PIX/Boleto discount amount (store currency). Context keys match those passed to
         * pagbank_connect_should_apply_payment_method_discount.
         *
         * @param float                              $discount        Amount before cap (from gateway settings).
         * @param \WC_Cart                           $cart
         * @param array<string, mixed>               $discount_context
         */
        $discount = (float) apply_filters('pagbank_connect_payment_method_discount_amount', $discount, $cart, $discountContext);

        $discount = max(0.0, $discount);
        if ($discount <= 0) {
            return;
        }

        /** Do not exceed the base used for percentage discounts (shipping excluded when configured). */
        $discountBaseCap = $c['excludes']
            ? max(0.0, $cartTotal - $shippingTotal)
            : max(0.0, $cartTotal);
        if ($discountBaseCap > 0 && $discount > $discountBaseCap) {
            $discount = $discountBaseCap;
        }

        $discountLabel = __('Desconto', 'pagbank-connect') . ' ' . $c['title'];
        $cart->fees_api()->add_fee([
            'id'        => $c['fee_id'],
            'name'      => $discountLabel,
            'amount'    => -$discount,
            'taxable'   => false,
            'tax_class' => '',
        ]);
    }

    /**
     * Get order status (used for automatically update pix payment on the success page)
     * @return void
     */
    public static function getOrderStatus()
    {
        $orderId = $_GET['order_id'] ?? null;
        if (!$orderId) {
            wp_send_json_error(__('Pedido não encontrado', 'pagbank-connect'));
        }

        $order = wc_get_order((int)$orderId);
        if (!$order) {
            wp_send_json_error(__('Pedido não encontrado', 'pagbank-connect'));
        }

        $status = $order->get_status();
        wp_send_json_success($status);    
    }

    /**
     * When skip_processing_virtual is enabled, treat virtual and/or downloadable line items
     * as not needing processing so payment_complete() moves the order to completed.
     *
     * WooCommerce core only auto-completes items that are both virtual AND downloadable.
     * Merchants often mark ebooks as downloadable without checking Virtual — still digital.
     *
     * @param bool        $needsProcessing
     * @param \WC_Product $product
     * @param int         $orderId
     *
     * @return bool
     */
    public static function orderItemNeedsProcessing($needsProcessing, $product, $orderId)
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order) {
            return $needsProcessing;
        }

        $paymentMethod = (string) $order->get_payment_method();
        if (strpos($paymentMethod, 'rm-pagbank') === false) {
            return $needsProcessing;
        }

        if (Params::getConfig('skip_processing_virtual') !== 'yes') {
            return $needsProcessing;
        }

        if (!$product instanceof \WC_Product) {
            return $needsProcessing;
        }

        // Digital goods: virtual, downloadable, or both.
        if ($product->is_virtual() || $product->is_downloadable()) {
            return false;
        }

        return $needsProcessing;
    }
    
    private static function addPagBankMenu()
    {
        add_action('admin_menu', [MenuPagBank::class, 'addPagBankMenu']);
        add_action('admin_menu', [MenuPagBank::class, 'addPagBankSubmenuItems']);
        add_action('admin_enqueue_scripts', [MenuPagBank::class, 'adminPagesStyle']);
    }

    public static function forceOrderUpdate()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(__('Você não tem permissão para acessar esta página.', 'pagbank-connect'));
        }

        $order_id = filter_input(INPUT_GET, 'order_id', FILTER_SANITIZE_NUMBER_INT);
        $pagbank_order_id = isset($_GET['pagbank_order_id']) ? sanitize_text_field($_GET['pagbank_order_id']) : '';

        if (empty($pagbank_order_id) || empty($order_id)) {
            wp_send_json_error(__('Faltando order_id ou pagbank_order_id', 'pagbank-connect'));
        }

        $order = wc_get_order($order_id);
        $metaOrderId = (string) OrderMeta::get($order, 'order_id');
        $metaCheckoutId = (string) OrderMeta::get($order, 'checkout_id');
        $idMatches = $order
            && (
                $metaOrderId === $pagbank_order_id
                || $metaCheckoutId === $pagbank_order_id
            );

        if (!$idMatches) {
            wp_send_json_error(__('Pedido não encontrado', 'pagbank-connect'));
        }

        $edit_order_url = admin_url('post.php?post=' . $order_id . '&action=edit');
        if (function_exists('wc_get_order') && class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $edit_order_url = admin_url('admin.php?page=wc-orders&action=edit&id=' . $order_id);
        }

        try {
            $orderData = Api::getOrderData($pagbank_order_id);
        } catch (\Exception $e) {
            $order->add_order_note(
                __('Erro ao consultar pedido/checkout: ', 'pagbank-connect') . $e->getMessage(),
                false,
                true
            );
            return wp_redirect($edit_order_url);
        }

        if (empty($orderData) || empty($orderData['id'])) {
            $hint = Api::isCheckoutSessionId($pagbank_order_id)
                ? __('Checkout consultado, mas ainda sem pedido pago vinculado (order_ids vazio).', 'pagbank-connect')
                : __('Nenhum dado retornado pela API.', 'pagbank-connect');
            $order->add_order_note(
                __('Pedido atualizado manualmente: ', 'pagbank-connect') . $hint,
                false,
                true
            );
            return wp_redirect($edit_order_url);
        }

        // Persist resolved order id when we started from a checkout session id.
        if (Api::isCheckoutSessionId($pagbank_order_id) && !empty($orderData['id'])) {
            OrderMeta::set($order, 'order_id', (string) $orderData['id'], true);
        }

        $md5 = md5(serialize($orderData));
        if (OrderMeta::get($order, '_last_update_md5') == $md5) {
            $order->add_order_note(
                __('Pedido atualizado manualmente mas nada mudou desde o último update.', 'pagbank-connect'),
                false,
                true
            );
            return wp_redirect($edit_order_url);
        }

        $order->add_order_note(
            __('Pedido atualizado manualmente.', 'pagbank-connect'),
            false,
            true
        );
        $orderProcessor = new OrderProcessor();
        try {
            $orderProcessor->updateTransaction($order, $orderData);
        } catch (\Exception $e) {
            $order->add_order_note(
                __('Erro ao atualizar o pedido: ', 'pagbank-connect') . $e->getMessage(),
                false,
                true
            );
        }

        wp_redirect($edit_order_url);
    }

    public static function gatewayOrderFilter($order)
    {
        if (!is_array($order)) {
            return $order;
        }
        $pagbank_ids = array('rm-pagbank-pix', 'rm-pagbank-cc', 'rm-pagbank-boleto', 'rm-pagbank-redirect');
        // First pass: mark positions taken by non-PagBank gateways (e.g. OpenPix forces 0 and 1).
        $used = array();
        foreach ($order as $id => $pos) {
            if (!is_numeric($pos)) {
                continue;
            }
            $p = (int)$pos;
            if (in_array($id, $pagbank_ids, true)) {
                continue;
            }
            $used[$p] = $id;
        }
        $next = 0;
        foreach ($pagbank_ids as $id) {
            if (!isset($order[$id]) || !is_numeric($order[$id])) {
                continue;
            }
            $pos = (int)$order[$id];
            if (isset($used[$pos])) {
                while (isset($used[$next])) {
                    $next++;
                }
                $order[$id] = $next;
                $used[$next] = $id;
                $next++;
            } else {
                $used[$pos] = $id;
                if ($pos >= $next) {
                    $next = $pos + 1;
                }
            }
        }

        return $order;
    }

}

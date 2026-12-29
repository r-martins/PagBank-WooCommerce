<?php

namespace RM_PagBank\Helpers;

use Exception;
use RM_PagBank\Connect;
use RM_PagBank\Object\Address;
use WC_Order;
use WP_Error;
use RM_PagBank\Helpers\OrderMeta;

/**
 * Helper Params - used to extract information from order to build api requests
 *
 * @author    Ricardo Martins <ricardo@magenteiro.com>
 * @copyright 2023 Magenteiro
 * @package   RM_PagBank\Helpers
 */
class Params
{
    /**
     * @var array<string, mixed>|null
     */
    private static $ccFormFieldDefaults = null;

    /**
     * Defaults from admin form fields (same keys as stored in woocommerce_rm-pagbank-cc_settings).
     *
     * @return array<string, mixed>
     */
    private static function getCcFormFieldDefaults(): array
    {
        if (null !== self::$ccFormFieldDefaults) {
            return self::$ccFormFieldDefaults;
        }

        $fieldsPath = dirname(__DIR__, 2) . '/admin/views/settings/cc-fields.php';
        if (! is_readable($fieldsPath)) {
            self::$ccFormFieldDefaults = [];

            return self::$ccFormFieldDefaults;
        }

        /** @var array<string, array<string, mixed>> $fields */
        $fields = include $fieldsPath;
        if (! is_array($fields)) {
            self::$ccFormFieldDefaults = [];

            return self::$ccFormFieldDefaults;
        }

        $defaults = [];
        foreach ($fields as $fieldKey => $fieldDef) {
            if (is_array($fieldDef) && array_key_exists('default', $fieldDef)) {
                $defaults[ (string) $fieldKey ] = $fieldDef['default'];
            }
        }

        self::$ccFormFieldDefaults = $defaults;

        return self::$ccFormFieldDefaults;
    }

    /**
     * Extract phone number and return an array with the phone object to be used in the request
     *
     * @see https://dev.pagseguro.uol.com.br/reference/phone-object
     *
     * @param $order WC_Order
     *
     * @return array
     */
    public static function extractPhone(WC_Order $order):array
    {
        $full_phone = $order->get_billing_phone();
        $clean_phone = preg_replace('/[^0-9]/', '', $full_phone);
        $ddd = substr($clean_phone, 0, 2);
        $number = substr($clean_phone, 2);

        return [
            'country' => '55',
            'area' => $ddd,
            'number' => $number,
            'type' => (strlen($number) == 9) ? 'MOBILE' : 'HOME'
		];
    }

    /**
     * @param $string
     *
     * @return array|string|string[]|null
     */
    public static function removeNonNumeric($string)
    {
        return preg_replace('/[^0-9]/', '', $string);
    }

    /**
     * Converts the amount to cents
     * @param $amount
     *
     * @return int
     */
    public static function convertToCents($amount): int
	{
        if ( ! is_numeric($amount) )
            return 0;

        $return = number_format($amount, 2, '', '');

        //remove leading 0
        $return = ltrim($return, '0');
        return (int)$return;
    }

    public static function getIntegrationsConfig(string $key, $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-integrations_settings', []);
        if (! is_array($settings)) {
            $settings = [];
        }

        if (array_key_exists($key, $settings)) {
            return $settings[$key];
        }

        return $default;
    }

    /**
     * @param $key
     * @param string $default
     *
     * @return mixed|string
     */
    public static function getConfig($key, string $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank_settings');
        if (isset($settings[$key])){
            return $settings[$key];
        }
        return $default;
    }

    /**
     * Credit card gateway setting: saved value if present, else form field default from cc-fields.php, else $default.
     *
     * @param string $key Setting key (same as WooCommerce gateway option key).
     * @param mixed  $default Final fallback when the key is absent from saved settings and has no form default.
     *
     * @return mixed
     */
    public static function getCcConfig(string $key, $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-cc_settings', []);
        if (! is_array($settings)) {
            $settings = [];
        }

        if (array_key_exists($key, $settings)) {
            return $settings[ $key ];
        }

        $formDefaults = self::getCcFormFieldDefaults();
        if (array_key_exists($key, $formDefaults)) {
            return $formDefaults[ $key ];
        }

        return $default;
    }

    /**
     * @param $key
     * @param string $default
     *
     * @return mixed|string
     */
    public static function getPixConfig($key, string $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-pix_settings');
        if (isset($settings[$key])){
            return $settings[$key];
        }
        return $default;
    }

    /**
     * @param $key
     * @param string $default
     *
     * @return mixed|string
     */
    public static function getBoletoConfig($key, string $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-boleto_settings');
        if (isset($settings[$key])){
            return $settings[$key];
        }
        return $default;
    }

    /**
     * @param $key
     * @param string $default
     *
     * @return mixed|string
     */
    public static function getRecurringConfig($key, string $default = '')
    {
        return get_option('woocommerce_rm-pagbank-' . $key, $default);
    }

    public static function getRedirectConfig($key, string $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-redirect_settings');
        if (isset($settings[$key])){
            return $settings[$key];
        }
        return $default;
    }

    /**
     * Checkout PB gateway settings (Vindi hosted checkout).
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public static function getCheckoutPbConfig($key, $default = '')
    {
        $settings = get_option('woocommerce_rm-pagbank-checkout-pb_settings');
        if (is_array($settings) && array_key_exists($key, $settings)) {
            return $settings[$key];
        }
        return $default;
    }

    /**
     * Checkout PB enable mode: disabled | default | payment_method.
     * Migrates legacy checkbox `enabled` when mode was never saved.
     */
    public static function getCheckoutPbMode(): string
    {
        $settings = get_option('woocommerce_rm-pagbank-checkout-pb_settings');
        $mode = '';
        if (is_array($settings) && array_key_exists('checkout_pb_mode', $settings)) {
            $mode = (string) $settings['checkout_pb_mode'];
        }
        if ($mode === '') {
            $legacyEnabled = is_array($settings) && (($settings['enabled'] ?? 'no') === 'yes');
            return $legacyEnabled ? 'payment_method' : 'disabled';
        }
        if (!in_array($mode, ['disabled', 'default', 'payment_method'], true)) {
            return 'disabled';
        }

        return $mode;
    }

    public static function isCheckoutPbEnabled(): bool
    {
        return self::getCheckoutPbMode() !== 'disabled';
    }

    /**
     * https image URL allowed by Checkout PB (png/jpg/jpeg/gif/webp, no SVG).
     */
    public static function isAllowedCheckoutImageUrl(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '' || !preg_match('#^https://#i', $trimmed)) {
            return false;
        }
        try {
            $path = (string) (parse_url($trimmed, PHP_URL_PATH) ?? '');
        } catch (\Throwable $e) {
            return false;
        }
        if (preg_match('#\.svg$#i', $path)) {
            return false;
        }
        return (bool) preg_match('#\.(png|jpe?g|gif|webp)$#i', $path);
    }

    /**
     * Gets the max allowed installments or false if no limit
	 *
     * @return false|int
     */
    public static function getMaxInstallments(){
        $recurringHelper = new Recurring();
        $recurring = $recurringHelper->isCartRecurring();
        if ($recurring){
            return 1; //when recurring, only 1 installment is allowed
        }
        
        //returns false if cc_installments_options_limit_installments == no
        if (self::getCcConfig('cc_installments_options_limit_installments', 'no') == 'no'){
            return false;
        }
        return (int)self::getCcConfig('cc_installments_options_max_installments', 18);
    }

	/**
	 * Get the max installments without interest based on order total and config options.
	 * Returns 0 for buyer interest (default), a fixed number for "fixed",
	 * or the calculated number based on order total for "min_total".
	 * Legacy saved value "external" is treated as buyer.
	 *
	 * @param $orderTotal
	 *
	 * @return int
	 */
	public static function getMaxInstallmentsNoInterest($orderTotal)
    {
        $installment_option = self::getCcConfig('cc_installment_options', 'buyer');
        $value = 0;
        // Removed option "external" (PagBank account settings) — treat as buyer.
        if ($installment_option === 'fixed') {
            $value = (int) self::getCcConfig('cc_installment_options_fixed', 3);
        } elseif ($installment_option === 'min_total') {
            // PB-1084: optional cap on interest-free installments (empty/0 = no cap)
            $value = self::calculateMaxInstallmentsNoInterest(
                $orderTotal,
                (int) self::getCcConfig('cc_installments_options_min_total', 50),
                (int) self::getCcConfig('cc_installments_options_max_no_interest', ''),
                18
            );
        }

        return self::finalizeMaxInstallmentsNoInterest($value, $orderTotal, 'cc', 18, self::getMaxInstallments());
    }

    /**
     * Interest-free installments allowed by "min_total" mode: as many as keep each installment
     * at or above $minInstallment (whole currency units), optionally capped.
     *
     * Works in cents to avoid float rounding (e.g. 299.99 with min 100 => 2, not 3).
     * Returns 0 instead of 1 because the API rejects max_installments_no_interest = 1.
     *
     * @param float|int|string $orderTotal
     * @param int              $minInstallment Minimum installment value (min 5)
     * @param int              $cap            Max interest-free installments; 0 = no cap
     * @param int              $hardMax        Absolute max supported by the payment method
     *
     * @return int
     */
    public static function calculateMaxInstallmentsNoInterest($orderTotal, int $minInstallment, int $cap, int $hardMax): int
    {
        $minCents = max(5, $minInstallment) * 100;
        $installments = intdiv(self::convertToCents($orderTotal), $minCents);
        if ($cap > 0) {
            $installments = min($installments, $cap);
        }
        $installments = min($installments, $hardMax);

        return $installments <= 1 ? 0 : $installments;
    }

    /**
     * Applies the `pagbank_max_installments_no_interest` filter and keeps the final value valid for the API:
     * never above the payment method max or the merchant's installment limit, and never exactly 1.
     *
     * @param int              $value           Interest-free installments computed from settings
     * @param float|int|string $orderTotal
     * @param string           $context         'cc' or 'checkout_pb'
     * @param int              $hardMax         Absolute max supported by the payment method
     * @param false|int        $maxInstallments Merchant installment limit (false = none)
     *
     * @return int
     */
    protected static function finalizeMaxInstallmentsNoInterest(
        int $value,
        $orderTotal,
        string $context,
        int $hardMax,
        $maxInstallments
    ): int {
        if (function_exists('apply_filters')) {
            $value = (int) apply_filters('pagbank_max_installments_no_interest', $value, $orderTotal, $context);
        }

        $value = max(0, min($value, $hardMax));
        if ($maxInstallments) {
            $value = min($value, (int) $maxInstallments);
        }

        return $value === 1 ? 0 : $value;
    }

    /**
     * Max installments for Checkout PB (API v1 caps at 12). False = no limit sent.
     *
     * @return false|int
     */
    public static function getCheckoutPbMaxInstallments()
    {
        $recurringHelper = new Recurring();
        if ($recurringHelper->isCartRecurring()) {
            return 1;
        }

        if (self::getCheckoutPbConfig('checkout_pb_installments_options_limit_installments', 'no') === 'no') {
            return false;
        }

        $max = (int) self::getCheckoutPbConfig('checkout_pb_installments_options_max_installments', 12);

        return max(1, min(12, $max));
    }

    /**
     * Interest-free installments for Checkout PB (buyer / fixed / min_total).
     *
     * @param float|int|string $orderTotal
     * @return int
     */
    public static function getCheckoutPbMaxInstallmentsNoInterest($orderTotal): int
    {
        $installmentOption = (string) self::getCheckoutPbConfig('checkout_pb_installment_options', 'buyer');
        $value = 0;
        if ($installmentOption === 'fixed') {
            $value = (int) self::getCheckoutPbConfig('checkout_pb_installment_options_fixed', 3);
        } elseif ($installmentOption === 'min_total') {
            // PB-1084: optional cap on interest-free installments (empty/0 = no cap)
            $value = self::calculateMaxInstallmentsNoInterest(
                $orderTotal,
                (int) self::getCheckoutPbConfig('checkout_pb_installments_options_min_total', 50),
                (int) self::getCheckoutPbConfig('checkout_pb_installments_options_max_no_interest', ''),
                12
            );
        }

        return self::finalizeMaxInstallmentsNoInterest(
            $value,
            $orderTotal,
            'checkout_pb',
            12,
            self::getCheckoutPbMaxInstallments()
        );
    }

    /**
     * Gets the credit card amount with interest information based on order total and cc used
     * @param $orderTotal
     * @param $bin
     *
     * @return array
     */
    public static function getInstallments($orderTotal, $bin): array
    {
        $return = [];
        $api = new Api();
        $url = 'ws/charges/fees/calculate';
        $params['payment_methods'] = 'CREDIT_CARD';
        $params['value']  = self::convertToCents($orderTotal);
        $params['credit_card_bin'] = $bin;
        
        if (Params::getConfig('is_sandbox') == 'yes') {
            $params['credit_card_bin'] = '555566'; //Because test credit card numbers are not accepted by the API
        }

        if(!$orderTotal || $orderTotal <= 0) {
            return [];
        }

        if ($mi = self::getMaxInstallments()) {
            $params['max_installments'] = $mi;
        }

        $params['max_installments_no_interest'] = self::getMaxInstallmentsNoInterest($orderTotal);

        // Same PHP request (e.g. payment fragment rendering) must not hit fees/calculate twice.
        static $requestCache = [];
        $cacheKey = implode('|', [
            (string) ($params['value'] ?? ''),
            (string) ($params['credit_card_bin'] ?? ''),
            (string) ($params['max_installments'] ?? ''),
            (string) ($params['max_installments_no_interest'] ?? ''),
        ]);
        if (array_key_exists($cacheKey, $requestCache)) {
            return $requestCache[$cacheKey];
        }

        try {
            $installments = $api->get($url, $params, 30);
        } catch (Exception $e) {
            $requestCache[$cacheKey] = [];
            return [];
        }

        if (isset($installments['error_messages'])){
			$return['error'] = $installments['error_messages'][0]['description'] ?? 'Erro ao calcular as parcelas';
            Functions::log('Erro ao calcular as parcelas' . \print_r([$installments['error_messages'], $params], true), 'debug');
        }

        if (isset($installments['payment_methods']['credit_card'])){
            $installments = reset($installments['payment_methods']['credit_card']);
            if ( ! isset($installments['installment_plans'])) {
                $requestCache[$cacheKey] = [];
                return [];
            }


            foreach ($installments['installment_plans'] as $installment){
                //convert values from cents to float with 2 decimals
                $total_amount = number_format($installment['amount']['value'] / 100, 2, '.', '');
                $installment_value = number_format($installment['installment_value'] / 100, 2, '.', '');
                $interest_amount = 0;
				if (isset($installment['amount']['fees']['buyer']['interest']['total'])) {
					$interest_amount = number_format(
						$installment['amount']['fees']['buyer']['interest']['total'] ?? 0 / 100,
						2,
						'.',
						''
					);
                }

                $return[] = [
					'installments' => $installment['installments'],
					'total_amount' => $total_amount,
					'total_amount_raw' => $installment['amount']['value'],
					'installment_amount' => $installment_value,
					'interest_free' => $installment['interest_free'],
					'interest_amount' => $interest_amount,
//					'interest_amount_raw' => $installment['amount']['fees']['buyer']['interest']['total'] ?? 0
					'fees' => $installment['amount']['fees'] ?? []
                ];
            }
        }
        if (function_exists('apply_filters')) {
            $return = apply_filters('pagbank_get_installments', $return, $orderTotal, $bin);
        }
        $requestCache[$cacheKey] = $return;
        return $return;
    }

	/**
	 * Extracts the installment information from the array returned by the API
	 * @param $installments
	 * @param $installmentNumber
	 *
	 * @return false|mixed
	 */
	public static function extractInstallment($installments, $installmentNumber)
	{
		foreach ($installments as $installment) {
			if ($installment['installments'] == $installmentNumber) {
				return $installment;
			}
		}
		return false;
	}

    /**
     * Reject a card installment count the shopper is not allowed to use.
     *
     * The checkout list is limited by the merchant and, for a recurring cart, to 1x.
     * The posted value must match one of those plans. A missing plan must not continue
     * as an interest-free charge.
     *
     * @param int           $selected
     * @param float         $orderTotal
     * @param string        $bin
     * @param WC_Order|null $order
     * @return void
     * @throws Exception
     */
    public static function assertCardInstallmentsAllowed($selected, $orderTotal, $bin, $order = null): void
    {
        $selected = (int) $selected;
        if ($selected < 1 || $selected > 18) {
            throw new Exception(__('Número de parcelas inválido. Escolha uma opção disponível e tente novamente.', 'pagbank-connect'));
        }

        if (self::orderRequiresSingleInstallment($order) && $selected !== 1) {
            throw new Exception(__('A primeira cobrança de uma assinatura deve ser à vista.', 'pagbank-connect'));
        }

        $max = self::getMaxInstallments();
        if ($max !== false && $selected > (int) $max) {
            throw new Exception(__('O número de parcelas escolhido não está disponível para esta loja.', 'pagbank-connect'));
        }

        if ($selected === 1) {
            return;
        }

        $plans = self::getInstallments($orderTotal, $bin);
        if (self::extractInstallment($plans, $selected) === false) {
            throw new Exception(__('O número de parcelas escolhido não está disponível para este pedido.', 'pagbank-connect'));
        }
    }

    /**
     * Recurring initial charges are cash only, including order-pay when the cart is empty.
     *
     * @param WC_Order|null $order
     * @return bool
     */
    public static function orderRequiresSingleInstallment($order = null): bool
    {
        $recurringHelper = new Recurring();
        if ($recurringHelper->isCartRecurring()) {
            return true;
        }
        if (!$order instanceof WC_Order) {
            return false;
        }
        if (OrderMeta::get($order, '_recurring_initial')) {
            return true;
        }
        foreach ($order->get_items() as $item) {
            if (!is_object($item) || !method_exists($item, 'get_product')) {
                continue;
            }
            $product = $item->get_product();
            if ($product && $recurringHelper->isProductRecurring($product)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return if discount config value is a PERCENT or FIXED discount, or false if no discount is to be applied
     * @param $configValue
     *
     * @return false|string FIXED or PERCENT
     */
    public static function getDiscountType($configValue)
    {
        if (empty($configValue)){
            return false;
        }

        if (is_numeric($configValue)){
            return 'FIXED';
        }

        if (strpos($configValue, '%') !== false){
            return 'PERCENT';
        }

        return false;
    }

    /**
     * Return the total discount amount value for the order based on the discount config value (% or fixed)
     *
     * @param string $configValue
     * @param WC_Order $order
     * @param bool $excludesShipping
     *
     * @return float
     */
    public static function getDiscountValue($configValue, $order, $excludesShipping): float
    {
        $orderTotal = $order->get_total();
        if ($excludesShipping) {
            $orderTotal -= $order->get_shipping_total();
        }
        
        $discountType = self::getDiscountType($configValue);
        if (!$discountType) {
            return 0;
        }

        if ('FIXED' == $discountType) {
            return floatval($configValue);
        }

        if ('PERCENT' == $discountType) {
            return floatval($orderTotal) * (floatval($configValue) / 100);
        }

        return 0;
    }

    /**
     * Return the discount amount for a given total (e.g. cart total). Used to display Pix discount in cart/checkout totals.
     *
     * @param string $configValue Discount config (e.g. "5%" or "10.00")
     * @param float $orderTotal Total amount (cart or order total)
     * @param bool $excludesShipping Whether to exclude shipping from the base for percentage calculation
     * @param float $shippingTotal Shipping amount (default 0)
     * @return float
     */
    public static function getDiscountValueForTotal($configValue, $orderTotal, $excludesShipping, $shippingTotal = 0.0): float
    {
        $total = floatval($orderTotal);
        if ($excludesShipping) {
            $total -= floatval($shippingTotal);
        }

        $discountType = self::getDiscountType($configValue);
        if (!$discountType) {
            return 0.0;
        }

        if ('FIXED' == $discountType) {
            return floatval($configValue);
        }

        if ('PERCENT' == $discountType) {
            return $total * (floatval($configValue) / 100);
        }

        return 0.0;
    }

	/**
	 * Gets the message about the discount that will be displayed in the checkout page
	 * @param $method
	 *
	 * @return string
	 */
	public static function getDiscountText($method): string
	{
        $discountConfig = 0;
        switch ($method){
            case 'pix':
                $discountConfig = self::getPixConfig('pix_discount', 0);
                break;
            case 'boleto':
                $discountConfig = self::getBoletoConfig('boleto_discount', 0);
                break;
            case 'cc':
                $discountConfig = self::getCcConfig('cc_discount', 0);
                break;
            case 'redirect':
                $discountConfig = self::getRedirectConfig('redirect_discount', 0);
                break;
            case 'checkout_pb':
                $discountConfig = self::getCheckoutPbConfig('checkout_pb_discount', 0);
                break;
        }
        $discountType = self::getDiscountType($discountConfig);
        if ( ! $discountType || is_wc_endpoint_url('order-pay')) {
            return '';
        }

        if ('pix' === $method || 'boleto' === $method) {
            // Gateway notice reflects admin %/fixed amount only; omit when amount is customized via hook.
            if (has_filter('pagbank_connect_payment_method_discount_amount')) {
                $show_standard_discount_notice = apply_filters(
                    'pagbank_connect_always_show_standard_discount_notice',
                    false,
                    $method
                );
                if (!$show_standard_discount_notice) {
                    return '';
                }
            }
        }

        if ('FIXED' == $discountType){
			return sprintf(
				__('Um desconto de %s será aplicado.', 'pagbank-connect'),
				'<strong>'.wc_price($discountConfig).'</strong>'
			);
        }

        if ('PERCENT' == $discountType){
			return sprintf(
				__('Um desconto de %s será aplicado', 'pagbank-connect'),
				'<strong>'.$discountConfig.'</strong>'
			);
        }

        return '';
    }

    /**
     * Checks if the dynamic ico is accessible or is blocked by some security plugin, firewall or server configuration
     * Saves the response in cache for a day
     * @return bool
     */
    public static function getIsDynamicIcoAccessible(): bool
    {
        $transient_key = 'rm_pagbank_dynamic_ico_accessible';
        $cached_result = get_transient($transient_key);

        if ($cached_result !== false) {
            return $cached_result === '1';
        }

        $isDynamicIcoAccessible = wp_remote_get(
            plugins_url('public/images/payment-icon.php?method=pix', WC_PAGSEGURO_CONNECT_PLUGIN_FILE),
            [
                'timeout' => 10,
                'sslverify' => false,
                'reject_unsafe_urls' => false,
                'user-agent' => 'WooCommerce / PB Integracoes',
            ]
        );

        $result = (wp_remote_retrieve_response_code($isDynamicIcoAccessible) !== 200) ? 0 : 1;

        // Cache the result in a transient for 1 day (24 hours)
        set_transient($transient_key, $result, DAY_IN_SECONDS);

        return $result === 1;
    }

    /**
     * Checks if all required address attributes are not empty
     * @param Address $address
     *
     * @return bool
     */
    public function isAddressValid(Address $address): bool
    {
        $required = [
            'street',
            'number',
            'locality',
            'city',
            'regionCode',
            'country',
            'postalCode',
        ];
        foreach ($required as $field){
            if (empty($address->{'get' . ucfirst($field)}())){
                return false;
            }
        }
        
        return true;
    }


    public static function isPaymentMethodEnabled(string $method): bool
    {
        $recurringHelper = new Recurring();
        $recurring = $recurringHelper->isCartRecurring();
        
        if ($recurring){
            return in_array($method, \RM_PagBank\Connect\Recurring\RecurringPix::acceptedMethods(), true);
        }

        return Params::getConfig($method . '_enabled') == 'yes';
    }

    public static function convertMinutesToHumanTime($minutes) {
        if ($minutes < 60) {
            return sprintf(_n('%d minuto', '%d minutos', intval($minutes), 'pagbank-connect'), $minutes);
        } elseif ($minutes < 1440) {
            $hours = floor($minutes / 60);
            return sprintf(_n('%d hora', '%d horas', intval($hours), 'pagbank-connect'), $hours);
        } elseif ($minutes < 43200) {
            $days = floor($minutes / 1440);
            return sprintf(_n('%d dia', '%d dias', intval($days), 'pagbank-connect'), $days);
        } elseif ($minutes < 259200) {
            $months = floor($minutes / 43200);
            return sprintf(_n('%d mês', '%d meses', intval($months), 'pagbank-connect'), $months);
        } else {
            return sprintf(_n('%d mês', '%d meses', 6, 'pagbank-connect'), 6);
        }
    }
}

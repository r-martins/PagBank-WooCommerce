<?php

namespace RM_PagBank\Helpers;

/**
 * Sensitive gateway settings are limited to users who can manage WordPress options.
 *
 * Shop managers have manage_woocommerce and can keep operating the store.
 * They must not read or change credentials, split, success-page scripts, risk flags, or 3DS.
 */
class AdminAccess
{
    public const SANDBOX_CLEAR_NONCE = 'rm_pagbank_remove_sandbox_recurring';

    /**
     * @return bool
     */
    public static function canManageSensitiveSettings(): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Hide sensitive fields only while an admin or REST user is looking at settings.
     * Checkout and cron keep the full field list; stored options are unchanged.
     */
    public static function shouldRestrictSettingsUi(): bool
    {
        if (self::canManageSensitiveSettings()) {
            return false;
        }

        if (is_admin()) {
            return true;
        }

        return defined('REST_REQUEST') && REST_REQUEST;
    }

    /**
     * @return list<string>
     */
    public static function generalSensitiveKeys(): array
    {
        return [
            'connect_key',
            'public_key',
            'public_key_created_at',
            'is_sandbox',
            'pagbank_partner',
            'template_code',
            'split_payments_enabled',
            'split_payments_primary_account_id',
            'split_payments_receivers',
            'success_behavior',
            'success_behavior_url',
            'success_behavior_js',
            'hide_items',
            'hash_email_active',
            'shipping_param',
        ];
    }

    /**
     * Form fields hidden from the general settings screen.
     *
     * @return list<string>
     */
    public static function generalSensitiveFormKeys(): array
    {
        return [
            'connect_key',
            'shipping_param',
            'success_behavior',
            'success_behavior_url',
            'success_behavior_js',
            'hide_items',
            'hash_email_active',
            'split_payments_section',
            'split_payments_enabled',
            'split_payments_primary_account_id',
            'split_payments_receivers',
        ];
    }

    /**
     * @return list<string>
     */
    public static function cardSensitiveKeys(): array
    {
        return [
            'cc_3ds',
            'cc_3ds_allow_continue',
            'cc_3ds_retry',
        ];
    }

    /**
     * Dokan split keys stored in woocommerce_rm-pagbank-integrations_settings.
     *
     * @return list<string>
     */
    public static function dokanSplitKeys(): array
    {
        return [
            'dokan_split_enabled',
            'marketplace_account_id',
            'split_custody_days',
            'split_chargeback_liability',
            'split_marketplace_reason',
            'split_notifications',
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $keys
     * @return array<string, mixed>
     */
    public static function withoutKeys(array $fields, array $keys): array
    {
        foreach ($keys as $key) {
            unset($fields[$key]);
        }

        return $fields;
    }

    /**
     * Keep stored sensitive values when the current user cannot manage them.
     *
     * Runs only for a logged-in user without manage_options, so activation,
     * migration, cron without a user, and WP-CLI can still write.
     *
     * @param mixed        $value
     * @param mixed        $oldValue
     * @param list<string> $keys
     * @return mixed
     */
    public static function preserveKeys($value, $oldValue, array $keys)
    {
        if (!is_user_logged_in() || self::canManageSensitiveSettings()) {
            return $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (!is_array($oldValue)) {
            $oldValue = [];
        }

        foreach ($keys as $key) {
            if (array_key_exists($key, $oldValue)) {
                $value[$key] = $oldValue[$key];
            } else {
                unset($value[$key]);
            }
        }

        return $value;
    }

    public static function registerOptionGuards(): void
    {
        add_filter('pre_update_option_woocommerce_rm-pagbank_settings', [__CLASS__, 'preserveGeneralSettings'], 10, 2);
        add_filter('pre_update_option_woocommerce_rm-pagbank-cc_settings', [__CLASS__, 'preserveCardSettings'], 10, 2);
        add_filter(
            'pre_update_option_woocommerce_rm-pagbank-integrations_settings',
            [__CLASS__, 'preserveIntegrationSettings'],
            10,
            2
        );
        add_filter('woocommerce_rest_prepare_payment_gateway', [__CLASS__, 'filterRestGateway'], 10, 2);
    }

    /**
     * @param mixed $value
     * @param mixed $oldValue
     * @return mixed
     */
    public static function preserveGeneralSettings($value, $oldValue)
    {
        return self::preserveKeys($value, $oldValue, self::generalSensitiveKeys());
    }

    /**
     * @param mixed $value
     * @param mixed $oldValue
     * @return mixed
     */
    public static function preserveCardSettings($value, $oldValue)
    {
        return self::preserveKeys($value, $oldValue, self::cardSensitiveKeys());
    }

    /**
     * @param mixed $value
     * @param mixed $oldValue
     * @return mixed
     */
    public static function preserveIntegrationSettings($value, $oldValue)
    {
        return self::preserveKeys($value, $oldValue, self::dokanSplitKeys());
    }

    /**
     * Omit sensitive gateway settings from the WooCommerce REST response.
     *
     * @param \WP_REST_Response $response
     * @param \WC_Payment_Gateway $gateway
     * @return \WP_REST_Response
     */
    public static function filterRestGateway($response, $gateway)
    {
        if (self::canManageSensitiveSettings() || !is_object($response) || !method_exists($response, 'get_data')) {
            return $response;
        }

        $data = $response->get_data();
        if (!is_array($data) || empty($data['settings']) || !is_array($data['settings'])) {
            return $response;
        }

        $gatewayId = is_object($gateway) && isset($gateway->id) ? (string) $gateway->id : '';
        $keys = [];
        if ($gatewayId === 'rm-pagbank') {
            $keys = self::generalSensitiveFormKeys();
        } elseif ($gatewayId === 'rm-pagbank-cc') {
            $keys = self::cardSensitiveKeys();
        }

        foreach ($keys as $key) {
            unset($data['settings'][$key]);
        }

        $response->set_data($data);

        return $response;
    }

    /**
     * Allow only http and https success redirects.
     */
    public static function sanitizeSuccessRedirectUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '';
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            $clean = esc_url_raw($url, ['http', 'https']);
            return is_string($clean) ? $clean : '';
        }

        // Relative path on this site. Reject protocol-relative and bare schemes.
        if ($scheme === '' && isset($url[0]) && $url[0] === '/' && strpos($url, '//') !== 0) {
            return $url;
        }

        return '';
    }

    /**
     * Same allow-list the classic checkout uses for payment instructions.
     */
    public static function sanitizePaymentInstructions($instructions): string
    {
        return wp_kses((string) $instructions, 'strong');
    }

    public static function sensitiveSettingsNotice(): void
    {
        if (!self::shouldRestrictSettingsUi()) {
            return;
        }

        echo '<div class="notice notice-info inline"><p>';
        echo esc_html__(
            'Somente administradores podem alterar credenciais, divisão de pagamentos, comportamento da tela de sucesso, dados da análise de risco e 3DS.',
            'pagbank-connect'
        );
        echo '</p></div>';
    }
}

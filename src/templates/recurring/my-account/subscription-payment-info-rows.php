<?php
/**
 * Subscription Payment Details Rows
 *
 * Shows the details of payment for specific subscription
 *
 * This template can be overridden by copying it to yourtheme/rm-pagbank/recurring/my-account/subscription-paument-info-rows.php.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package RM_PagBank\Templates
 * @version 4.0.0
 */

/** @var stdClass $subscription */

use RM_PagBank\Connect;
use RM_PagBank\Connect\Recurring\RecurringDashboard;
use RM_PagBank\Helpers\Functions;

defined( 'ABSPATH' ) || exit;
do_action('rm_pagbank_before_account_recurring_view_subscription_payment_rows', $subscription);

if ( ! isset($subscription->id) || ! $subscription->id ) {
    return;
}
$payment = json_decode($subscription->payment_info);
if ( ! is_object($payment) || empty($payment->method) ) {
    return;
}
$method = sanitize_text_field((string) $payment->method);
?>
<tr class="woocommerce-table__line-item order_item">
    <td class="woocommerce-table__product-name product-name">
        <strong><?php esc_html_e('Forma de Pagamento', 'pagbank-connect'); ?></strong>
    </td>
    <td class="woocommerce-table__product-total product-total">
        <?php echo esc_html(Functions::getFriendlyPaymentMethodName($method)); ?>
    </td>
</tr>

<?php if ( $method === 'credit_card' && isset($payment->card) && is_object($payment->card) ) :
    $brand = Functions::sanitizeCcBrand((string) ($payment->card->brand ?? ''));
    $brandSlug = Functions::normalizeCcBrandSlug($brand);
    $brandUrl = Functions::getCcFlagUrl($brand);
    // Mask may include ******; keep digits and asterisks only for display.
    $numberDisplay = preg_replace('/[^0-9*]/', '', (string) ($payment->card->number ?? '')) ?? '';
    $holder = Functions::sanitizePersonName((string) ($payment->card->holder_name ?? ''));
    $exp = sanitize_text_field((string) ($payment->card->expiration_date ?? ''));
    ?>
<tr class="woocommerce-table__line-item order_item">
    <td class="woocommerce-table__product-name product-name">
        <strong><?php esc_html_e('Cartão de Crédito', 'pagbank-connect'); ?></strong>
    </td>
    <td class="woocommerce-table__product-total product-total">
        <?php if ($brandUrl !== '') : ?>
            <img
                src="<?php echo esc_url($brandUrl); ?>"
                class="cc-brand payment_methods cc-<?php echo esc_attr($brandSlug); ?>"
                title="<?php echo esc_attr($brand); ?>"
                style="height: 20px;"
                alt="<?php echo esc_attr($brand); ?>"
            /><br/>
        <?php elseif ($brand !== '') : ?>
            <?php echo esc_html(wc_strtoupper($brand)); ?><br/>
        <?php endif; ?>
        <?php echo esc_html($numberDisplay); ?>
        <br/>
        <?php echo esc_html(strtoupper($holder)); ?>
        <?php if ($exp !== '') : ?>
            — <?php echo esc_html($exp); ?>
        <?php endif; ?>
    </td>
</tr>
<?php endif; ?>

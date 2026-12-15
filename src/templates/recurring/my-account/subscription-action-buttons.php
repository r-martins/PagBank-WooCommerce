<?php
/**
 * Subscription Action Buttons
 *
 * Shown in My Account > Subscriptions > View Subscription Details under the subscription details.
 *
 * This template can be overridden by copying it to yourtheme/rm-pagbank/recurring/my-account/subscription-action-buttons.php.
 *
 * @see https://docs.woocommerce.com/document/template-structure/
 * @package RM_PagBank\Templates
 * @version 4.0.0
 */

/** @var stdClass $subscription */

use RM_PagBank\Connect;
use RM_PagBank\Connect\Recurring\RecurringDashboard;
use RM_PagBank\Helpers\Recurring as RecurringHelper;

defined( 'ABSPATH' ) || exit;
do_action('rm_pagbank_before_account_recurring_action_buttons', $subscription);

if ( ! isset($subscription->id) || ! $subscription->id ) {
    return;
}

$recHelper = new RecurringHelper();
$advanceBounds = $recHelper->getRescheduleDateBounds($subscription, 'advance');
$postponeBounds = $recHelper->getRescheduleDateBounds($subscription, 'postpone');
if ($advanceBounds && $advanceBounds['min'] > $advanceBounds['max']) {
    $advanceBounds = null;
}
if ($postponeBounds && $postponeBounds['min'] > $postponeBounds['max']) {
    $postponeBounds = null;
}

$actions = apply_filters('rm_pagbank_account_recurring_actions', [
    'cancel' => [
        'name' => __('Cancelar Assinatura', 'pagbank-connect'),
        'url' => subscriptionActionButtonsUrl('cancel', $subscription),
        'class' => 'subscription-button cancel',
    ],
    'uncancel' => [
        'name' => __('Suspender Cancelamento', 'pagbank-connect'),
        'url' => subscriptionActionButtonsUrl('uncancel', $subscription),
        'class' => 'subscription-button uncancel',
    ],
    'pause' => [
        'name' => __('Pausar Assinatura', 'pagbank-connect'),
        'url' => subscriptionActionButtonsUrl('pause', $subscription),
        'class' => 'subscription-button suspend',
    ],
    'unpause' => [
        'name' => __('Resumir Assinatura', 'pagbank-connect'),
        'url' => subscriptionActionButtonsUrl('unpause', $subscription),
        'class' => 'subscription-button suspend',
    ],
    'advance' => [
        'name' => __('Antecipar cobrança', 'pagbank-connect'),
        'url' => '#',
        'class' => 'subscription-button advance',
        'reschedule' => 'advance',
        'bounds' => $advanceBounds,
    ],
    'postpone' => [
        'name' => __('Adiar cobrança', 'pagbank-connect'),
        'url' => '#',
        'class' => 'subscription-button postpone',
        'reschedule' => 'postpone',
        'bounds' => $postponeBounds,
    ],
    'edit' => [
        'name' => __('Editar Assinatura', 'pagbank-connect'),
        'url' => admin_url('admin.php?page=rm-pagbank-subscriptions-edit&_action=edit&id=' . $subscription->id) . '&fromAdmin=1',
        'class' => 'subscription-button edit',
    ],
    'update' => [
        'name' => __('Atualizar Cartão', 'pagbank-connect'),
        'url' => pagbank_subscription_update_url($subscription->id),
        'class' => 'subscription-button update',
    ]
], $subscription);
if ( ! empty( $actions ) ) {
    echo '<div class="rm-pagbank-subscription-actions">';
    foreach ( $actions as $key => $action ) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        if ( ! empty( $action['reschedule'] ) ) {
            if ( empty( $action['bounds'] ) ) {
                continue;
            }
            $panelId = 'rm-pagbank-reschedule-' . sanitize_html_class( $key ) . '-' . (int) $subscription->id;
            echo '<a href="#" class="woocommerce-button ' . esc_attr( $action['class'] ) . ' button ' . sanitize_html_class( $key ) . '" data-rm-pagbank-reschedule-toggle="' . esc_attr( $panelId ) . '">' . esc_html( $action['name'] ) . '</a>';
            continue;
        }
        echo '<a href="' . esc_url( $action['url'] ) . '" class="woocommerce-button ' . esc_attr( $action['class'] ) . ' button ' . sanitize_html_class( $key ) . '">' . esc_html( $action['name'] ) . '</a>';
    }
    echo '</div>';

    // PB-1126: date panels for advance / postpone (POST + nonce).
    foreach ( $actions as $key => $action ) {
        if ( empty( $action['reschedule'] ) || empty( $action['bounds'] ) ) {
            continue;
        }
        $mode = (string) $action['reschedule'];
        $bounds = $action['bounds'];
        $panelId = 'rm-pagbank-reschedule-' . sanitize_html_class( $key ) . '-' . (int) $subscription->id;
        $formAction = subscriptionActionButtonsUrl( $mode, $subscription );
        ?>
        <div id="<?php echo esc_attr( $panelId ); ?>" class="rm-pagbank-reschedule-panel" hidden>
            <form method="post" action="<?php echo esc_url( $formAction ); ?>" class="rm-pagbank-reschedule-form"
                data-today="<?php echo esc_attr( $bounds['today'] ); ?>"
                data-msg-required="<?php echo esc_attr__( 'Selecione uma data.', 'pagbank-connect' ); ?>"
                data-msg-range="<?php echo esc_attr__( 'Data fora do intervalo permitido.', 'pagbank-connect' ); ?>"
                data-msg-immediate="<?php echo esc_attr__( 'A data escolhida pode gerar cobrança imediata. Deseja continuar?', 'pagbank-connect' ); ?>">
                <?php
                wp_nonce_field(
                    RecurringHelper::subscriptionActionNonceName( $mode, (int) $subscription->id ),
                    '_wpnonce',
                    false
                );
                ?>
                <p>
                    <label for="<?php echo esc_attr( $panelId ); ?>-date">
                        <?php
                        echo $mode === 'advance'
                            ? esc_html__( 'Nova data da cobrança (hoje até o vencimento atual):', 'pagbank-connect' )
                            : esc_html__( 'Nova data da cobrança (após o vencimento atual):', 'pagbank-connect' );
                        ?>
                    </label>
                    <input
                        type="date"
                        id="<?php echo esc_attr( $panelId ); ?>-date"
                        name="reschedule_date"
                        required
                        min="<?php echo esc_attr( $bounds['min'] ); ?>"
                        max="<?php echo esc_attr( $bounds['max'] ); ?>"
                        value="<?php echo esc_attr( $mode === 'advance' ? $bounds['today'] : $bounds['min'] ); ?>"
                    />
                </p>
                <?php
                $quickPresets = rm_pagbank_reschedule_quick_presets( $mode, $bounds );
                if ( ! empty( $quickPresets ) ) :
                    ?>
                <p class="rm-pagbank-reschedule-quick" role="group" aria-label="<?php echo esc_attr__( 'Atalhos de data', 'pagbank-connect' ); ?>">
                    <?php foreach ( $quickPresets as $preset ) : ?>
                        <button
                            type="button"
                            class="rm-pagbank-reschedule-quick-btn"
                            data-rm-pagbank-reschedule-date="<?php echo esc_attr( $preset['ymd'] ); ?>"
                        ><?php echo esc_html( $preset['label'] ); ?></button>
                    <?php endforeach; ?>
                </p>
                <?php endif; ?>
                <p class="rm-pagbank-reschedule-actions">
                    <button type="submit" class="woocommerce-button button">
                        <?php echo esc_html__( 'Confirmar', 'pagbank-connect' ); ?>
                    </button>
                </p>
            </form>
        </div>
        <?php
    }
}

/**
 * Quick date presets for advance/postpone (only dates within min/max).
 *
 * @param array{min: string, max: string, due_ymd: string, today: string} $bounds
 * @return list<array{label: string, ymd: string}>
 */
function rm_pagbank_reschedule_quick_presets( string $mode, array $bounds ): array {
    $min = $bounds['min'] ?? '';
    $max = $bounds['max'] ?? '';
    $today = $bounds['today'] ?? '';
    $dueYmd = $bounds['due_ymd'] ?? '';
    if ( $min === '' || $max === '' ) {
        return [];
    }

    $tz = wp_timezone();
    $addDays = static function ( string $ymd, int $days ) use ( $tz ): string {
        $dt = \DateTime::createFromFormat( 'Y-m-d', $ymd, $tz );
        if ( ! $dt instanceof \DateTime ) {
            return '';
        }
        $dt->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' );

        return $dt->format( 'Y-m-d' );
    };

    if ( $mode === 'advance' ) {
        $candidates = [
            [
                'label' => __( 'Hoje', 'pagbank-connect' ),
                'ymd'   => $today,
            ],
            [
                'label' => __( 'Amanhã', 'pagbank-connect' ),
                'ymd'   => $addDays( $today, 1 ),
            ],
            [
                'label' => __( 'Semana que vem', 'pagbank-connect' ),
                'ymd'   => $addDays( $today, 7 ),
            ],
        ];
    } else {
        $candidates = [
            [
                'label' => __( '+7 dias', 'pagbank-connect' ),
                'ymd'   => $addDays( $dueYmd, 7 ),
            ],
            [
                'label' => __( '+15 dias', 'pagbank-connect' ),
                'ymd'   => $addDays( $dueYmd, 15 ),
            ],
        ];
    }

    $out = [];
    $seen = [];
    foreach ( $candidates as $candidate ) {
        $ymd = (string) ( $candidate['ymd'] ?? '' );
        if ( $ymd === '' || isset( $seen[ $ymd ] ) ) {
            continue;
        }
        if ( $ymd < $min || $ymd > $max ) {
            continue;
        }
        $seen[ $ymd ] = true;
        $out[] = [
            'label' => (string) $candidate['label'],
            'ymd'   => $ymd,
        ];
    }

    return $out;
}

function subscriptionActionButtonsUrl($endpoint, $subscription){

    if ( ! $subscription || ! isset($subscription->id) ) {
        return false;
    }

    $isAdmin = is_admin() && ! defined( 'DOING_AJAX' );
    $url = \RM_PagBank\Helpers\Recurring::subscriptionActionUrl($endpoint, $subscription);
    $url .= $isAdmin ? '&fromAdmin=1' : '';
    return $url;

}

function pagbank_subscription_update_url($subscription_id) {
    global $wp_rewrite;
    if (! $wp_rewrite->using_permalinks()) {
        // Default permalinks: use query string
        $account_page_id = wc_get_page_id('myaccount');
        $url = get_permalink($account_page_id);
        $url = add_query_arg('rm-pagbank-subscriptions-update', $subscription_id, $url);
        return $url;
    } 
    //else
    return wc_get_account_endpoint_url('rm-pagbank-subscriptions-update/' . $subscription_id);   
}

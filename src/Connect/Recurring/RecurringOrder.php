<?php
namespace RM_PagBank\Connect\Recurring;

use Exception;
use RM_PagBank\Connect;
use RM_PagBank\Connect\Gateway;
use RM_PagBank\Connect\Payments\Boleto;
use RM_PagBank\Connect\Payments\CreditCard;
use RM_PagBank\Connect\Payments\Pix;
use RM_PagBank\Helpers\Api;
use RM_PagBank\Helpers\Functions;
use RM_PagBank\Helpers\Params;
use RM_PagBank\Helpers\Recurring;
use WC_Data_Exception;
use WC_Meta_Data;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;
use WP_Error;
use RM_PagBank\Helpers\OrderMeta;

/**
 * Related to recurring orders and its creations
 *
 * @author    Ricardo Martins
 * @copyright 2023 Magenteiro
 * @package   RM_PagBank\Connect\Recurring
 */
class RecurringOrder
{
    private $subscription;

    /**
     * @param $subscription
     */
    public function __construct($subscription)
    {
        $this->subscription = $subscription;
    }

    public function createRecurringOrderFromSub()
    {
        $subscription = $this->subscription;
        $initialOrder = wc_get_order($subscription->initial_order_id);
        
        if (!$initialOrder) {
            Functions::log('Pedido inicial não encontrado pra assinatura ' . esc_attr($subscription->id) . '. Recorrência não foi processada.', 'error', [
                'subscription' => $subscription->id,
            ]);
            return;
        }

        // PagBank subscription + Vindi Connect Key (or inverse): wait for card update — do not charge or cancel.
        if (Recurring::isRecurringPartnerMismatch($subscription->payment_info ?? null)) {
            $recurring = new \RM_PagBank\Connect\Recurring();
            $recurring->suspendForPartnerMismatch($subscription);
            return;
        }

        // CORREÇÃO: Verificar se assinatura SUSPENDED ainda tem tentativas restantes antes de criar pedido
        if ($subscription->status == 'SUSPENDED') {
            // Buscar valor atualizado do banco para evitar race conditions
            global $wpdb;
            $currentSubscription = $wpdb->get_row($wpdb->prepare(
                "SELECT retry_attempts_remaining FROM {$wpdb->prefix}pagbank_recurring WHERE id = %d",
                $subscription->id
            ));
            
            $retryAttemptsRemaining = $currentSubscription ? (int)$currentSubscription->retry_attempts_remaining : null;
            
            if (empty($retryAttemptsRemaining) || $retryAttemptsRemaining <= 0) {
                Functions::log(
                    sprintf(
                        'Assinatura #%d está SUSPENDED sem tentativas restantes (%s). Não será criado novo pedido.',
                        $subscription->id,
                        $retryAttemptsRemaining ?? 'NULL'
                    ),
                    'info'
                );
                
                // Cancelar assinatura se ainda não foi cancelada
                $recurring = new \RM_PagBank\Connect\Recurring();
                $recurring->cancelSubscription(
                    $subscription,
                    __('Pagamento recusado durante a renovação da assinatura. Número de tentativas de cobrança esgotado.', 'pagbank-connect'),
                    'FAILURE'
                );
                return;
            }
        }

        $order = $this->buildChildOrder($initialOrder);

        try {
            $this->processSubscriptionPayment($order, $subscription);
        } catch (\Exception $e) {
            do_action('pagbank_recurring_failed_process_subscription_payment', $subscription, $order, $e);
        }

        $recHelper = new Recurring();
        $canContinue = $recHelper->hasSubscriptionChargeRemaining($subscription);
        if (!$canContinue) {
            $recurring = new \RM_PagBank\Connect\Recurring();
            $recurring->completeSubscription($subscription);
        }
    }

    /**
     * Builds and saves the child (cycle) order of the subscription, copying items, addresses and metadata from
     * the initial order. It does not charge the order.
     *
     * PB-1114: extracted from createRecurringOrderFromSub so recurring PIX can create the order on demand.
     *
     * @param WC_Order $initialOrder
     *
     * @return WC_Order
     * @throws WC_Data_Exception
     */
    public function buildChildOrder(WC_Order $initialOrder): WC_Order
    {
        $subscription = $this->subscription;
        $recHelper = new Recurring();

        // calculate total before new order creation
        $total = $subscription->recurring_amount;
        $hasDiscount = $recHelper->hasSubscriptionDiscountRemaining($subscription);
        if ($hasDiscount) {
            $total = $total - $subscription->recurring_discount_amount;
        }

        $order = wc_create_order([
            'customer_id' => $initialOrder->get_customer_id('edit'),
            'parent'    => $initialOrder->get_id(),
            'total' => $initialOrder->get_total('edit'),
        ]);

        /**
         * Items used as the source for the child (renewal) order.
         * Default: line items from the initial order. Extensions may replace/swap variations.
         *
         * @param WC_Order_Item_Product[]|\Traversable $items
         * @param object                               $subscription Row from pagbank_recurring.
         * @param WC_Order                             $initialOrder
         * @param WC_Order                             $order        Child order being built (empty of products yet).
         */
        $sourceItems = apply_filters(
            'pagbank_recurring_child_order_source_items',
            $initialOrder->get_items(),
            $subscription,
            $initialOrder,
            $order
        );
        
        /** @var WC_Order_Item_Product|array $item */
        foreach ($sourceItems as $item) {
            $productId = 0;
            $quantity = 1.0;
            $unitPrice = null;

            if ($item instanceof WC_Order_Item_Product) {
                $productId = $item->get_variation_id() ?: $item->get_product_id();
                $quantity = (float) $item->get_quantity('edit');
                // Historical behaviour: set_price receives the line total (not unit price).
                $unitPrice = (float) $item->get_total('edit');
            } elseif (is_array($item)) {
                $productId = (int) ($item['product_id'] ?? ($item['variation_id'] ?? 0));
                if (!$productId && !empty($item['variation_id'])) {
                    $productId = (int) $item['variation_id'];
                }
                $quantity = (float) ($item['quantity'] ?? 1);
                if (array_key_exists('price', $item)) {
                    $unitPrice = (float) $item['price'];
                } elseif (array_key_exists('total', $item)) {
                    $unitPrice = (float) $item['total'];
                }
            } else {
                continue;
            }

            /**
             * Product/variation ID to add on the child order (easy variation swap).
             *
             * @param int                                  $productId
             * @param WC_Order_Item_Product|array          $item
             * @param object                               $subscription
             * @param WC_Order                             $initialOrder
             * @param WC_Order                             $order
             */
            $productId = (int) apply_filters(
                'pagbank_recurring_child_order_product_id',
                $productId,
                $item,
                $subscription,
                $initialOrder,
                $order
            );

            /** @var WC_Product|null|false $itemObj */
            $itemObj = wc_get_product($productId);
            if (!$itemObj || !is_object($itemObj) || !$itemObj->exists()) {
                Functions::log('Produto de pedido recorrente não encontrado. Recorrência não foi processada.', 'error', [
                    'subscription' => $subscription->id,
                    'product_id' => $productId,
                    'item' => ($item instanceof WC_Order_Item_Product) ? ($item->get_id() ?: '') : '',
                ]);
                continue;
            }
            $itemObj->update_meta_data('_frequency', $initialOrder->get_meta('_recurring_frequency'));
            $itemObj->update_meta_data('_cycle', $initialOrder->get_meta('_recurring_cycle'));
            if ($unitPrice !== null) {
                $itemObj->set_price($unitPrice); // Note: not necessarily the charged order total
            }
            $order->add_product($itemObj, $quantity);
        }

        $order->set_address($initialOrder->get_address('billing'), 'billing');
        $order->set_address($initialOrder->get_address('shipping'), 'shipping');
        $order->set_payment_method_title($initialOrder->get_payment_method_title('edit'));
        $order->set_payment_method($initialOrder->get_payment_method('edit'));

        /**
         * Charged total for the child order (after discount remaining, before save).
         *
         * @param float    $total
         * @param object   $subscription
         * @param WC_Order $initialOrder
         * @param WC_Order $order
         */
        $total = (float) apply_filters(
            'pagbank_recurring_child_order_total',
            $total,
            $subscription,
            $initialOrder,
            $order
        );
        $order->set_total($total);

        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_method_title($initialOrder->get_shipping_method());
        
        $order->add_item($shipping);
        $order->set_shipping_total($initialOrder->get_shipping_total('edit'));

        $order->add_order_note(
            sprintf(
                __('Este é um pedido recorrente. Perfil recorrente #%s. Pedido inicial: #%s. Frequência: %s. '
                    .'Ciclo de cobrança: %s'),
                $subscription->id,
                $subscription->initial_order_id,
                $recHelper->translateFrequency($initialOrder->get_meta('_recurring_frequency')),
                $initialOrder->get_meta('_recurring_cycle'),
            )
        );
        OrderMeta::set($order, '_is_recurring', true);
        $this->addMetaFromOriginalOrder($order, $initialOrder);

        $order->add_meta_data(
            '_rm_pagbank_checkout_blocks',
            $initialOrder->get_meta('_rm_pagbank_checkout_blocks'), true);

        if($initialOrder->get_meta('_rm_pagbank_customer_document')) {
            $order->add_meta_data(
                '_rm_pagbank_customer_document',
                $initialOrder->get_meta('_rm_pagbank_customer_document'),
                true
            );
        }

        $order->save();

        /**
         * Fires after the child (renewal) order is built and saved, before charging.
         *
         * @param WC_Order $order
         * @param object   $subscription
         * @param WC_Order $initialOrder
         */
        do_action('pagbank_recurring_child_order_built', $order, $subscription, $initialOrder);

        return $order;
    }
    

    /**
     * @throws WC_Data_Exception|Connect\Exception
     */
    public function processSubscriptionPayment(WC_Order $order, $subscription)
    {
        $paymentInfo = json_decode($subscription->payment_info);
        $recurring = new \RM_PagBank\Connect\Recurring();
        if (json_last_error() !== JSON_ERROR_NONE) {
            $recurring->cancelSubscription(
                $subscription->id,
                __('Erro ao decodificar informações de pagamento para processar assinatura.', 'pagbank-connect'),
                'FAILURE'
            );
            throw new Exception('Erro ao decodificar informações de pagamento para subscription ' . esc_attr($subscription->id));
        }
        
        if(!isset($paymentInfo->method)){
            $recurring->cancelSubscription(
                $subscription->id,
                __('Método de pagamento não encontrado.', 'pagbank-connect'),
                'FAILURE'
            );
            throw new Exception('Método de pagamento não encontrado para subscription ' . esc_attr($subscription->id));
        }
        
        $payment_method = $paymentInfo->method;

        switch ($payment_method) {
            case 'boleto':
                $method = new Boleto($order);
                $params = $method->prepare();
                break;
            case 'pix':
                $method = new Pix($order);
                $params = $method->prepare();
                break;
            case 'credit_card':
                OrderMeta::set($order, 'card_installments', 1, true);
                OrderMeta::set($order, 'card_last4', substr($paymentInfo->card->number, -4), true);
                OrderMeta::set($order, '_card_first_digits', substr($paymentInfo->card->number, 0, 6), true);
                OrderMeta::set($order, '_card_holder_name', $paymentInfo->card->holder_name, true);
                // Only treat card.id as Vindi payment_profile when the subscription was saved on Vindi.
                if (Recurring::subscriptionPaymentPartner($paymentInfo) === \RM_PagBank\Partner\Partner::VINDI) {
                    $profileId = (int) ($paymentInfo->card->id ?? 0);
                    if ($profileId > 0) {
                        OrderMeta::set($order, '_payment_profile_id', $profileId, true);
                    }
                    $vindiCustomerId = (int) ($paymentInfo->vindi_customer_id ?? 0);
                    if ($vindiCustomerId > 0) {
                        OrderMeta::set($order, '_vindi_customer_id', $vindiCustomerId, true);
                    }
                }
                if (Recurring::isRecurringPartnerMismatch($paymentInfo)) {
                    $recurring->suspendForPartnerMismatch($subscription);
                    return 0;
                }
                $method = new CreditCard($order);
                $params = $method->prepare();
                break;
            default:
                Functions::log('Invalid payment method: ' . $payment_method, 'error',[
                    'subscription' => $subscription->id,
                    'paymentInfo' => $paymentInfo,
                ]);
                return array(
                    'result' => 'fail',
                    'redirect' => '',
                );
        }

        OrderMeta::set($order, 'payment_method', $method->code, true);
        
        try {
            $api = new Api();
            $resp = $api->post('ws/orders', $params);

            if (isset($resp['error_messages'])) {
                throw new \RM_PagBank\Connect\Exception($resp['error_messages'], 40000);
            }

        } catch (Exception $e) {
            // Partner mismatch (or API asking for Vindi profile on a PagBank card): suspend + retoken, never cancel.
            if (
                Recurring::isRecurringPartnerMismatch($paymentInfo)
                || (
                    Recurring::isMissingPaymentProfileError($e->getMessage())
                    && (new Api())->partner()->isVindi()
                    && Recurring::subscriptionPaymentPartner($paymentInfo) !== \RM_PagBank\Partner\Partner::VINDI
                )
            ) {
                $recurring->suspendForPartnerMismatch($subscription);
                throw $e;
            }
            // PB-1114: a failed PIX generation must not cancel the subscription; the customer can try again.
            if ($payment_method !== 'pix') {
                $recurring->cancelSubscription($subscription, $e->getMessage(), 'FAILURE');
            }
            throw $e;
        }
        $method->process_response($order, $resp);
        Gateway::updateTransaction($order, $resp);

        $charge = $resp['charges'][0] ?? false;

        // region Immediately decline if payment method is credit card and charge was declined
        if ($payment_method == 'credit_card' && $charge !== false) {
            if ($charge['status'] == 'DECLINED' && $subscription->status != 'SUSPENDED'){
                $canRetry = wc_string_to_bool(Params::getRecurringConfig('recurring_retry_charge', 'yes'));
                if (!$canRetry) {
                    $recurring->cancelSubscription(
                        $subscription->id,
                        __('Pagamento recusado durante a renovação da assinatura.', 'pagbank-connect'),
                        'FAILURE'
                    );
                }

                $retryAttemptsRemaining = (int) Params::getRecurringConfig('recurring_retry_attempts', '3') - 1;
                $recurring->suspendSubscription(
                    $subscription,
                    __('Pagamento recusado durante a renovação da assinatura.', 'pagbank-connect'),
                    $retryAttemptsRemaining
                );
            }

            if ($charge['status'] == 'DECLINED' && $subscription->status == 'SUSPENDED'){
                $retryAttemptsRemaining = $subscription->retry_attempts_remaining;
                if (!$retryAttemptsRemaining) {
                    $recurring->cancelSubscription(
                        $subscription,
                        __('Pagamento recusado durante a renovação da assinatura. Número de tentativas de cobrança esgotado.', 'pagbank-connect'),
                        'FAILURE'
                    );
                    return 0;
                }

                $recurring->updateSuspendedSubscription($subscription);
            }
        }
        // endregion
        return 0;
    }
    
//    public function addMetaFromOriginalOrder(&$order, $initialOrder){
//        $prefixes = ['_billing', '_shipping', 'is_vat_exempt'];
//        /** @var WC_Meta_Data $meta */
//        foreach ($prefixes as $prefix) {
//            foreach ($initialOrder->get_meta_data() as $meta) { 
//                /** @var array $data */
//                $data = $meta->get_data();
//                if ( isset($data['key']) && strpos($data['key'], $prefix) === 0 ) {
//                    $order->add_meta_data($data['key'], $data['value'], true);
//                }
//            }
//        }
//    }

    public function addMetaFromOriginalOrder(&$order, $initialOrder)
    {
        $prefixes = ['_billing', '_shipping', 'is_vat_exempt'];
        foreach ($prefixes as $prefix) {
            // Filter meta data by prefix
            $filtered_meta = array_filter($initialOrder->get_meta_data(), function ($meta) use ($prefix) {
                /* @var WC_Meta_Data $meta */
                $data = $meta->get_data();

                return isset($data['key']) && strpos($data['key'], $prefix) === 0;
            });
            // Add meta data to order
            array_walk($filtered_meta, function ($meta) use (&$order) {
                /* @var WC_Meta_Data $meta */
                $data = $meta->get_data();
                $order->add_meta_data($data['key'], $data['value'], true);
            });
        }
    }
}
<?php

namespace RM_PagBank\Helpers;

use DateInterval;
use DateTime;
use DateTimeZone;
use Exception;
use RM_PagBank\Connect;
use RM_PagBank\Partner\Partner;
use stdClass;
use WC_Cart;
use WC_Order;
use RM_PagBank\Helpers\Params;
use RM_PagBank\Helpers\OrderMeta;

class Recurring
{
    public static function getFriendlyStatus($status): string
    {
        switch ($status) {
            case 'ACTIVE':
                return __('Ativo', 'pagbank-connect');
            case 'PAUSED':
                return __('Pausado', 'pagbank-connect');
            case 'PENDING_CANCEL':
                return __('Cancelamento Pendente', 'pagbank-connect');
            case 'SUSPENDED':
                return __('Suspenso', 'pagbank-connect');
            case 'PENDING':
                return __('Pendente', 'pagbank-connect');
            case 'CANCELED':
                return __('Cancelado', 'pagbank-connect');
            case 'COMPLETED':
                return __('Finalizado', 'pagbank-connect');
            default:
                return __('Desconhecido', 'pagbank-connect');
        }
    }
    
    public static function getAllStatuses()
    {
        return [
            'ACTIVE' => __('Ativo', 'pagbank-connect'),
            'PAUSED' => __('Pausado', 'pagbank-connect'),
            'PENDING_CANCEL' => __('Cancelamento Pendente', 'pagbank-connect'),
            'SUSPENDED' => __('Suspenso', 'pagbank-connect'),
            'PENDING' => __('Pendente', 'pagbank-connect'),
            'CANCELED' => __('Cancelado', 'pagbank-connect'),
            'COMPLETED' => __('Finalizado', 'pagbank-connect'),
        ];
    }

    /**
     * Format a GMT MySQL datetime for display in the store timezone (PB-1127).
     *
     * Recurring columns are stored/processed in GMT; UI must use the site timezone.
     * Uses wp_date() so month names follow the store locale.
     *
     * @param string|null $gmtMysql MySQL datetime in GMT (also accepts Y/m/d H:i:s).
     * @param string|null $format   PHP date format; null = WP date_format + time_format.
     */
    public static function formatGmt(?string $gmtMysql, ?string $format = null): string
    {
        if ($gmtMysql === null || $gmtMysql === '' || $gmtMysql === '0000-00-00 00:00:00') {
            return '';
        }
        $normalized = str_replace('/', '-', trim($gmtMysql));
        try {
            $dt = new DateTime($normalized, new DateTimeZone('GMT'));
            $timestamp = $dt->getTimestamp();
        } catch (Exception $e) {
            return '';
        }
        if ($format === null) {
            $format = trim((string) get_option('date_format') . ' ' . (string) get_option('time_format'));
        }

        return (string) wp_date($format, $timestamp);
    }

    /**
     * Format GMT datetime with WooCommerce date format (localized, date only).
     */
    public static function formatGmtWcDate(?string $gmtMysql): string
    {
        $format = function_exists('wc_date_format') ? wc_date_format() : (string) get_option('date_format');

        return self::formatGmt($gmtMysql, $format);
    }

    /**
     * Format a GMT MySQL datetime for <input type="datetime-local"> in site timezone (PB-1126).
     */
    public static function formatDateTimeLocalInput(?string $gmtMysql): string
    {
        if ($gmtMysql === null || $gmtMysql === '' || $gmtMysql === '0000-00-00 00:00:00') {
            return '';
        }
        try {
            $dt = new DateTime(str_replace('/', '-', $gmtMysql), new DateTimeZone('GMT'));
            $dt->setTimezone(wp_timezone());

            return $dt->format('Y-m-d\TH:i:s');
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Parse datetime-local (site TZ) into GMT MySQL datetime (PB-1126).
     *
     * @throws Exception
     */
    public static function parseDateTimeLocalToGmt(string $localValue): string
    {
        $localValue = trim(str_replace('T', ' ', $localValue));
        if ($localValue === '') {
            throw new Exception('empty_datetime');
        }
        // Allow Y-m-d H:i or Y-m-d H:i:s
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $localValue)) {
            $localValue .= ':00';
        }
        $dt = DateTime::createFromFormat('Y-m-d H:i:s', $localValue, wp_timezone());
        if (!$dt instanceof DateTime) {
            throw new Exception('invalid_datetime');
        }
        $dt->setTimezone(new DateTimeZone('GMT'));

        return $dt->format('Y-m-d H:i:s');
    }

    public static function getFriendlyType($type): string
    {
        switch (strtoupper($type)) {
            case 'DAILY':
                return __('Diário', 'pagbank-connect');
            case 'WEEKLY':
                return __('Semanal', 'pagbank-connect');
            case 'MONTHLY':
                return __('Mensal', 'pagbank-connect');
            case 'YEARLY':
                return __('Anual', 'pagbank-connect');
            default:
                return __('Desconhecido', 'pagbank-connect');
        }
    }

    /**
     * Checks if the $cart or the current cart contains recurring products
     * @param WC_Cart|null $cart
     *
     * @return bool
     */
    public function isCartRecurring(?WC_Cart $cart = null): bool
    {
        //checks if pagbank recurring is enabled
        $isRecurringEnabled = Params::getRecurringConfig('recurring_enabled', 'no') == 'yes';
        if (!$isRecurringEnabled) {
            return false;
        }
        
        //avoids warnings with plugins like Mercado Pago that calls things before WP is loaded
        if (!did_action('woocommerce_load_cart_from_session')) {
            return false;
        }
        
        if (!$cart) {
            $cart = WC()->cart;
        }
        
        if (!$cart) {
            return false;
        }
        
        foreach ($cart->get_cart() as $cartItem) {
            $product = $cartItem['data'];
            //if the product is a variation, we need to check the parent product
            return $this->isProductRecurring($product);
        }
        
        return false;
    }

    /**
     * Checks if the $cart or the current cart contains trial recurring products and returns the trial length
     * @param WC_Cart|null $cart
     *
     * @return bool|int
     */
    public function getCartRecurringTrial(?WC_Cart $cart = null)
    {
        //avoids warnings with plugins like Mercado Pago that calls things before WP is loaded
        if (!did_action('woocommerce_load_cart_from_session')) {
            return false;
        }

        if (!$cart) {
            $cart = WC()->cart;
        }

        if (!$cart) {
            return false;
        }

        foreach ($cart->get_cart() as $cartItem) {
            $product = $cartItem['data'];
            if ((int) $this->getRecurringMeta($product, '_recurring_trial_length') > 0 && $this->isProductRecurring($product)) {
                return (int) $this->getRecurringMeta($product, '_recurring_trial_length');
            }
        }

        return false;
    }

    /**
     * Calculates the DateTime for the next billing date
     *
     * @param string $frequency Accepted values are: 'daily', 'weekly', 'monthly', 'yearly'
     * @param int $cycle
     * @param null $trialLenght
     * @return DateTime The next billing date GMT timezone
     * @throws Exception
     */
    public function calculateNextBillingDate(string $frequency, int $cycle, $trialLenght = null, ?DateTime $from = null): DateTime
    {
        // PB-1114: $from lets recurring PIX keep the billing day when the customer pays before the due date.
        $date = $from ? clone $from : new DateTime('now', new DateTimeZone('GMT'));
        if ($trialLenght){
            $interval = new DateInterval('P' . $trialLenght . 'D');
            return $date->add($interval);
        }

        switch ($frequency){
            case 'daily':
                $frequency = 'D';
                break;
            case 'weekly':
                $frequency = 'W';
                break;
            case 'monthly':
                $frequency = 'M';
                break;
            case 'yearly':
                $frequency = 'Y';
                break;
        }
        $interval = new DateInterval('P' . $cycle . $frequency);
        return $date->add($interval);
    }

    /**
     * Global billing calendar mode (PB-1125): shift | keep_anchor.
     * Falls back to the short-lived recurring_billing_date_on_recovery option if present.
     */
    public static function getBillingCalendarMode(): string
    {
        $mode = Params::getRecurringConfig('recurring_billing_calendar', '');
        if ($mode === '') {
            $mode = Params::getRecurringConfig('recurring_billing_date_on_recovery', 'shift');
        }

        return $mode === 'keep_anchor' ? 'keep_anchor' : 'shift';
    }

    /**
     * Official cycle due date from a subscription row (cycle_due_at, else next_bill_at).
     */
    public function getCycleDueDate(?\stdClass $subscription): ?DateTime
    {
        if (!$subscription) {
            return null;
        }
        $dueRaw = $subscription->cycle_due_at ?? null;
        if ($dueRaw === null || $dueRaw === '' || $dueRaw === '0000-00-00 00:00:00') {
            $dueRaw = $subscription->next_bill_at ?? null;
        }
        if ($dueRaw === null || $dueRaw === '' || $dueRaw === '0000-00-00 00:00:00') {
            return null;
        }

        return new DateTime((string) $dueRaw, new DateTimeZone('GMT'));
    }

    /**
     * Max days a customer may postpone (PB-1126). Filterable.
     */
    public static function getMaxPostponeDays(?\stdClass $subscription = null): int
    {
        $days = (int) apply_filters('rm_pagbank_recurring_max_postpone_days', 365, $subscription);

        return max(1, min(3650, $days));
    }

    /**
     * Allowed Y-m-d range (site timezone) for advance / postpone (PB-1126).
     *
     * @return array{min: string, max: string, due_ymd: string, today: string}|null
     */
    public function getRescheduleDateBounds(\stdClass $subscription, string $mode): ?array
    {
        $tz = wp_timezone();
        $today = (new DateTime('now', $tz))->format('Y-m-d');
        $dueGmt = $this->getCycleDueDate($subscription);
        if (!$dueGmt) {
            return null;
        }
        $dueLocal = clone $dueGmt;
        $dueLocal->setTimezone($tz);
        $dueYmd = $dueLocal->format('Y-m-d');

        if ($mode === 'advance') {
            return [
                'min'     => $today,
                'max'     => $dueYmd,
                'due_ymd' => $dueYmd,
                'today'   => $today,
            ];
        }
        if ($mode === 'postpone') {
            $minLocal = clone $dueLocal;
            $minLocal->modify('+1 day');
            $maxLocal = clone $dueLocal;
            $maxLocal->modify('+' . self::getMaxPostponeDays($subscription) . ' days');

            return [
                'min'     => $minLocal->format('Y-m-d'),
                'max'     => $maxLocal->format('Y-m-d'),
                'due_ymd' => $dueYmd,
                'today'   => $today,
            ];
        }

        return null;
    }

    /**
     * Build GMT DateTime from customer-picked Y-m-d, keeping cycle_due_at time-of-day (PB-1126).
     *
     * @throws Exception
     */
    public function buildRescheduleDateTime(\stdClass $subscription, string $ymd): DateTime
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            throw new Exception('invalid_date');
        }
        $tz = wp_timezone();
        $dueGmt = $this->getCycleDueDate($subscription);
        if ($dueGmt) {
            $dueLocal = clone $dueGmt;
            $dueLocal->setTimezone($tz);
            $timeLocal = $dueLocal->format('H:i:s');
        } else {
            $timeLocal = (new DateTime('now', $tz))->format('H:i:s');
        }

        $local = DateTime::createFromFormat('Y-m-d H:i:s', $ymd . ' ' . $timeLocal, $tz);
        if (!$local instanceof DateTime) {
            throw new Exception('invalid_date');
        }
        $gmt = clone $local;
        $gmt->setTimezone(new DateTimeZone('GMT'));

        return $gmt;
    }

    /**
     * Validate Y-m-d against advance/postpone bounds (PB-1126).
     */
    public function isRescheduleDateAllowed(\stdClass $subscription, string $mode, string $ymd): bool
    {
        $bounds = $this->getRescheduleDateBounds($subscription, $mode);
        if (!$bounds || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            return false;
        }

        return $ymd >= $bounds['min'] && $ymd <= $bounds['max'];
    }

    /**
     * Next bill after a successful recurring charge (PB-1125).
     *
     * - shift (default): from now + cycle.
     * - keep_anchor: from cycle_due_at + cycle(s) until the result is in the future
     *   (preserves calendar day; does not invent extra charges for skipped periods —
     *   the charge that just succeeded is the only one for this resume/recovery).
     *
     * Retry cron must not change cycle_due_at — only next_bill_at.
     */
    public function calculateNextBillAfterSuccessfulCharge(
        string $frequency,
        int $cycle,
        ?\stdClass $subscription = null
    ): DateTime {
        if (self::getBillingCalendarMode() !== 'keep_anchor') {
            return $this->calculateNextBillingDate($frequency, $cycle, null, null);
        }

        $from = $this->getCycleDueDate($subscription);
        $next = $this->calculateNextBillingDate($frequency, $cycle, null, $from);
        $now = new DateTime('now', new DateTimeZone('GMT'));
        // After a long pause + immediate charge, +1 cycle may still be in the past —
        // advance the *schedule* only so ACTIVE is not due again on the next cron tick.
        $guard = 0;
        while ($next <= $now && $guard < 1200) {
            $next = $this->calculateNextBillingDate($frequency, $cycle, null, $next);
            $guard++;
        }

        return $next;
    }

    /**
     * Advance cycle_due_at by whole cycles until it is strictly in the future (GMT).
     */
    public function nextFutureCycleDue(\stdClass $subscription): DateTime
    {
        $frequency = (string) ($subscription->recurring_type ?? 'monthly');
        $cycle = max(1, (int) ($subscription->recurring_cycle ?? 1));
        $due = $this->getCycleDueDate($subscription);
        if (!$due) {
            return new DateTime('now', new DateTimeZone('GMT'));
        }

        $now = new DateTime('now', new DateTimeZone('GMT'));
        if ($due > $now) {
            return $due;
        }

        $guard = 0;
        while ($due <= $now && $guard < 1200) {
            $due = $this->calculateNextBillingDate($frequency, $cycle, null, $due);
            $guard++;
        }

        return $due;
    }

    public function getStatusFromOrder(WC_Order $order): string
    {
        switch ($order->get_status()){
            case 'processing':
            case 'completed':
                return 'ACTIVE';
            case 'cancelled':
                return 'CANCELED';
            case 'on-hold':
            default:
                return 'PENDING';
        }
    }
    
    public function translateFrequency($frequency)
    {
        $available = [
            'daily' => __('Diário', 'pagbank-connect'),
            'weekly' => __('Semanal', 'pagbank-connect'),
            'monthly' => __('Mensal', 'pagbank-connect'),
            'yearly' => __('Anual', 'pagbank-connect'),
            'default' => __('Desconhecido', 'pagbank-connect')
        ];
        
        if (in_array($frequency, array_keys($available)))
            return $available[$frequency];
            
        return $available['default'];
    }

    public function translateFrequencyTermsPlural($frequency)
    {
        $available = [
            'daily' => __('dias', 'pagbank-connect'),
            'weekly' => __('semanas', 'pagbank-connect'),
            'monthly' => __('meses', 'pagbank-connect'),
            'yearly' => __('anos', 'pagbank-connect'),
            'default' => __('desconhecido', 'pagbank-connect')
        ];

        if (in_array($frequency, array_keys($available)))
            return $available[$frequency];

        return $available['default'];
    }

    /**
     * In case of a subscription for digital content you can check if the user are still eligible to access the content
     * It will be based on the status of the subscription. In cases where the subscription is pending or paused
     * this method will see if the next billing date is in the future.
     *
     * @param stdClass $subscription
     *
     * @return bool
     */
    public function areBenefitsActive(\stdClass $subscription): bool
    {
        switch ($subscription->status) {
            case 'ACTIVE':
                return true;
            case 'PAUSED':
            case 'PENDING_CANCEL':
                $nextBilling = $subscription->next_bill_at;
                try {
                    $now = new DateTime('now', new DateTimeZone('GMT'));
                } catch (Exception $e) {
                    return false;
                }
                return $nextBilling > $now->format('Y-m-d H:i:s');
            case 'PENDING':
            case 'SUSPENDED':
            case 'CANCELED':
                default:
                    return false;
                
        }
    }
    
    public function getRecurringTermsFromCart($paymentMethod, ?WC_Cart $cart = null): string
    {
        if (!$cart) $cart = WC()->cart;
        if (!$cart) return '';
        $msgDefault = __('O valor de %s será cobrado %s.', 'pagbank-connect');
        $total = $cart->get_total('edit');
        $frequency = __('mensalmente', 'pagbank-connect');
        $initialFee = 0;
        //get cicle and frequency from the first recurring product
        foreach ($cart->get_cart() as $cartItem) {
            $product = $cartItem['data'];
            if ($this->isProductRecurring($product)){
                $cycle = $this->getRecurringMeta($product, '_frequency_cycle');
                $frequency = $this->getRecurringMeta($product, '_frequency');
                $initialFee = (float) $this->getRecurringMeta($product, '_initial_fee');
                $total -= $initialFee * $cartItem['quantity'];
                if ($cycle == 1){
                    switch ($frequency){
                        case 'daily':
                            $frequency = __('diariamente', 'pagbank-connect');
                            break 2;
                        case 'weekly':
                            $frequency = __('semanalmente', 'pagbank-connect');
                            break 2;
                        case 'monthly':
                            $frequency = __('mensalmente', 'pagbank-connect');
                            break 2;
                        case 'yearly':
                            $frequency = __('anualmente', 'pagbank-connect');
                            break 2;
                    }
                }
                $frequency = sprintf(__('a cada %d %s', 'pagbank-connect'), $cycle, $this->translateFrequencyTermsPlural($frequency));
                break;       
            }
        }

        if (!isset($product)) {
            return '';
        }

        $msg = sprintf($msgDefault, wc_price($total), $frequency);

        $hasTrial = $this->getCartRecurringTrial($cart);
        $hasDiscount = $this->hasDiscount($product);
        if ($hasTrial || $hasDiscount) {
            $total = $cart->get_shipping_total('edit') ?? 0;
            foreach ($cart->get_cart() as $cartItem) {
                $product = $cartItem['data'];
                $total += $product->get_data()['price'];
            }
            $msg = sprintf($msgDefault, wc_price($total), $frequency);
        }

        if ($hasTrial){
            $msgTrial = __('O valor de %s será cobrado %s após o período de testes de %d dias.', 'pagbank-connect');
            $msg = sprintf($msgTrial, wc_price($total), $frequency, $hasTrial);
        }

        if ($hasDiscount) {
            $total -= (float) $this->getRecurringMeta($product, '_recurring_discount_amount');
        }

        if ($hasTrial && $hasDiscount){
            $msg .= ' ';
            $msgDiscount = sprintf(
                __('A próxima cobrança será de %s, aplicado o desconto.', 'pagbank-connect'),
                wc_price($total)
            );

            if ($this->getRecurringMeta($product, '_recurring_discount_cycles') > 1) {
                $msgDiscount = sprintf(
                    __('Durante os %s ciclos com desconto, a cobrança será de %s.', 'pagbank-connect'),
                    $this->getRecurringMeta($product, '_recurring_discount_cycles'),
                    wc_price($total)
                );
            }

            $msg .= $msgDiscount;
        }

        if (!$hasTrial && $hasDiscount) {
            $msg .= ' ';
            $msgDiscount = sprintf(
                __('A primeira cobrança será de %s, aplicado o desconto.', 'pagbank-connect'),
                wc_price($total)
            );

            if ($this->getRecurringMeta($product, '_recurring_discount_cycles') > 1) {
                $msgDiscount = sprintf(
                    __('Durante os %s ciclos com desconto, a cobrança será de %s.', 'pagbank-connect'),
                    $this->getRecurringMeta($product, '_recurring_discount_cycles'),
                    wc_price($total)
                );
            }

            $msg .= $msgDiscount;
        }

        $initialFee = $this->getRecurringMeta($product, '_initial_fee');
        if ($initialFee > 0){
            $msg .= '<p> ' . sprintf(__('Uma taxa de %s foi adicionada à primeira cobrança.', 'pagbank-connect'), wc_price($initialFee)) . '</p>';;
        }
        
        $recurringNoticeDays = (int)Params::getRecurringConfig('recurring_notice_days', 0);
        if ($paymentMethod == 'pix') {
            $recurringNoticeDays = \RM_PagBank\Connect\Recurring\RecurringPix::noticeDays();
        }
        if ($paymentMethod != 'creditcard' && $recurringNoticeDays > 0){
            switch ($paymentMethod){
                case 'pix':
                    // PB-1114: the PIX code is generated when the customer clicks the e-mail link
                    $msg .= '<p>' . sprintf(__('Enviaremos para seu e-mail um link para gerar o código PIX %d dias antes de cada vencimento.', 'pagbank-connect'), $recurringNoticeDays) . '</p>';
                    break;
                case 'boleto':
                    $msg .= '<p>' . sprintf(__('Um novo boleto será enviado para seu e-mail %d dias antes de cada vencimento.', 'pagbank-connect'), $recurringNoticeDays) . '</p>';
                    break;
            }
            $msg .= ' ' . __('O não pagamento dentro do prazo causará a suspensão da assinatura.', 'pagbank-connect');
        }

        $maxCycles = (int) $this->getRecurringMeta($product, '_recurring_max_cycles');
        if ($maxCycles > 0){
            $msg .= '<p>' . sprintf(__(' Esta assinatura será cobrada %s por %d ciclos.', 'pagbank-connect'),$frequency, $maxCycles) . '</p>';
        }
        
        return $msg;
    }

    public static function getAdminSubscriptionDetailsUrl($order)
    {
        global $wpdb;

        $parentId = $order->get_parent_id('edit');
        $orderId = $parentId > 0 ? $parentId : $order->get_id();
        
        $table = $wpdb->prefix . 'pagbank_recurring';
        $sql = "SELECT * FROM `$table` WHERE initial_order_id = 0%d";
        $subscription = $wpdb->get_row($wpdb->prepare($sql, $orderId));
        if ( ! $subscription) return '#';
        return admin_url('admin.php?page=rm-pagbank-subscriptions-view&action=view&id=' . $subscription->id);

    }

    public function getRecurringAmountFromOrderItems(WC_Order $order): float
    {
        $total = 0;
        $shipping_total = $order->get_shipping_total() ?? 0;
        foreach ($order->get_items() as $item){
            $product = $item->get_product();
            if ($product && $this->isProductRecurring($product)){
                $total += $product->get_price();
            }
        }
        return $total + $shipping_total;
    }

    /**
     * Child orders generated by the subscription, used to count billed cycles.
     *
     * PB-1114: PIX codes that expire (cancelled/failed child orders) are regenerated for the same cycle, so for
     * PIX subscriptions they must not count as billed cycles. Card behavior is unchanged.
     *
     * @param object $subscription
     *
     * @return array
     */
    public function getCycleOrders($subscription): array
    {
        $args = [
            'parent' => $subscription->initial_order_id,
        ];

        if (\RM_PagBank\Connect\Recurring\RecurringPix::isPixSubscription($subscription)) {
            $args['limit'] = -1;
            $args['status'] = array_values(array_diff(
                array_keys(wc_get_order_statuses()),
                ['wc-cancelled', 'wc-failed']
            ));
        }

        return wc_get_orders($args);
    }

    public function hasSubscriptionChargeRemaining($subscription): bool
    {
        $maxCycles = (int)$subscription->recurring_max_cycles;
        if (!$maxCycles) {
            return true;
        }

        $initialOrder = wc_get_order($subscription->initial_order_id);
        $orders = $this->getCycleOrders($subscription);

        $ordersNumber = count($orders);

        // the first order is the initial order, so we need to discount it from the count of orders if it is not trial
        if (OrderMeta::get($initialOrder, '_recurring_trial_length') < 1){
            $ordersNumber = $ordersNumber + 1;
        }

        if ($ordersNumber < $maxCycles){
            return true;
        }

        return false;
    }

    public function hasSubscriptionDiscountRemaining($subscription): bool
    {
        $discount = (float)$subscription->recurring_discount_amount;
        $discountCycles = (int)$subscription->recurring_discount_cycles;
        if (!$discount || !$discountCycles) {
            return false;
        }

        $initialOrder = wc_get_order($subscription->initial_order_id);
        $orders = $this->getCycleOrders($subscription);

        $ordersNumber = count($orders);

        // the first order is the initial order, so we need to discount it from the count of orders if it is not trial
        if (OrderMeta::get($initialOrder, '_recurring_trial_length') < 1){
            $ordersNumber = $ordersNumber + 1;
        }

        if ($ordersNumber < $discountCycles){
            return true;
        }

        return false;
    }

    public function hasDiscount($product): bool
    {
        return (float) $this->getRecurringMeta($product, '_recurring_discount_amount') > 0
            && (int) $this->getRecurringMeta($product, '_recurring_discount_cycles') > 0;
    }

    /**
     * API Checkout PB recurrence units: MONTH|YEAR with length 1 only.
     */
    public function checkoutPbRecurrenceUnit(?string $frequency, int $cycle): ?string
    {
        if ($cycle < 1) {
            $cycle = 1;
        }
        if ($frequency === 'monthly' && $cycle === 1) {
            return 'MONTH';
        }
        if ($frequency === 'yearly' && $cycle === 1) {
            return 'YEAR';
        }
        return null;
    }

    /**
     * Non-recurring products are fine. Recurring must map to MONTH|YEAR length 1.
     *
     * @param \WC_Product|null|false $product
     */
    public function productSupportsCheckoutPbRecurrence($product): bool
    {
        if (!$this->isProductRecurring($product)) {
            return true;
        }
        $frequency = (string) $this->getRecurringMeta($product, '_frequency');
        $cycle = (int) $this->getRecurringMeta($product, '_frequency_cycle');

        return $this->checkoutPbRecurrenceUnit($frequency, $cycle) !== null;
    }

    /**
     * True when the cart has at least one PagBank recurring product that Checkout PB cannot bill.
     */
    public function cartHasUnsupportedCheckoutPbRecurrence(?WC_Cart $cart = null): bool
    {
        if (Params::getRecurringConfig('recurring_enabled', 'no') !== 'yes') {
            return false;
        }
        if (!did_action('woocommerce_load_cart_from_session')) {
            return false;
        }
        if (!$cart) {
            $cart = WC()->cart;
        }
        if (!$cart) {
            return false;
        }
        foreach ($cart->get_cart() as $cartItem) {
            $product = $cartItem['data'] ?? null;
            if ($this->isProductRecurring($product) && !$this->productSupportsCheckoutPbRecurrence($product)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True when the order has at least one PagBank recurring product that Checkout PB cannot bill.
     */
    public function orderHasUnsupportedCheckoutPbRecurrence(WC_Order $order): bool
    {
        if (Params::getRecurringConfig('recurring_enabled', 'no') !== 'yes') {
            return false;
        }
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($this->isProductRecurring($product) && !$this->productSupportsCheckoutPbRecurrence($product)) {
                return true;
            }
        }
        return false;
    }

    public function unsupportedCheckoutPbRecurrenceMessage(): string
    {
        $title = (string) Params::getCheckoutPbConfig(
            'title',
            __('Checkout externo', 'pagbank-connect')
        );
        if ($title === '') {
            $title = __('Checkout externo', 'pagbank-connect');
        }

        return sprintf(
            /* translators: %s = Checkout PB payment method title from settings */
            __(
                '%s não está disponível para esta assinatura: a recorrência deve ser mensal ou anual. Você pode finalizar no nosso checkout.',
                'pagbank-connect'
            ),
            $title
        );
    }

    /**
     * Checkout PB /v1/checkouts `recurrence` from order line items.
     * API accepts only MONTH|YEAR with length 1 (card-only on the session).
     *
     * @return array{name:string,interval:array{unit:string,length:int},billing_cycles?:int}|null
     */
    public function buildCheckoutPbRecurrenceFromOrder(WC_Order $order): ?array
    {
        if (Params::getRecurringConfig('recurring_enabled', 'no') !== 'yes') {
            return null;
        }

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$this->isProductRecurring($product)) {
                continue;
            }

            $frequency = (string) $this->getRecurringMeta($product, '_frequency');
            $cycle = (int) $this->getRecurringMeta($product, '_frequency_cycle');
            $unit = $this->checkoutPbRecurrenceUnit($frequency, $cycle);

            if ($unit === null) {
                Functions::log(
                    sprintf(
                        'Checkout PB: produto recorrente #%d com frequência %s/%d não mapeia para recurrence (só MONTH|YEAR length 1).',
                        $product->get_id(),
                        $frequency,
                        $cycle
                    ),
                    'warning'
                );
                // Unsupported recurring must not fall through as a one-shot checkout.
                return null;
            }

            $recurringProduct = $this->getRecurringProduct($product);
            $name = $recurringProduct ? (string) $recurringProduct->get_name() : (string) $product->get_name();
            $name = trim($name) !== '' ? $name : __('Assinatura', 'pagbank-connect');

            $recurrence = [
                'name' => function_exists('mb_substr') ? mb_substr($name, 0, 80) : substr($name, 0, 80),
                'interval' => [
                    'unit' => $unit,
                    'length' => 1,
                ],
            ];

            $maxCycles = (int) $this->getRecurringMeta($product, '_recurring_max_cycles');
            if ($maxCycles > 0) {
                $recurrence['billing_cycles'] = $maxCycles;
            }

            return $recurrence;
        }

        return null;
    }

    /**
     * Checks if the user has access to restricted content
     *
     * @param int   $userId
     * @param int   $pageId     
     * @param array $categoriesIds array of categories ids
     *
     * @return bool
     */
    public function canAccessRestrictedContent(int $userId, int $pageId, array $categoriesIds): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'pagbank_content_restriction';
        $sql = "SELECT * FROM `$table` WHERE user_id = %d";
        $restrictions = $wpdb->get_row($wpdb->prepare($sql, $userId));
        if (!$restrictions) return false;
        
        // get pages and categories that the user has access
        $pages = explode(',', $restrictions->pages ?? '');
        $categories = explode(',', $restrictions->categories ?? '');
        
        //see if $pageId or $categoriesIds are in the user's access list
        if (in_array($pageId, $pages) || count(array_intersect($categoriesIds, $categories)) > 0){
            return true;
        }
    
        return false;
    }

    /**
     * @return bool
     */
    public function isSubscriptionUpdatePage(): bool
    {
        global $wp, $wp_rewrite;
        // Default permalinks: check query string
        if (! $wp_rewrite->using_permalinks()) {
            return isset($_GET['rm-pagbank-subscriptions-update']) && is_account_page();
        }
        // Friendly permalinks
        $endpoint = $wp->request;
        return stripos($endpoint, 'rm-pagbank-subscriptions-update') !== false;
    }

    /**
     * Subscription ID on my-account update-card endpoint, or 0.
     */
    public function getSubscriptionIdFromUpdatePage(): int
    {
        if (!$this->isSubscriptionUpdatePage()) {
            return 0;
        }
        global $wp, $wp_rewrite;
        if (!$wp_rewrite->using_permalinks()) {
            return (int) ($_GET['rm-pagbank-subscriptions-update'] ?? 0);
        }
        if (isset($wp->query_vars['rm-pagbank-subscriptions-update'])) {
            return (int) $wp->query_vars['rm-pagbank-subscriptions-update'];
        }
        // Fallback: …/rm-pagbank-subscriptions-update/123
        if (preg_match('#rm-pagbank-subscriptions-update/(\d+)#', (string) ($wp->request ?? ''), $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    public static function subscriptionActionUrl($endpoint, $subscription)
    {
        global $wp_rewrite;
        $action_param = "?";
        if (! $wp_rewrite->using_permalinks()) {
            $action_param = '&';
        }
        // Friendly permalinks — PB-1124: signed with nonce (action + subscription id).
        $url = WC()->api_request_url('rm-pagbank-subscription-edit')
            . $action_param . 'action=' . rawurlencode((string) $endpoint)
            . '&id=' . (int) $subscription->id;

        return wp_nonce_url($url, self::subscriptionActionNonceName($endpoint, (int) $subscription->id));
    }

    /**
     * Nonce action for wc-api subscription management (PB-1124).
     */
    public static function subscriptionActionNonceName($endpoint, int $subscriptionId): string
    {
        return 'rm_pagbank_subscription_' . sanitize_key((string) $endpoint) . '_' . $subscriptionId;
    }

    /**
     * Checks if a product or its parent is recurring
     * @param WC_Product|null $product
     * @return bool
     */
    public function isProductRecurring($product): bool
    {
        if(!$product || !is_a($product, 'WC_Product')) {
            return false;
        }

        return $this->getRecurringProduct($product)->get_meta('_recurring_enabled') === 'yes';
    }

    /**
     * Returns the product that holds recurring configuration.
     * For variations, returns the parent when recurring is enabled on the parent.
     *
     * @param \WC_Product|null $product
     * @return \WC_Product|null
     */
    public function getRecurringProduct($product)
    {
        if (!$product || !is_a($product, 'WC_Product')) {
            return null;
        }

        if ($parentId = $product->get_parent_id()) {
            $parent = wc_get_product($parentId);
            if ($parent && $parent->get_meta('_recurring_enabled') === 'yes') {
                return $parent;
            }
        }

        return $product;
    }

    /**
     * Gets recurring meta from the product or its parent when it is a variation.
     *
     * @param \WC_Product|null $product
     * @param string $key
     * @return mixed
     */
    public function getRecurringMeta($product, string $key)
    {
        $recurringProduct = $this->getRecurringProduct($product);
        if (!$recurringProduct) {
            return '';
        }

        return $recurringProduct->get_meta($key);
    }

    /**
     * Partner that owns the subscription payment instrument (card/token).
     * Legacy rows without partner field are treated as PagBank.
     *
     * @param array|object|string|null $paymentInfo JSON string, decoded array/object, or null
     * @return string Partner::VINDI|Partner::PAGBANK
     */
    public static function subscriptionPaymentPartner($paymentInfo): string
    {
        $info = self::normalizePaymentInfo($paymentInfo);
        if (($info['partner'] ?? '') === Partner::VINDI) {
            return Partner::VINDI;
        }
        if ((int) ($info['vindi_customer_id'] ?? 0) > 0) {
            return Partner::VINDI;
        }

        return Partner::PAGBANK;
    }

    /**
     * True when Connect Key partner differs from the subscription's payment partner.
     *
     * @param array|object|string|null $paymentInfo
     */
    public static function isRecurringPartnerMismatch($paymentInfo): bool
    {
        $api = new Api();
        $storeIsVindi = $api->partner()->isVindi();
        $subPartner = self::subscriptionPaymentPartner($paymentInfo);

        return $storeIsVindi !== ($subPartner === Partner::VINDI);
    }

    /**
     * @param array|object|string|null $paymentInfo
     */
    public static function paymentInfoNeedsRetoken($paymentInfo): bool
    {
        $info = self::normalizePaymentInfo($paymentInfo);

        return !empty($info['needs_retoken']);
    }

    /**
     * @param array|object|string|null $paymentInfo
     * @return array<string, mixed>
     */
    public static function normalizePaymentInfo($paymentInfo): array
    {
        if (is_string($paymentInfo)) {
            $decoded = json_decode($paymentInfo, true);
            return is_array($decoded) ? $decoded : [];
        }
        if (is_object($paymentInfo)) {
            $decoded = json_decode(wp_json_encode($paymentInfo), true);
            return is_array($decoded) ? $decoded : [];
        }
        if (is_array($paymentInfo)) {
            return $paymentInfo;
        }

        return [];
    }

    /**
     * True when API error indicates missing Vindi payment profile / token on a mismatched sub.
     */
    public static function isMissingPaymentProfileError(string $message): bool
    {
        $message = strtolower($message);

        return strpos($message, 'payment_profile_id') !== false
            || strpos($message, 'gateway_token') !== false;
    }
}
<?php

namespace RM_PagBank\Connect\Recurring;

use RM_PagBank\Connect;
use RM_PagBank\Connect\Recurring;
use RM_PagBank\Helpers\Functions;
use RM_PagBank\Helpers\Params;
use RM_PagBank\Helpers\Recurring as RecurringHelper;
use RM_PagBank\Partner\Capabilities;
use stdClass;
use WC_Order;
use WP_Error;

/**
 * Recurring PIX (Vindi only).
 *
 * PIX can't be charged without the customer. So, instead of creating the cycle order from cron (like cards):
 *  1. cron e-mails the customer X days before next_bill_at with a link;
 *  2. the link opens a confirmation page ("Gerar Código PIX"); only the click creates the child order and QR Code;
 *  3. the customer lands on the order received page with the QR Code;
 *  4. when the cycle isn't paid by next_bill_at the subscription is SUSPENDED, and canceled after the grace days.
 *
 * PB-1114
 */
final class RecurringPix
{
    /** Query var (GET/POST) that identifies a request to the e-mail link / confirmation page. */
    public const LINK_VAR = 'rm_pagbank_pix_link';

    /** Query var that identifies a request coming from My Account (logged in customer). */
    public const ACCOUNT_VAR = 'rm_pagbank_pix_account';

    /** Max generated child orders (QR Codes) for the same cycle. Protects against abuse and API spam. */
    public const MAX_ORDERS_PER_CYCLE = 5;

    /** Child orders (cycle) metadata. */
    private const ORDER_CYCLE_META = '_rm_recurring_pix_cycle';
    private const ORDER_APPLIED_META = '_rm_recurring_pix_applied';
    private const ORDER_VIA_LINK_META = '_rm_recurring_pix_link_order';

    private const TOKEN_REGEX = '/^[a-f0-9]{64}$/';

    public static function register(): void
    {
        add_action('rm_pagbank_cron_process_recurring_payments', [self::class, 'processCron'], 20);
        add_action('template_redirect', [self::class, 'maybeHandleRequest'], 1);
        add_filter('rm_pagbank_account_recurring_actions', [self::class, 'filterAccountActions'], 20, 2);
        add_filter('woocommerce_order_received_verify_known_shoppers', [self::class, 'maybeSkipKnownShopperVerification']);
        // cancelled by any path (notification, expired PIX cron, admin): the cycle may get a new code
        add_action('woocommerce_order_status_cancelled', [self::class, 'onOrderCancelledOrFailed'], 10, 1);
        add_action('woocommerce_order_status_failed', [self::class, 'onOrderCancelledOrFailed'], 10, 1);
    }

    /**
     * @param int $orderId
     */
    public static function onOrderCancelledOrFailed($orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || $order->get_meta(self::ORDER_VIA_LINK_META) !== 'yes') {
            return;
        }
        $subscription = (new Recurring())->getSubscriptionFromOrder($order->get_parent_id('edit'));
        if ($subscription instanceof stdClass) {
            self::clearPendingOrder((int) $subscription->id, (int) $order->get_id());
        }
    }

    //region settings & detection

    /**
     * @param object|array|null $subscription Row from pagbank_recurring (or array)
     */
    public static function isPixSubscription($subscription): bool
    {
        if (!$subscription) {
            return false;
        }
        $paymentInfo = is_object($subscription) ? ($subscription->payment_info ?? null) : ($subscription['payment_info'] ?? null);
        $info = RecurringHelper::normalizePaymentInfo($paymentInfo);

        return ($info['method'] ?? '') === 'pix';
    }

    /**
     * Recurring PIX is offered only to Vindi stores and only when selected in the recurring settings.
     */
    public static function isAcceptedInSettings(): bool
    {
        if (!self::storeSupportsRecurringPix()) {
            return false;
        }

        return in_array('pix', self::acceptedMethods(), true);
    }

    public static function storeSupportsRecurringPix(): bool
    {
        try {
            return (new Capabilities())->hasRecurringPix();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return string[]
     */
    public static function acceptedMethods(): array
    {
        $methods = Params::getRecurringConfig('recurring_payments', 'cc');
        if (is_string($methods)) {
            $methods = $methods === '' ? [] : [$methods];
        }

        return is_array($methods) ? array_values($methods) : [];
    }

    public static function noticeDays(): int
    {
        return max(1, min(30, (int) Params::getRecurringConfig('recurring_notice_days', '3')));
    }

    public static function graceDays(): int
    {
        return max(1, min(30, (int) Params::getRecurringConfig('recurring_pix_grace_days', '3')));
    }

    /**
     * Whether PIX can be offered for the current cart (checkout). With a zero-value trial there's nothing to pay.
     */
    public static function isAcceptedForCart(): bool
    {
        if (!self::isAcceptedInSettings() || !function_exists('WC') || !WC()->cart) {
            return false;
        }
        $recHelper = new RecurringHelper();
        if ($recHelper->getCartRecurringTrial() && (float) WC()->cart->get_total('edit') <= 0) {
            return false;
        }

        return true;
    }

    //endregion

    //region cron

    public static function processCron(): void
    {
        if (!self::storeSupportsRecurringPix()) {
            return;
        }

        self::cancelExpiredSuspended();
        self::suspendOverdue();
        self::sendReminders();
    }

    /**
     * @param string $where SQL condition (already prepared)
     *
     * @return stdClass[]
     */
    private static function getPixSubscriptions(string $where): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'pagbank_recurring';
        $like = '%' . $wpdb->esc_like('"method":"pix"') . '%';
        $sql = $wpdb->prepare("SELECT * FROM {$table} WHERE payment_info LIKE %s AND ", $like) . $where;
        $rows = $wpdb->get_results($sql);

        return array_values(array_filter((array) $rows, [self::class, 'isPixSubscription']));
    }

    /**
     * ACTIVE PIX subscriptions that will be due within the notice days: e-mails the payment link (once per cycle).
     */
    private static function sendReminders(): void
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $limit = gmdate('Y-m-d H:i:s', time() + self::noticeDays() * DAY_IN_SECONDS);
        $where = $wpdb->prepare(
            "status = 'ACTIVE' AND next_bill_at > %s AND next_bill_at <= %s "
            . "AND (pix_notified_for IS NULL OR pix_notified_for <> next_bill_at)",
            $now,
            $limit
        );
        $recHelper = new RecurringHelper();

        foreach (self::getPixSubscriptions($where) as $subscription) {
            if (!$recHelper->hasSubscriptionChargeRemaining($subscription)) {
                continue;
            }
            self::sendLinkEmail($subscription, 'reminder');
        }
    }

    /**
     * ACTIVE PIX subscriptions past next_bill_at without payment become SUSPENDED (content/access restriction
     * logic relies on this status) and receive a new link.
     */
    private static function suspendOverdue(): void
    {
        global $wpdb;
        $where = $wpdb->prepare("status = 'ACTIVE' AND next_bill_at <= %s", gmdate('Y-m-d H:i:s'));
        $recurring = new Recurring();
        $recHelper = new RecurringHelper();

        foreach (self::getPixSubscriptions($where) as $subscription) {
            if (!$recHelper->hasSubscriptionChargeRemaining($subscription)) {
                $recurring->completeSubscription($subscription);
                continue;
            }

            $reason = __('O pagamento do PIX deste ciclo não foi realizado até o vencimento.', 'pagbank-connect');
            $updated = $recurring->updateSubscription($subscription, [
                'status'                   => 'SUSPENDED',
                'suspended_at'             => gmdate('Y-m-d H:i:s'),
                'suspended_reason'         => $reason,
                'retry_attempts_remaining' => null,
            ]);
            if (!$updated) {
                continue;
            }
            $subscription->status = 'SUSPENDED';
            $subscription->suspended_reason = $reason;
            self::sendLinkEmail($subscription, 'overdue');
        }
    }

    /**
     * SUSPENDED PIX subscriptions whose grace period is over are canceled.
     */
    private static function cancelExpiredSuspended(): void
    {
        global $wpdb;
        $limit = gmdate('Y-m-d H:i:s', time() - self::graceDays() * DAY_IN_SECONDS);
        $where = $wpdb->prepare("status = 'SUSPENDED' AND suspended_at IS NOT NULL AND suspended_at <= %s", $limit);
        $recurring = new Recurring();

        foreach (self::getPixSubscriptions($where) as $subscription) {
            // A QR Code generated in the last 24h may still be paid; give it the chance.
            $pendingId = (int) ($subscription->pix_pending_order_id ?? 0);
            if ($pendingId > 0) {
                $pending = wc_get_order($pendingId);
                if (
                    $pending instanceof WC_Order
                    && $pending->has_status(['pending', 'on-hold'])
                    && $pending->get_date_created()
                    && (time() - $pending->get_date_created()->getTimestamp()) < DAY_IN_SECONDS
                ) {
                    continue;
                }
            }
            $recurring->cancelSubscription(
                $subscription,
                __('O pagamento via PIX não foi realizado dentro do prazo.', 'pagbank-connect'),
                'FAILURE'
            );
        }
    }

    /**
     * Immediate PIX cycle notice (e.g. customer advanced charge to today) — PB-1126.
     * Does not create the QR; e-mail/account link creates the cycle order on demand.
     */
    public static function notifyDueNow(stdClass $subscription): void
    {
        if (!self::isPixSubscription($subscription)) {
            return;
        }
        self::sendLinkEmail($subscription, 'overdue');
    }

    /**
     * Creates a fresh token and sends the e-mail.
     *
     * @param stdClass $subscription
     * @param string   $context      reminder|overdue
     */
    private static function sendLinkEmail(stdClass $subscription, string $context): void
    {
        global $wpdb;
        $lockKey = 'rm_pagbank_pix_mail_' . (int) $subscription->id;
        if (get_transient($lockKey)) {
            return;
        }
        set_transient($lockKey, 1, 5 * MINUTE_IN_SECONDS);

        $url = self::issueLink($subscription);
        // Marks this cycle as notified before sending, so a mail failure never turns into a mail loop.
        $wpdb->update(
            $wpdb->prefix . 'pagbank_recurring',
            ['pix_notified_for' => $subscription->next_bill_at],
            ['id' => (int) $subscription->id],
            ['%s'],
            ['%d']
        );

        do_action(
            $context === 'overdue' ? 'pagbank_recurring_pix_overdue_notification' : 'pagbank_recurring_pix_reminder_notification',
            $subscription,
            $url
        );
    }

    //endregion

    //region token

    /**
     * Generates a new payment link token for the subscription (invalidating the previous one).
     * The plain token only exists in the returned URL (e-mail); the database keeps its SHA-256.
     */
    public static function issueLink(stdClass $subscription): string
    {
        global $wpdb;
        $token = bin2hex(random_bytes(32));
        $base = max((int) strtotime($subscription->next_bill_at . ' UTC'), time());
        $expires = gmdate('Y-m-d H:i:s', $base + self::graceDays() * DAY_IN_SECONDS);

        $wpdb->update(
            $wpdb->prefix . 'pagbank_recurring',
            [
                'pix_link_hash'       => hash('sha256', $token),
                'pix_link_expires_at' => $expires,
            ],
            ['id' => (int) $subscription->id],
            ['%s', '%s'],
            ['%d']
        );

        return add_query_arg(
            [
                self::LINK_VAR => 1,
                'sub'          => (int) $subscription->id,
                't'            => $token,
            ],
            home_url('/')
        );
    }

    private static function getSubscription(int $id): ?stdClass
    {
        global $wpdb;
        if ($id <= 0) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}pagbank_recurring WHERE id = %d", $id));

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Validates the link token and returns the subscription. Generic null on any failure.
     */
    public static function getSubscriptionByToken(int $id, string $token): ?stdClass
    {
        $subscription = self::getSubscription($id);
        $valid = preg_match(self::TOKEN_REGEX, $token) === 1;
        $storedHash = $subscription ? (string) ($subscription->pix_link_hash ?? '') : '';
        // always compare, so timing doesn't reveal whether the subscription exists
        $matches = hash_equals($storedHash !== '' ? $storedHash : str_repeat('0', 64), hash('sha256', $token));

        if (!$subscription || !$valid || $storedHash === '' || !$matches) {
            return null;
        }
        if (!self::isPixSubscription($subscription)) {
            return null;
        }
        if (!in_array($subscription->status, ['ACTIVE', 'SUSPENDED'], true)) {
            return null;
        }
        $expires = (int) strtotime(((string) $subscription->pix_link_expires_at) . ' UTC');
        if (!$expires || $expires < time()) {
            return null;
        }

        return $subscription;
    }

    //endregion

    //region request handling

    public static function maybeHandleRequest(): void
    {
        if (!empty($_REQUEST[self::LINK_VAR])) { // phpcs:ignore WordPress.Security.NonceVerification
            self::handleLinkRequest();
            return;
        }
        if (!empty($_GET[self::ACCOUNT_VAR])) { // phpcs:ignore WordPress.Security.NonceVerification
            self::handleAccountRequest();
        }
    }

    private static function clientIp(): string
    {
        // REMOTE_ADDR on purpose: forwarded headers are spoofable and would defeat the rate limit.
        return isset($_SERVER['REMOTE_ADDR']) ? (string) wp_unslash($_SERVER['REMOTE_ADDR']) : '';
    }

    /**
     * Counts a hit in a bucket. True when the limit was already reached.
     */
    private static function hit(string $bucket, int $limit, int $window): bool
    {
        $key = 'rm_pb_pix_' . md5($bucket);
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return true;
        }
        set_transient($key, $count + 1, $window);

        return false;
    }

    private static function isBlocked(string $bucket, int $limit): bool
    {
        return (int) get_transient('rm_pb_pix_' . md5($bucket)) >= $limit;
    }

    private static function sendSecurityHeaders(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        }
        add_filter('wp_robots', 'wp_robots_no_robots');
        add_action('wp_head', static function () {
            echo '<meta name="referrer" content="no-referrer" />' . "\n";
        });
    }

    private static function handleLinkRequest(): void
    {
        self::sendSecurityHeaders();

        $isPost = isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
        $source = $isPost ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification
        $subscriptionId = isset($source['sub']) ? absint(wp_unslash($source['sub'])) : 0;
        $token = isset($source['t']) && is_string($source['t'])
            ? strtolower(sanitize_text_field(wp_unslash($source['t'])))
            : '';
        $ip = self::clientIp();

        if (self::hit('all:' . $ip, 60, 10 * MINUTE_IN_SECONDS) || self::isBlocked('fail:' . $ip, 10)) {
            self::renderMessage(
                __('Muitas tentativas', 'pagbank-connect'),
                __('Muitas tentativas em pouco tempo. Aguarde alguns minutos e tente novamente.', 'pagbank-connect'),
                429
            );
            return;
        }

        $subscription = self::getSubscriptionByToken($subscriptionId, $token);
        if (!$subscription) {
            self::hit('fail:' . $ip, 10, 10 * MINUTE_IN_SECONDS);
            Functions::log('Link de PIX recorrente inválido ou expirado.', 'info', ['subscription' => $subscriptionId]);
            self::renderMessage(
                __('Link inválido ou expirado', 'pagbank-connect'),
                __('Este link não é mais válido. Acesse sua conta para gerenciar a assinatura ou aguarde o próximo e-mail.', 'pagbank-connect'),
                403
            );
            return;
        }

        if (!$isPost) {
            self::renderConfirmation($subscription, $token);
            return;
        }

        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'rm_pagbank_pix_link_' . (int) $subscription->id)) {
            self::renderConfirmation($subscription, $token, __('A página expirou. Clique novamente em "Gerar Código PIX".', 'pagbank-connect'));
            return;
        }

        $result = self::generateCycleOrder($subscription);
        if (is_wp_error($result)) {
            self::renderConfirmation($subscription, $token, $result->get_error_message());
            return;
        }

        wp_safe_redirect($result);
        exit;
    }

    private static function handleAccountRequest(): void
    {
        $subscriptionId = isset($_GET['sub']) ? absint(wp_unslash($_GET['sub'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification
        $accountUrl = wc_get_page_permalink('myaccount');
        if (!is_user_logged_in()) {
            wp_safe_redirect($accountUrl);
            exit;
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $subscription = self::getSubscription($subscriptionId);
        $viewUrl = wc_get_endpoint_url('rm-pagbank-subscriptions-view', $subscriptionId, $accountUrl);
        if (
            !$subscription
            || !wp_verify_nonce($nonce, 'rm_pagbank_pix_account_' . $subscriptionId)
            || !self::isPixSubscription($subscription)
            || !self::currentUserOwns($subscription)
        ) {
            wc_add_notice(__('Não foi possível gerar o código PIX.', 'pagbank-connect'), 'error');
            wp_safe_redirect($accountUrl);
            exit;
        }

        if (!self::canGenerateFromAccount($subscription)) {
            wc_add_notice(__('O código PIX desta assinatura ainda não está disponível.', 'pagbank-connect'), 'notice');
            wp_safe_redirect($viewUrl);
            exit;
        }

        $result = self::generateCycleOrder($subscription);
        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
            wp_safe_redirect($viewUrl);
            exit;
        }

        wp_safe_redirect($result);
        exit;
    }

    private static function currentUserOwns(stdClass $subscription): bool
    {
        $initialOrder = wc_get_order($subscription->initial_order_id);

        return $initialOrder instanceof WC_Order
            && (int) $initialOrder->get_customer_id() > 0
            && (int) $initialOrder->get_customer_id() === get_current_user_id();
    }

    //endregion

    //region pages

    /**
     * Renders the confirmation page (inside the theme layout) with the "Gerar Código PIX" button.
     */
    private static function renderConfirmation(stdClass $subscription, string $token, string $error = ''): void
    {
        $initialOrder = wc_get_order($subscription->initial_order_id);
        $recHelper = new RecurringHelper();
        $amount = (float) $subscription->recurring_amount;
        if ($recHelper->hasSubscriptionDiscountRemaining($subscription)) {
            $amount -= (float) $subscription->recurring_discount_amount;
        }

        $items = [];
        if ($initialOrder instanceof WC_Order) {
            foreach ($initialOrder->get_items() as $item) {
                $items[] = $item->get_name();
            }
        }

        $expiry = (int) Params::getPixConfig('pix_expiry_minutes', 1440);
        $html = wc_get_template_html(
            'recurring/pix-link-confirm.php',
            [
                'subscription' => $subscription,
                'order'        => $initialOrder,
                'items'        => $items,
                'amount'       => max(0, $amount),
                'validity'     => Params::convertMinutesToHumanTime($expiry),
                'token'        => $token,
                'error'        => $error,
                'form_action'  => home_url('/'),
            ],
            Connect::DOMAIN,
            WC_PAGSEGURO_CONNECT_TEMPLATES_DIR
        );

        self::renderPage(__('Gerar Código PIX', 'pagbank-connect'), $html);
    }

    private static function renderMessage(string $title, string $message, int $status): void
    {
        $html = '<div class="woocommerce rm-pagbank-pix-link"><div class="woocommerce-info">'
            . esc_html($message) . '</div></div>';
        self::renderPage($title, $html, $status);
    }

    /**
     * Shows $html as the content of a regular site page, so header, footer and styles come from the active theme
     * (classic or block). Falls back to get_header()/get_footer() when the store has no My Account page.
     */
    private static function renderPage(string $title, string $html, int $status = 200): void
    {
        $hostId = (int) wc_get_page_id('myaccount');
        if ($hostId > 0 && get_post($hostId)) {
            global $wp_query;
            // The URL is not the page permalink; avoid a canonical redirect that would hop (and echo the token).
            remove_action('template_redirect', 'redirect_canonical');
            $wp_query->query(['page_id' => $hostId, 'post_type' => 'page']);
            status_header($status);
            add_filter('the_content', static function ($content) use ($html) {
                return (in_the_loop() && is_main_query()) ? $html : $content;
            }, PHP_INT_MAX);
            add_filter('the_title', static function ($postTitle, $postId = 0) use ($title, $hostId) {
                return ((int) $postId === $hostId && in_the_loop()) ? $title : $postTitle;
            }, PHP_INT_MAX, 2);
            add_filter('pre_get_document_title', static function () use ($title) {
                return $title . ' – ' . get_bloginfo('name');
            });
            return; // WordPress carries on and loads the page template
        }

        status_header($status);
        get_header();
        echo '<div class="woocommerce rm-pagbank-pix-link" style="max-width:720px;margin:2em auto;padding:0 1em;">';
        echo '<h1>' . esc_html($title) . '</h1>' . $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</div>';
        get_footer();
        exit;
    }

    //endregion

    //region cycle order

    /**
     * My Account: customer can generate the code when the cycle is near/overdue (or a code is already pending).
     */
    public static function canGenerateFromAccount(stdClass $subscription): bool
    {
        if (!self::isPixSubscription($subscription)) {
            return false;
        }
        if ($subscription->status === 'SUSPENDED') {
            return true;
        }
        if ($subscription->status !== 'ACTIVE') {
            return false;
        }
        if ((int) ($subscription->pix_pending_order_id ?? 0) > 0) {
            return true;
        }

        return (int) strtotime($subscription->next_bill_at . ' UTC') <= time() + self::noticeDays() * DAY_IN_SECONDS;
    }

    public static function accountUrl(stdClass $subscription): string
    {
        return wp_nonce_url(
            add_query_arg(
                [self::ACCOUNT_VAR => 1, 'sub' => (int) $subscription->id],
                wc_get_page_permalink('myaccount')
            ),
            'rm_pagbank_pix_account_' . (int) $subscription->id
        );
    }

    public static function filterAccountActions($actions, $subscription)
    {
        if (is_admin() || !is_array($actions) || !self::isPixSubscription($subscription)) {
            return $actions;
        }
        unset($actions['update']); // "Atualizar Cartão" makes no sense for PIX
        if (self::canGenerateFromAccount($subscription)) {
            $actions['pix'] = [
                'name'  => __('Gerar Código PIX', 'pagbank-connect'),
                'url'   => self::accountUrl($subscription),
                'class' => 'subscription-button pix',
            ];
        }

        return $actions;
    }

    /**
     * Creates (or returns the already created) PIX child order of the current cycle.
     *
     * @return string|WP_Error Order received URL
     */
    public static function generateCycleOrder(stdClass $subscription)
    {
        $genericError = new WP_Error(
            'rm_pagbank_pix_generation',
            __('Não foi possível gerar o código PIX agora. Tente novamente em instantes.', 'pagbank-connect')
        );

        $subscription = self::getSubscription((int) $subscription->id);
        if (
            !$subscription
            || !self::isPixSubscription($subscription)
            || !in_array($subscription->status, ['ACTIVE', 'SUSPENDED'], true)
            || !self::storeSupportsRecurringPix()
        ) {
            return $genericError;
        }

        $lockName = 'rm_pagbank_pix_lock_' . (int) $subscription->id;
        if (!self::acquireLock($lockName)) {
            return new WP_Error(
                'rm_pagbank_pix_busy',
                __('Estamos gerando o seu código PIX. Aguarde alguns segundos e tente novamente.', 'pagbank-connect')
            );
        }

        try {
            $recurring = new Recurring();
            $recHelper = new RecurringHelper();

            // idempotent: same cycle with a payable order returns that order
            $pendingId = (int) ($subscription->pix_pending_order_id ?? 0);
            if ($pendingId > 0) {
                $pending = wc_get_order($pendingId);
                if ($pending instanceof WC_Order) {
                    if ($pending->is_paid()) {
                        return new WP_Error(
                            'rm_pagbank_pix_paid',
                            __('O pagamento deste ciclo já foi identificado.', 'pagbank-connect')
                        );
                    }
                    if ($pending->has_status(['pending', 'on-hold']) && self::orderHasPixCode($pending)) {
                        return self::orderUrl($pending);
                    }
                }
            }

            if (!$recHelper->hasSubscriptionChargeRemaining($subscription)) {
                return $genericError;
            }

            $cycleKey = (string) $subscription->next_bill_at;
            if (self::countCycleOrders($subscription, $cycleKey) >= self::MAX_ORDERS_PER_CYCLE) {
                Functions::log('Limite de códigos PIX por ciclo atingido.', 'warning', ['subscription' => $subscription->id]);
                return new WP_Error(
                    'rm_pagbank_pix_limit',
                    __('Limite de códigos gerados atingido para este ciclo. Entre em contato com a loja.', 'pagbank-connect')
                );
            }

            if (self::hit('gen:' . (int) $subscription->id, 10, HOUR_IN_SECONDS)) {
                return new WP_Error(
                    'rm_pagbank_pix_rate',
                    __('Muitas tentativas. Aguarde alguns minutos e tente novamente.', 'pagbank-connect')
                );
            }

            $initialOrder = wc_get_order($subscription->initial_order_id);
            if (!$initialOrder instanceof WC_Order) {
                return $genericError;
            }

            $recurringOrder = new RecurringOrder($subscription);
            $order = $recurringOrder->buildChildOrder($initialOrder);
            $order->update_meta_data(self::ORDER_CYCLE_META, $cycleKey);
            $order->update_meta_data(self::ORDER_VIA_LINK_META, 'yes');
            $order->save();

            // set before charging: a concurrent/duplicated request now finds this order
            self::setPendingOrder((int) $subscription->id, (int) $order->get_id());

            try {
                $recurringOrder->processSubscriptionPayment($order, $subscription);
            } catch (\Throwable $e) {
                Functions::log(
                    'Falha ao gerar PIX recorrente: ' . $e->getMessage(),
                    'error',
                    ['subscription' => $subscription->id, 'order' => $order->get_id()]
                );
                $order->update_status(
                    'cancelled',
                    __('Não foi possível gerar o código PIX da recorrência.', 'pagbank-connect')
                );
                self::clearPendingOrder((int) $subscription->id, (int) $order->get_id());

                return $genericError;
            }

            $order->save();
            $order = wc_get_order($order->get_id());
            if (!$order instanceof WC_Order || !self::orderHasPixCode($order)) {
                if ($order instanceof WC_Order && !$order->is_paid()) {
                    $order->update_status(
                        'cancelled',
                        __('A resposta não trouxe um código PIX.', 'pagbank-connect')
                    );
                }
                self::clearPendingOrder((int) $subscription->id, (int) ($order ? $order->get_id() : 0));

                return $genericError;
            }

            return self::orderUrl($order);
        } finally {
            self::releaseLock($lockName);
        }
    }

    private static function orderUrl(WC_Order $order): string
    {
        return $order->get_checkout_order_received_url();
    }

    private static function orderHasPixCode(WC_Order $order): bool
    {
        return (string) \RM_PagBank\Helpers\OrderMeta::get($order, 'pix_qrcode_text') !== ''
            || (string) \RM_PagBank\Helpers\PixQr::getDisplayUrl($order) !== '';
    }

    private static function countCycleOrders(stdClass $subscription, string $cycleKey): int
    {
        $ids = wc_get_orders([
            'parent'     => (int) $subscription->initial_order_id,
            'limit'      => -1,
            'return'     => 'ids',
            'meta_key'   => self::ORDER_CYCLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery
            'meta_value' => $cycleKey, // phpcs:ignore WordPress.DB.SlowDBQuery
        ]);

        return is_array($ids) ? count($ids) : 0;
    }

    private static function setPendingOrder(int $subscriptionId, int $orderId): void
    {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'pagbank_recurring',
            ['pix_pending_order_id' => $orderId],
            ['id' => $subscriptionId],
            ['%d'],
            ['%d']
        );
    }

    /**
     * Clears the pending order only if it is still the given one.
     */
    private static function clearPendingOrder(int $subscriptionId, int $orderId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}pagbank_recurring SET pix_pending_order_id = NULL "
            . "WHERE id = %d AND pix_pending_order_id = %d",
            $subscriptionId,
            $orderId
        ));
    }

    /**
     * Atomic lock (add_option fails when the option already exists). Stale locks (>120s) are taken over.
     */
    private static function acquireLock(string $name): bool
    {
        if (add_option($name, (string) time(), '', false)) {
            return true;
        }
        $since = (int) get_option($name);
        if ($since > 0 && (time() - $since) > 120) {
            delete_option($name);
            return add_option($name, (string) time(), '', false);
        }

        return false;
    }

    private static function releaseLock(string $name): void
    {
        delete_option($name);
    }

    //endregion

    //region payment status

    /**
     * Called when a child order of a PIX subscription changes (see ProcessPayment::updateTransaction).
     *
     * Waiting/expired/canceled child orders must not change the subscription status (a non-paid PIX is handled by
     * cron: SUSPENDED, then canceled after the grace days). A paid one renews the subscription.
     */
    public static function handleChildOrderUpdate(stdClass $subscription, WC_Order $order): void
    {
        $recurring = new Recurring();

        if ($order->has_status(['processing', 'completed'])) {
            if ($order->get_meta(self::ORDER_APPLIED_META) === 'yes') {
                return; // repeated notification
            }
            $order->update_meta_data(self::ORDER_APPLIED_META, 'yes');
            $order->save_meta_data();

            $recHelper = new RecurringHelper();
            // PB-1125: same billing calendar setting as card (shift vs keep_anchor).
            $next = $recHelper->calculateNextBillAfterSuccessfulCharge(
                (string) $subscription->recurring_type,
                (int) $subscription->recurring_cycle,
                $subscription
            );
            $nextStr = $next->format('Y-m-d H:i:s');

            $recurring->updateSubscription($subscription, [
                'status'                   => 'ACTIVE',
                'next_bill_at'             => $nextStr,
                'cycle_due_at'             => $nextStr,
                'retry_attempts_remaining' => null,
                'suspended_reason'         => null,
                'pix_link_hash'            => null,
                'pix_link_expires_at'      => null,
                'pix_pending_order_id'     => null,
            ]);

            if (!$recHelper->hasSubscriptionChargeRemaining($subscription)) {
                $recurring->completeSubscription($subscription);
            }
            return;
        }

        if ($order->has_status(['cancelled', 'failed'])) {
            self::clearPendingOrder((int) $subscription->id, (int) $order->get_id());
        }
    }

    /**
     * The order received page asks known (registered) customers to log in. The customer arrives there from the
     * e-mail link, so for the order that was just generated by the link (valid order key, still unpaid) we skip it.
     *
     * @param bool $verify
     */
    public static function maybeSkipKnownShopperVerification($verify)
    {
        if (!$verify) {
            return $verify;
        }
        $orderId = absint(get_query_var('order-received'));
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if (!$orderId || $key === '') {
            return $verify;
        }
        $order = wc_get_order($orderId);
        if (
            $order instanceof WC_Order
            && $order->get_meta(self::ORDER_VIA_LINK_META) === 'yes'
            && hash_equals((string) $order->get_order_key(), $key)
            && $order->has_status(['pending', 'on-hold'])
            && $order->get_date_created()
            && (time() - $order->get_date_created()->getTimestamp()) < DAY_IN_SECONDS
        ) {
            return false;
        }

        return $verify;
    }

    //endregion
}

<?php
namespace RM_PagBank\Connect\Recurring;

/**
 * Audit log for critical subscription changes (PB-1126).
 */
class RecurringChangelog
{
    public const TABLE = 'pagbank_recurring_log';

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE;
    }

    public static function ensureTable(): void
    {
        global $wpdb;

        $table = self::tableName();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subscription_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            actor_type varchar(20) NOT NULL,
            actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event varchar(64) NOT NULL,
            field_name varchar(64) NULL,
            old_value text NULL,
            new_value text NULL,
            context text NULL,
            PRIMARY KEY  (id),
            KEY subscription_id (subscription_id),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql);
    }

    /**
     * @param array<string, mixed>|null $context
     */
    public static function log(
        int $subscriptionId,
        string $event,
        ?string $field = null,
        $oldValue = null,
        $newValue = null,
        ?array $context = null,
        ?string $actorType = null,
        ?int $actorUserId = null
    ): void {
        global $wpdb;

        self::ensureTable();

        if ($actorType === null || $actorUserId === null) {
            [$actorType, $actorUserId] = self::resolveActor();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert(
            self::tableName(),
            [
                'subscription_id' => $subscriptionId,
                'created_at'      => gmdate('Y-m-d H:i:s'),
                'actor_type'      => sanitize_key($actorType),
                'actor_user_id'   => (int) $actorUserId,
                'event'           => sanitize_key($event),
                'field_name'      => $field !== null ? sanitize_key($field) : null,
                'old_value'       => self::stringify($oldValue),
                'new_value'       => self::stringify($newValue),
                'context'         => $context ? wp_json_encode($context) : null,
            ],
            ['%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s']
        );
    }

    /**
     * @return array{0: string, 1: int} actor_type, actor_user_id
     */
    public static function resolveActor(): array
    {
        if ((defined('DOING_CRON') && DOING_CRON) || (defined('WP_CLI') && WP_CLI)) {
            return ['system', 0];
        }
        if (!is_user_logged_in()) {
            return ['system', 0];
        }
        $uid = (int) get_current_user_id();
        if (current_user_can('manage_woocommerce') || current_user_can('manage_options')) {
            return ['admin', $uid];
        }

        return ['customer', $uid];
    }

    /**
     * @return list<object>
     */
    public static function getForSubscription(int $subscriptionId, int $limit = 50): array
    {
        global $wpdb;

        self::ensureTable();
        $table = self::tableName();
        $limit = max(1, min(200, $limit));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE subscription_id = %d ORDER BY id DESC LIMIT %d",
                $subscriptionId,
                $limit
            )
        );

        return is_array($rows) ? $rows : [];
    }

    public static function actorLabel(object $row): string
    {
        $type = (string) ($row->actor_type ?? '');
        $uid = (int) ($row->actor_user_id ?? 0);
        $name = '';
        if ($uid > 0) {
            $user = get_user_by('id', $uid);
            $name = $user ? $user->display_name : ('#' . $uid);
        }

        switch ($type) {
            case 'admin':
                return $name !== ''
                    ? sprintf(__('Admin (%s)', 'pagbank-connect'), $name)
                    : __('Admin', 'pagbank-connect');
            case 'customer':
                return $name !== ''
                    ? sprintf(__('Cliente (%s)', 'pagbank-connect'), $name)
                    : __('Cliente', 'pagbank-connect');
            default:
                return __('Sistema', 'pagbank-connect');
        }
    }

    public static function eventLabel(object $row): string
    {
        $event = (string) ($row->event ?? '');
        $map = [
            'reschedule_advance'  => __('Antecipação da cobrança', 'pagbank-connect'),
            'reschedule_postpone' => __('Adiamento da cobrança', 'pagbank-connect'),
            'amount_edit'         => __('Valor da assinatura', 'pagbank-connect'),
            'status_change'       => __('Status', 'pagbank-connect'),
            'field_change'        => __('Campo atualizado', 'pagbank-connect'),
        ];

        return $map[$event] ?? $event;
    }

    private static function stringify($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return wp_json_encode($value);
    }
}

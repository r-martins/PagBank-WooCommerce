<?php
namespace RM_PagBank\Connect\Recurring\Admin\Subscriptions;

use RM_PagBank\Helpers\Recurring;
use WP_List_Table;

if ( ! class_exists ( 'SubscriptionDetails' ) ) {
    require_once(dirname(__FILE__) . '/SubscriptionDetails.php');
}

/**
 * Page that shows the subscription details in the admin area
 *
 * @author    Ricardo Martins <ricardo@magenteiro.com>
 * @copyright 2023 Magenteiro
 * @package   RM_PagBank\Connect\Recurring\Admin\Subscriptions
 */
class SubscriptionEdit extends SubscriptionDetails
{
    public function display() {
        $singular = $this->_args['singular'];

        $this->display_tablenav( 'top' );

        $this->screen->render_screen_reader_content( 'heading_list' );
        $action = Recurring::subscriptionActionUrl('edit', $this->subscription);
        ?>
        <form method="post" action="<?php echo esc_url($action); ?>">
            <?php
            // PB-1124: body nonce in addition to the signed action URL.
            wp_nonce_field(
                Recurring::subscriptionActionNonceName('edit', (int) $this->subscription->id),
                '_wpnonce',
                false
            );
            ?>
            <p class="description">
                <?php echo esc_html__(
                    'Alterações de valor, status e datas são registradas no histórico da assinatura.',
                    'pagbank-connect'
                ); ?>
            </p>
            <table class="wp-list-table <?php echo esc_attr(implode(' ', $this->get_table_classes())); ?>">
                <?php $this->print_table_description(); ?>
                <thead>
                <tr>
                    <?php $this->print_column_headers(); ?>
                </tr>
                </thead>

                <tbody id="the-list"
                    <?php if ($singular) {?>
                        data-wp-lists="list:<?php echo esc_attr($singular) ?>"
                        <?php
                    }
                    ?>>
                <?php $this->display_rows_or_placeholder(); ?>
                </tbody>
            </table>
            <button type="submit" class="button button-primary">
                <?php echo esc_html__('Salvar', 'pagbank-connect'); ?>
            </button>
        </form>
        <?php
        $this->display_tablenav( 'bottom' );
    }

    public function prepare_items()
    {
        parent::prepare_items();

        // PB-1126: always expose billing dates on the edit form (even if currently empty / not ACTIVE).
        $date_format = get_option('date_format');
        $time_format = get_option('time_format');
        $hasNext = false;
        $hasCycle = false;
        foreach ($this->items as $row) {
            if (($row['name'] ?? '') === 'Próxima Cobrança') {
                $hasNext = true;
            }
            if (($row['name'] ?? '') === __('Vencimento do ciclo', 'pagbank-connect')) {
                $hasCycle = true;
            }
        }
        if (!$hasNext) {
            $nextRaw = $this->subscription->next_bill_at ?? '';
            $this->items[] = [
                'name'  => 'Próxima Cobrança',
                'value' => $nextRaw
                    ? date_i18n($date_format . ' ' . $time_format, strtotime((string) $nextRaw))
                    : '',
            ];
        }
        if (!$hasCycle) {
            $cycleRaw = $this->subscription->cycle_due_at ?? '';
            $this->items[] = [
                'name'  => __('Vencimento do ciclo', 'pagbank-connect'),
                'value' => ($cycleRaw && $cycleRaw !== '0000-00-00 00:00:00')
                    ? date_i18n($date_format . ' ' . $time_format, strtotime((string) $cycleRaw))
                    : '',
            ];
        }
    }

    /**
     * Editable fields: DB column => row label in prepare_items (PB-1126).
     *
     * @return array<string, string>
     */
    private function get_edit_colluns() {
        return [
            'recurring_amount' => 'Valor Recorrente',
            'status'           => 'Status',
            'next_bill_at'     => 'Próxima Cobrança',
            'cycle_due_at'     => __('Vencimento do ciclo', 'pagbank-connect'),
        ];
    }

    public function column_value($item)
    {
        if ($item['name'] === 'Pedido Inicial') {
            $order = wc_get_order($item['value']);
            if (!$order) {
                return esc_html((string) $item['value']);
            }
            return '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html((string) $item['value']) . '</a>';
        }

        $field = array_search($item['name'], $this->get_edit_colluns(), true);
        if ($field === false) {
            return esc_html((string) $item['value']);
        }

        if ($field === 'status') {
            $current = strtoupper((string) ($this->subscription->status ?? ''));
            $html = '<select name="status">';
            foreach (Recurring::getAllStatuses() as $code => $label) {
                $html .= sprintf(
                    '<option value="%s"%s>%s</option>',
                    esc_attr($code),
                    selected($current, $code, false),
                    esc_html($label)
                );
            }
            $html .= '</select>';

            return $html;
        }

        if ($field === 'next_bill_at' || $field === 'cycle_due_at') {
            $raw = (string) ($this->subscription->{$field} ?? '');
            $value = Recurring::formatDateTimeLocalInput($raw);

            return sprintf(
                '<input type="datetime-local" name="%s" value="%s" step="1" />',
                esc_attr($field),
                esc_attr($value)
            );
        }

        // recurring_amount
        $value = number_format((float) ($this->subscription->recurring_amount ?? $item['value']), 2, ',', '.');

        return "<input type='text' name='" . esc_attr((string) $field) . "' value='" . esc_attr($value) . "'>";
    }
}

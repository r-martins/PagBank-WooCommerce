<?php

namespace RM_PagBank\Tests\Connect\Recurring;

use RM_PagBank\Connect\Gateway;
use RM_PagBank\Helpers\OrderMeta;
use RM_PagBank\Partner\Partner;

/**
 * PB-1130: card child order must advance the billing calendar only once.
 *
 * @covers \RM_PagBank\Traits\ProcessPayment::updateTransaction
 */
class RecurringCardCycleLockTest extends \WP_UnitTestCase
{
    private const TABLE = 'pagbank_recurring';

    public function set_up(): void
    {
        parent::set_up();
        \RM_PagBank\Connect::ensureSchemaTables();
        \RM_PagBank\Connect::upgrade();
        update_option('woocommerce_rm-pagbank-recurring_retry_charge', 'yes');
    }

    public function tear_down(): void
    {
        delete_option('woocommerce_rm-pagbank-recurring_billing_calendar');
        parent::tear_down();
    }

    public function testKeepAnchorDoesNotAdvanceTwiceWhenPaidPayloadChanges(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'keep_anchor');

        [$subscription, $child] = $this->createCardCycle(
            '2026-12-14 19:53:27',
            '2026-12-05 19:53:27'
        );

        $this->payChild($child, 'ev1');
        $afterFirst = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('ACTIVE', $afterFirst->status);
        $this->assertSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));
        $this->assertSame('2027-01-05 19:53:27', $afterFirst->next_bill_at);
        $this->assertSame('2027-01-05 19:53:27', $afterFirst->cycle_due_at);

        $this->payChild(wc_get_order($child->get_id()), 'ev1');
        $afterSame = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame($afterFirst->next_bill_at, $afterSame->next_bill_at);
        $this->assertSame($afterFirst->cycle_due_at, $afterSame->cycle_due_at);

        $this->payChild(wc_get_order($child->get_id()), 'ev2');
        $afterChanged = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame($afterFirst->next_bill_at, $afterChanged->next_bill_at);
        $this->assertSame($afterFirst->cycle_due_at, $afterChanged->cycle_due_at);
    }

    public function testShiftDoesNotAdvanceTwiceWhenPaidPayloadChanges(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'shift');

        [$subscription, $child] = $this->createCardCycle(
            gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS)
        );

        $this->payChild($child, 'shift-1');
        $afterFirst = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));

        $this->payChild(wc_get_order($child->get_id()), 'shift-2');
        $afterReplay = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame($afterFirst->next_bill_at, $afterReplay->next_bill_at);
        $this->assertSame($afterFirst->cycle_due_at, $afterReplay->cycle_due_at);
    }

    public function testDeclinedThenPaidAdvancesOnce(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'keep_anchor');

        [$subscription, $child] = $this->createCardCycle(
            gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS)
        );

        Gateway::updateTransaction($child, $this->payload($child, 'DECLINED', 'ev-decline'));
        $afterDecline = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('SUSPENDED', $afterDecline->status);
        $this->assertNotSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));

        $this->payChild(wc_get_order($child->get_id()), 'ev-paid');
        $afterPaid = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('ACTIVE', $afterPaid->status);
        $this->assertSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));

        $paidNext = $afterPaid->next_bill_at;
        $this->payChild(wc_get_order($child->get_id()), 'ev-paid-again');
        $afterReplay = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame($paidNext, $afterReplay->next_bill_at);
        $this->assertSame($afterPaid->cycle_due_at, $afterReplay->cycle_due_at);
    }

    public function testAlreadyPaidChildWithoutMarkDoesNotAdvanceAfterUpgrade(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'keep_anchor');

        [$subscription, $child] = $this->createCardCycle(
            '2027-01-05 19:53:27',
            '2027-01-05 19:53:27'
        );
        $child->payment_complete('LOCAL' . $child->get_id());
        $child->save();

        $this->assertTrue(wc_get_order($child->get_id())->is_paid());
        $this->assertNotSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));

        $this->payChild(wc_get_order($child->get_id()), 'upgrade-replay');
        $after = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('2027-01-05 19:53:27', $after->next_bill_at);
        $this->assertSame('2027-01-05 19:53:27', $after->cycle_due_at);
        $this->assertSame('yes', wc_get_order($child->get_id())->get_meta('_rm_recurring_cycle_applied'));
    }

    public function testNextChildOrderStillAdvancesTheCalendar(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'keep_anchor');

        [$subscription, $firstChild] = $this->createCardCycle(
            '2026-12-14 19:53:27',
            '2026-12-05 19:53:27'
        );
        $this->payChild($firstChild, 'cycle-1');

        $secondChild = $this->createChild((int) $subscription->initial_order_id);
        $this->payChild($secondChild, 'cycle-2');

        $afterSecond = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('2027-02-05 19:53:27', $afterSecond->next_bill_at);
        $this->assertSame('2027-02-05 19:53:27', $afterSecond->cycle_due_at);
        $this->assertSame('yes', wc_get_order($secondChild->get_id())->get_meta('_rm_recurring_cycle_applied'));
    }

    public function testCanceledPaidChildStillUpdatesSubscription(): void
    {
        update_option('woocommerce_rm-pagbank-recurring_billing_calendar', 'keep_anchor');

        [$subscription, $child] = $this->createCardCycle(
            '2026-12-14 19:53:27',
            '2026-12-05 19:53:27'
        );
        $this->payChild($child, 'paid-then-cancel');
        $afterPaid = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('ACTIVE', $afterPaid->status);

        Gateway::updateTransaction(
            wc_get_order($child->get_id()),
            $this->payload(wc_get_order($child->get_id()), 'CANCELED', 'cancel')
        );
        $afterCancel = $this->reloadSubscription((int) $subscription->id);
        $this->assertSame('CANCELED', $afterCancel->status);
        $this->assertSame($afterPaid->next_bill_at, $afterCancel->next_bill_at);
        $this->assertSame($afterPaid->cycle_due_at, $afterCancel->cycle_due_at);
    }

    /**
     * @return array{0: \stdClass, 1: \WC_Order}
     */
    private function createCardCycle(string $nextBillAt, string $cycleDueAt): array
    {
        global $wpdb;

        $parent = \WC_Helper_Order::create_order();
        $parent->update_meta_data('_recurring_frequency', 'monthly');
        $parent->update_meta_data('_recurring_cycle', 1);
        $parent->save();

        $wpdb->insert($wpdb->prefix . self::TABLE, [
            'initial_order_id' => $parent->get_id(),
            'recurring_amount' => 69.90,
            'status'           => 'ACTIVE',
            'recurring_type'   => 'monthly',
            'recurring_cycle'  => 1,
            'created_at'       => gmdate('Y-m-d H:i:s'),
            'updated_at'       => gmdate('Y-m-d H:i:s'),
            'next_bill_at'     => $nextBillAt,
            'cycle_due_at'     => $cycleDueAt,
            'payment_info'     => wp_json_encode(['method' => 'credit_card', 'partner' => 'vindi']),
        ]);

        $subscription = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $wpdb->insert_id
        ));

        return [$subscription, $this->createChild($parent->get_id())];
    }

    private function createChild(int $parentId): \WC_Order
    {
        $child = \WC_Helper_Order::create_order();
        $child->set_parent_id($parentId);
        $child->set_total(69.90);
        OrderMeta::set($child, 'partner', Partner::VINDI, true, Partner::VINDI);
        OrderMeta::set($child, '_is_recurring', true);
        $child->save();

        return $child;
    }

    private function payChild(\WC_Order $child, string $event): void
    {
        Gateway::updateTransaction($child, $this->payload($child, 'PAID', $event));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(\WC_Order $child, string $status, string $event): array
    {
        return [
            'id'           => 'PBTEST' . $child->get_id(),
            'status'       => $status,
            'event'        => $event,
            'reference_id' => (string) $child->get_id(),
            'partner'      => 'vindi',
            'charges'      => [
                [
                    'id'             => 'LOCAL' . $child->get_id(),
                    'status'         => $status,
                    'amount'         => ['value' => 6990, 'currency' => 'BRL'],
                    'payment_method' => ['type' => 'CREDIT_CARD'],
                    'recurring'      => ['type' => 'SUBSEQUENT'],
                ],
            ],
        ];
    }

    private function reloadSubscription(int $id): \stdClass
    {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $id
        ));
    }
}

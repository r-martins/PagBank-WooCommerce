<?php

namespace RM_PagBank\Tests\Connect\Recurring;

use RM_PagBank\Connect\Recurring\RecurringPix;

/**
 * PB-1114: recurring PIX (payment link, token, cron selection, status handling).
 *
 * @covers \RM_PagBank\Connect\Recurring\RecurringPix
 */
class RecurringPixTest extends \WP_UnitTestCase
{
    private const TABLE = 'pagbank_recurring';

    public function set_up(): void
    {
        parent::set_up();
        \RM_PagBank\Connect::ensureSchemaTables();
        \RM_PagBank\Connect::upgrade();
    }

    private function createSubscription(array $overrides = []): \stdClass
    {
        global $wpdb;
        $order = \WC_Helper_Order::create_order();
        $defaults = [
            'initial_order_id'   => $order->get_id(),
            'recurring_amount'   => 10.00,
            'status'             => 'ACTIVE',
            'recurring_type'     => 'monthly',
            'recurring_cycle'    => 1,
            'created_at'         => gmdate('Y-m-d H:i:s'),
            'updated_at'         => gmdate('Y-m-d H:i:s'),
            'next_bill_at'       => gmdate('Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS),
            'cycle_due_at'       => gmdate('Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS),
            'payment_info'       => wp_json_encode(['method' => 'pix', 'partner' => 'vindi']),
        ];
        $merged = array_merge($defaults, $overrides);
        // Keep cycle_due_at aligned with next_bill_at when only one is overridden (PB-1125).
        if (isset($overrides['next_bill_at']) && !isset($overrides['cycle_due_at'])) {
            $merged['cycle_due_at'] = $overrides['next_bill_at'];
        }
        $wpdb->insert($wpdb->prefix . self::TABLE, $merged);

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $wpdb->insert_id
        ));
    }

    private function tokenFromUrl(string $url): string
    {
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['t'] ?? '');
    }

    public function testIsPixSubscription(): void
    {
        $this->assertTrue(RecurringPix::isPixSubscription((object) ['payment_info' => '{"method":"pix"}']));
        $this->assertFalse(RecurringPix::isPixSubscription((object) ['payment_info' => '{"method":"credit_card"}']));
        $this->assertFalse(RecurringPix::isPixSubscription((object) ['payment_info' => null]));
        $this->assertFalse(RecurringPix::isPixSubscription(null));
    }

    public function testTokenIsStoredHashedAndValidates(): void
    {
        global $wpdb;
        $subscription = $this->createSubscription();
        $url = RecurringPix::issueLink($subscription);
        $token = $this->tokenFromUrl($url);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT pix_link_hash FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $subscription->id
        ));
        $this->assertSame(hash('sha256', $token), $stored);
        $this->assertNotSame($token, $stored, 'The plain token must never be stored');

        $found = RecurringPix::getSubscriptionByToken((int) $subscription->id, $token);
        $this->assertNotNull($found);
        $this->assertSame((int) $subscription->id, (int) $found->id);
    }

    public function testInvalidTokensAreRejected(): void
    {
        $subscription = $this->createSubscription();
        $token = $this->tokenFromUrl(RecurringPix::issueLink($subscription));

        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, str_repeat('a', 64)));
        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, 'short'));
        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, strtoupper($token)));
        $this->assertNull(RecurringPix::getSubscriptionByToken(0, $token));
        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id + 999, $token));
    }

    public function testNewLinkInvalidatesThePreviousOne(): void
    {
        $subscription = $this->createSubscription();
        $first = $this->tokenFromUrl(RecurringPix::issueLink($subscription));
        $second = $this->tokenFromUrl(RecurringPix::issueLink($subscription));

        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, $first));
        $this->assertNotNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, $second));
    }

    public function testExpiredTokenIsRejected(): void
    {
        global $wpdb;
        $subscription = $this->createSubscription();
        $token = $this->tokenFromUrl(RecurringPix::issueLink($subscription));
        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            ['pix_link_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)],
            ['id' => $subscription->id]
        );

        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $subscription->id, $token));
    }

    public function testTokenOfNonPixOrCanceledSubscriptionIsRejected(): void
    {
        global $wpdb;
        $card = $this->createSubscription(['payment_info' => wp_json_encode(['method' => 'credit_card'])]);
        $token = $this->tokenFromUrl(RecurringPix::issueLink($card));
        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $card->id, $token));

        $pix = $this->createSubscription();
        $token = $this->tokenFromUrl(RecurringPix::issueLink($pix));
        $wpdb->update($wpdb->prefix . self::TABLE, ['status' => 'CANCELED'], ['id' => $pix->id]);
        $this->assertNull(RecurringPix::getSubscriptionByToken((int) $pix->id, $token));
    }

    public function testPaidChildOrderRenewsSubscriptionOnlyOnce(): void
    {
        global $wpdb;
        $subscription = $this->createSubscription([
            'status'       => 'SUSPENDED',
            'next_bill_at' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
        ]);
        RecurringPix::issueLink($subscription);
        $child = \WC_Helper_Order::create_order();
        $child->set_status('processing');
        $child->save();

        RecurringPix::handleChildOrderUpdate($subscription, $child);

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $subscription->id
        ));
        $this->assertSame('ACTIVE', $row->status);
        $this->assertNull($row->pix_link_hash);
        $this->assertGreaterThan(time(), strtotime($row->next_bill_at . ' UTC'));

        // repeated notification must not advance the cycle again
        $firstNext = $row->next_bill_at;
        RecurringPix::handleChildOrderUpdate($row, wc_get_order($child->get_id()));
        $again = $wpdb->get_var($wpdb->prepare(
            "SELECT next_bill_at FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d',
            $subscription->id
        ));
        $this->assertSame($firstNext, $again);
    }

    public function testPendingOrCanceledChildOrderDoesNotChangeStatus(): void
    {
        global $wpdb;
        $subscription = $this->createSubscription();
        $child = \WC_Helper_Order::create_order();
        $wpdb->update($wpdb->prefix . self::TABLE, ['pix_pending_order_id' => $child->get_id()], ['id' => $subscription->id]);

        $child->set_status('pending');
        $child->save();
        RecurringPix::handleChildOrderUpdate($subscription, $child);
        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d', $subscription->id));
        $this->assertSame('ACTIVE', $status);

        $child->set_status('cancelled');
        $child->save();
        RecurringPix::handleChildOrderUpdate($subscription, $child);
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}" . self::TABLE . ' WHERE id = %d', $subscription->id));
        $this->assertSame('ACTIVE', $row->status, 'An expired/canceled PIX must not cancel the subscription');
        $this->assertNull($row->pix_pending_order_id);
    }

    public function testCronSkipsAutomaticChargeForPixSubscriptions(): void
    {
        $subscription = $this->createSubscription([
            'next_bill_at' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);
        (new \RM_PagBank\Connect\Recurring())->processRecurringPayments();

        $orders = wc_get_orders(['parent' => $subscription->initial_order_id]);
        $this->assertCount(0, $orders, 'PIX cycle orders are only created when the customer clicks the link');
    }

    public function testAccountActionsForPixSubscription(): void
    {
        $subscription = $this->createSubscription(['status' => 'SUSPENDED']);
        $actions = RecurringPix::filterAccountActions(['update' => ['name' => 'x'], 'cancel' => ['name' => 'y']], $subscription);

        $this->assertArrayNotHasKey('update', $actions);
        $this->assertArrayHasKey('cancel', $actions);
        $this->assertArrayHasKey('pix', $actions);
    }
}

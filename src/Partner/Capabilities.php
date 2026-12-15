<?php

namespace RM_PagBank\Partner;

/**
 * Feature flags by partner (avoids scattered if CONVD).
 */
class Capabilities
{
    /** @var PartnerDetector */
    private $detector;

    /** @var bool|null */
    private $threeDsAvailable;

    public function __construct(?PartnerDetector $detector = null)
    {
        $this->detector = $detector ?: PartnerDetector::fromSettings();
        $this->threeDsAvailable = null;
    }

    public function detector(): PartnerDetector
    {
        return $this->detector;
    }

    public function hasHostedCheckout(): bool
    {
        return $this->detector->isPagBank();
    }

    /**
     * Checkout PB (api.pbintegracoes.com/v1/checkouts → checkout.pbintegracoes.com).
     * Vindi Connect Keys only; PagBank keeps hasHostedCheckout() / redirect.
     */
    public function hasCheckoutPb(): bool
    {
        return $this->detector->isVindi();
    }

    public function hasSplit(): bool
    {
        // PagBank: ACCO_… receivers. Vindi: affiliate_id → bill_affiliates via API v1.
        return $this->detector->isPagBank() || $this->detector->isVindi();
    }

    public function forceNotificationProxy(): bool
    {
        return $this->detector->isVindi();
    }

    public function usesGatewayToken(): bool
    {
        return $this->detector->isVindi();
    }

    public function usesEncryptedCard(): bool
    {
        return $this->detector->isPagBank();
    }

    /**
     * PagBank: always can attempt 3DS via SDK.
     * Vindi: only if credit_card_3ds is active (cached).
     */
    public function has3ds(): bool
    {
        if ($this->detector->isPagBank()) {
            return true;
        }
        if ($this->threeDsAvailable !== null) {
            return $this->threeDsAvailable;
        }
        $this->threeDsAvailable = $this->probeVindi3ds();
        return $this->threeDsAvailable;
    }

    public function hasRecurring(): bool
    {
        // Both partners: recurring UI exists; Vindi needs re-token after migration.
        return true;
    }

    /**
     * PB-1114: recurring PIX (payment link e-mail, order created on click). Vindi only.
     */
    public function hasRecurringPix(): bool
    {
        return $this->detector->isVindi();
    }

    private function probeVindi3ds(): bool
    {
        $fp = $this->detector->fingerprint();
        $cacheKey = 'pagbank_vindi_3ds_' . $fp;
        $minSyncKey = 'pagbank_vindi_3ds_min_sync_' . $fp;
        $cached = get_transient($cacheKey);
        $needMinSync = get_transient($minSyncKey) === false;

        // Availability can stay cached 1h; MPI floor refresh is cheaper cadence (PB-1119).
        if (($cached === '1' || $cached === '0') && !$needMinSync) {
            return $cached === '1';
        }

        try {
            $api = new \RM_PagBank\Helpers\Api();
            $api->setConnectKey($this->detector->getConnectKey());
            $resp = $api->get('payment_methods', ['query' => 'code:credit_card_3ds'], 30);
            // Bootstrap/refresh cached MPI floor from account settings (avoids chicken-egg when
            // the real minimum is below the previous cache and enroll is never reached).
            if (is_array($resp)) {
                \RM_PagBank\Connect\Payments\VindiThreeDsMinimum::maybeUpdateFromPaymentMethods($resp);
                set_transient($minSyncKey, '1', 15 * MINUTE_IN_SECONDS);
            }
            $available = !empty($resp['credit_card_3ds']['available']);
            set_transient($cacheKey, $available ? '1' : '0', HOUR_IN_SECONDS);
            return $available;
        } catch (\Exception $e) {
            set_transient($cacheKey, '0', 15 * MINUTE_IN_SECONDS);
            return false;
        }
    }
}

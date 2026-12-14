<?php

namespace RM_PagBank\Connect\Payments;

/**
 * Cached Vindi MPI 3DS floor (centavos). Hidden option — not shown in admin.
 *
 * Cold start defaults to R$ 600 (Vindi commercial default). Updated when:
 * - enroll returns BELOW_MINIMUM_AMOUNT + minimum_amount (PB-1119)
 * - payment_methods probe exposes minimum_transaction_amount_requiring_authentication
 *   (bootstrap when the real floor is *below* the cached value, so skip does not block learning)
 */
class VindiThreeDsMinimum
{
    public const OPTION_KEY = 'rm_pagbank_vindi_3ds_minimum_cents';

    /** @var int Default MPI floor in centavos (R$ 600,00). */
    public const DEFAULT_CENTS = 60000;

    public static function getCents(): int
    {
        $v = (int) get_option(self::OPTION_KEY, self::DEFAULT_CENTS);
        return $v > 0 ? $v : self::DEFAULT_CENTS;
    }

    public static function getReais(): float
    {
        return round(self::getCents() / 100, 2);
    }

    /**
     * Restore commercial default (R$ 600) when the account does not expose a floor.
     */
    public static function resetToDefault(): bool
    {
        if (self::getCents() === self::DEFAULT_CENTS) {
            return false;
        }
        update_option(self::OPTION_KEY, self::DEFAULT_CENTS, false);

        return true;
    }

    /**
     * @param mixed $minimumAmountReais Vindi sends reais (number or numeric string), e.g. "5" or 600.
     */
    public static function maybeUpdateFromMinimumAmount($minimumAmountReais): bool
    {
        if ($minimumAmountReais === null || $minimumAmountReais === '') {
            return false;
        }
        if (!is_numeric($minimumAmountReais)) {
            return false;
        }
        $reais = (float) $minimumAmountReais;
        if ($reais < 0) {
            return false;
        }
        $cents = (int) round($reais * 100);
        // Align with the hard R$ 1,00 gate already used before enroll.
        if ($cents < 100) {
            $cents = 100;
        }
        if ($cents === self::getCents()) {
            return false;
        }
        update_option(self::OPTION_KEY, $cents, false);

        return true;
    }

    /**
     * @param array<string, mixed> $enroll Normalized enroll payload (status/reason/minimum_amount).
     */
    public static function maybeUpdateFromEnroll(array $enroll): bool
    {
        $reason = strtoupper((string) (
            $enroll['reason']
            ?? $enroll['skip_reason']
            ?? $enroll['authentication_reason']
            ?? ''
        ));
        $isBelow = $reason === 'BELOW_MINIMUM_AMOUNT'
            || strpos($reason, 'BELOW_MINIMUM') !== false;
        if (!$isBelow) {
            return false;
        }

        return self::maybeUpdateFromMinimumAmount($enroll['minimum_amount'] ?? null);
    }

    /**
     * @param array<string, mixed> $resp GET payment_methods?query=code:credit_card_3ds body.
     */
    public static function maybeUpdateFromPaymentMethods(array $resp): bool
    {
        $methods = $resp['payment_methods'] ?? null;
        if (!is_array($methods)) {
            return false;
        }
        foreach ($methods as $method) {
            if (!is_array($method) || ($method['code'] ?? '') !== 'credit_card_3ds') {
                continue;
            }
            $settings = is_array($method['settings'] ?? null) ? $method['settings'] : [];
            // Prefer explicit min; some sandboxes send "" — treat blank as “use default”.
            $hasMinKey = array_key_exists('minimum_transaction_amount_requiring_authentication', $settings);
            $min = $hasMinKey
                ? $settings['minimum_transaction_amount_requiring_authentication']
                : ($settings['maximum_transaction_amount_allowed_without_authentication'] ?? null);

            if ($min === null || $min === '') {
                // PB-1119: empty string from Vindi (common in sandbox) → R$ 600 default,
                // so a previous account's floor (e.g. 5) is not kept after key switch.
                return self::resetToDefault();
            }

            return self::maybeUpdateFromMinimumAmount($min);
        }

        return false;
    }
}

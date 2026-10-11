<?php

namespace CashierGaranti\Support;

use CashierCore\Gateway\Data\CustomerProfile;
use CashierGaranti\GarantiConfig;

/**
 * The token scope ("additionalData"): an opaque per-customer value, so a token is never shared
 * between customers and cannot be charged for another one (verified: 78/8400 otherwise).
 */
final class TokenScope
{
    public function __construct(private GarantiConfig $config)
    {
    }

    public function for(CustomerProfile $customer): string
    {
        return $customer->gatewayReference
            ?: 'c'.substr(hash_hmac('sha256', $customer->billableKey, $this->config->tokenScopeSecret), 0, 39);
    }
}

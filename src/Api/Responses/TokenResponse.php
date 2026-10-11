<?php

namespace CashierGaranti\Api\Responses;

/**
 * Response of the Kart Saklama /api/token/* calls.
 */
class TokenResponse extends SwitchResponse
{
    public function token(): ?string
    {
        return $this->get('card.token') ?: null;
    }

    public function bin(): ?string
    {
        return $this->get('card.binNumber') ?: null;
    }

    public function maskedNumber(): ?string
    {
        return $this->get('card.maskedNumber') ?: null;
    }

    public function bankName(): ?string
    {
        return $this->get('card.bankName') ?: null;
    }

    public function bankId(): ?string
    {
        return $this->get('card.bankId') ?: null;
    }

    /** The hosted card entry page (token generate without card data). */
    public function directUrl(): ?string
    {
        return $this->get('directUrl') ?: null;
    }
}

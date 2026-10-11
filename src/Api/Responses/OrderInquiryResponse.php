<?php

namespace CashierGaranti\Api\Responses;

/**
 * Response of /api/inquiry/order: the order and its **last** transaction.
 */
class OrderInquiryResponse extends SwitchResponse
{
    /** Transaction types that reverse a sale; they only exist after a successful one. */
    protected const REVERSAL_TYPES = ['refund', 'void', 'partialvoid', 'partialrefund'];

    /**
     * Verified: an unknown order is 12/1202 (the docs say 01/02) and still comes with an
     * "order" object ({"currencyNum": 0}).
     */
    public function notFound(): bool
    {
        return ! $this->hasOrder() && ($this->is('12', '1202') || $this->is('01', '02'));
    }

    /** A 3D Secure payment is not finished yet (or was abandoned): query again later. */
    public function pending3ds(): bool
    {
        return $this->is('02', '04');
    }

    public function hasOrder(): bool
    {
        return is_array($this->get('order')) && $this->get('order.statusCode') !== null;
    }

    /** "00" paid (later refunds keep it), "01" declined, "88" created but unpaid… */
    public function statusCode(): ?string
    {
        return $this->hasOrder() ? (string) $this->get('order.statusCode') : null;
    }

    public function originalAmount(): ?string
    {
        $amount = $this->get('order.originalAmount');

        return $amount !== null ? (string) $amount : null;
    }

    public function currencyNumber(): ?string
    {
        $number = $this->get('order.currencyNum');

        return $number !== null ? (string) $number : null;
    }

    public function transactionType(): string
    {
        return strtolower((string) $this->get('transaction.txnType', ''));
    }

    /**
     * The request id of the sale, needed for refunds. Only known while the sale is the last
     * transaction (not after a refund or void).
     */
    public function saleRequestId(): ?string
    {
        $id = $this->get('transaction.requestId');

        return ! in_array($this->transactionType(), self::REVERSAL_TYPES, true) && $id ? (string) $id : null;
    }

    public function bankCode(): ?string
    {
        $code = $this->get('transaction.acquirerReturnCode') ?? $this->get('transaction.status');

        return $code !== null ? (string) $code : null;
    }

    public function bankMessage(): string
    {
        return (string) ($this->get('transaction.reasonCodeExplText') ?? $this->message() ?? 'The payment was declined.');
    }
}

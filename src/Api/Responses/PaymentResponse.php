<?php

namespace CashierGaranti\Api\Responses;

/**
 * Response of /api/payment/token/auth, /api/payment/refund and /api/payment/void:
 * the Switch header plus the acquirer (Sanal POS) response.
 */
class PaymentResponse extends SwitchResponse
{
    /** GVPS "3D alanlarını girmelisiniz": the terminal does not accept payments without 3D Secure. */
    protected const NEEDS_3DS_CODES = ['0763'];

    /** Switch and the acquirer both approved. */
    public function approved(): bool
    {
        return $this->ok() && (string) ($this->get('acquirerResponse.returnCode') ?? '00') === '00';
    }

    /** The acquirer declined (01/01). */
    public function declined(): bool
    {
        return $this->is('01');
    }

    /** Kart Saklama refused the token before the bank was contacted (78/…). */
    public function tokenError(): bool
    {
        return $this->is('78');
    }

    /** The bank's ISO 8583 response code, e.g. "51". */
    public function bankCode(): ?string
    {
        $code = $this->get('acquirerResponse.returnCode') ?? $this->get('acquirerResponse.reasonCode') ?? $this->reasonCode();

        return $code !== null && $code !== '' ? (string) $code : null;
    }

    /**
     * The bank's own text ("MUSTERI SATIS LIMITI YETERSIZ") says more than errorMessage,
     * which is usually the generic "İşleminizi gerçekleştiremiyoruz.Tekrar deneyiniz".
     */
    public function bankMessage(): string
    {
        return (string) (($this->get('acquirerResponse.extraData')['transaction.response.sysErrMsg'] ?? '')
            ?: $this->get('acquirerResponse.errorMessage')
            ?: ($this->get('acquirerResponse.extraData')['transaction.response.errorMsg'] ?? '')
            ?: ($this->message() ?? 'The payment was declined.'));
    }

    public function needs3ds(): bool
    {
        return in_array($this->bankCode(), self::NEEDS_3DS_CODES, true);
    }

    public function authCode(): ?string
    {
        return $this->get('acquirerResponse.authCode');
    }
}

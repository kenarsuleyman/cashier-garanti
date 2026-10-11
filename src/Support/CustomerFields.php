<?php

namespace CashierGaranti\Support;

use CashierCore\Gateway\Data\CustomerProfile;
use CashierGaranti\GarantiConfig;
use Illuminate\Support\Str;

/**
 * Maps a cashier-core customer to Switch's "cardHolder" and address blocks.
 */
final class CustomerFields
{
    public function __construct(private GarantiConfig $config)
    {
    }

    public function cardHolder(CustomerProfile $customer): array
    {
        return $this->filled([
            'name' => Str::limit($customer->firstName, 50, ''),
            'lastName' => Str::limit($customer->lastName, 50, ''),
            'email' => Str::limit($customer->email, 128, ''),
            'gsm' => $this->phone($customer),
            'ip' => $this->ip($customer),
            'nationalNumber' => $customer->identityNumber,
        ]);
    }

    public function billingAddress(CustomerProfile $customer): array
    {
        $address = $customer->billingAddress;

        return $this->filled([
            'name' => Str::limit($customer->firstName, 50, ''),
            'lastName' => Str::limit($customer->lastName, 50, ''),
            'email' => $customer->email,
            'gsm' => $this->phone($customer),
            'addressDetail' => Str::limit(trim($address->line1.' '.$address->line2), 256, ''),
            'city' => Str::limit($address->city, 50, ''),
            'country' => Str::limit($address->country, 50, ''),
            'zipCode' => $address->zipCode,
        ]);
    }

    /**
     * Garanti requires an IPv4 address; renewals run without a customer, so the server's is used.
     */
    public function ip(CustomerProfile $customer): string
    {
        return $customer->ip && filter_var($customer->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $customer->ip : $this->config->serverIp;
    }

    /** "+90 535 000 00 00" => "5350000000". */
    public function phone(CustomerProfile $customer): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return $digits === '' ? null : (strlen($digits) > 10 ? substr($digits, -10) : $digits);
    }

    private function filled(array $fields): array
    {
        return array_filter($fields, fn ($value) => $value !== null && $value !== '');
    }
}

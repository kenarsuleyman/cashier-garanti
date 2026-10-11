<?php

namespace CashierGaranti;

use CashierCore\Cashier;
use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Typed access to the Garanti driver and its extras:
 *
 *     Garanti::gateway()->cardEntryPage($user->cashierCustomerProfile('garanti'), route('cards.saved'));
 *     Garanti::gateway('storeB')->installmentOptions(Money::of(10000, 'TRY'), '554960');
 */
final class Garanti
{
    /**
     * @param  string|null  $connection  a connection from config('cashier-garanti.connections')
     */
    public static function gateway(?string $connection = null): GarantiGateway
    {
        $gateway = Cashier::gateway('garanti'.($connection !== null ? ":{$connection}" : ''));

        return $gateway instanceof GarantiGateway
            ? $gateway
            : throw GatewayMisconfigured::invalid('garanti', 'the registered "garanti" driver is not '.GarantiGateway::class.'.');
    }
}

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Garanti BBVA Switch credentials (Kart Saklama + Switch API)
    |--------------------------------------------------------------------------
    |
    | Production: e-mail your Sanal POS terminal number to
    | ETicaretDestek@garantibbva.com.tr to get a Switch ID, then set the Switch
    | password in the Switch panel ("Parola Güncelleme"). Set
    | CASHIER_GATEWAY=garanti to make Garanti the default cashier-core gateway.
    |
    | GARANTI_SANDBOX=true uses Garanti's test environment, with its public test
    | credentials when GARANTI_SWITCH_ID / GARANTI_SWITCH_PASSWORD are empty.
    | Configuration is validated when the gateway is first used; run
    | "php artisan cashier:doctor" to check it.
    |
    */

    'sandbox' => env('GARANTI_SANDBOX', false),

    'switch_id' => env('GARANTI_SWITCH_ID'),

    'switch_password' => env('GARANTI_SWITCH_PASSWORD'),

    // Free text identifying the caller in Garanti's logs (max 36 characters).
    'user_id' => env('GARANTI_USER_ID', 'cashier'),

    // Leave empty: the test or live host is picked from "sandbox".
    'base_url' => env('GARANTI_BASE_URL'),

    /*
    |--------------------------------------------------------------------------
    | Routing
    |--------------------------------------------------------------------------
    |
    | The acquiring bank's POS to send payments to: 62 Garanti, 64 İş Bankası,
    | 46 Akbank, 111 QNB, 10 Ziraat, 12 Halkbank, 67 Yapı Kredi. Leave empty to
    | let Switch route by card (other banks need POS credentials in the panel).
    |
    */

    'acquirer_id' => env('GARANTI_ACQUIRER_ID', '62'),

    /*
    |--------------------------------------------------------------------------
    | Card tokens
    |--------------------------------------------------------------------------
    |
    | Tokens are scoped to a customer with Garanti's "additionalData": the same
    | card saved by two customers gets two tokens, and a token cannot be charged
    | for another customer. The scope is an HMAC of the billable key with this
    | secret (defaults to APP_KEY). Changing it only affects newly saved cards.
    |
    */

    'token_scope_secret' => env('GARANTI_TOKEN_SCOPE_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */

    // Shown on Garanti's 3D and payment pages.
    'company_name' => env('GARANTI_COMPANY_NAME', env('APP_NAME')),

    'lang' => env('GARANTI_LANG', 'tr'),

    // Garanti requires a customer IPv4 address; renewals run without a customer, so this is used instead.
    'server_ip' => env('GARANTI_SERVER_IP', '127.0.0.1'),

    'http' => [
        'timeout' => env('GARANTI_HTTP_TIMEOUT', 45),
        'connect_timeout' => env('GARANTI_HTTP_CONNECT_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections (several merchant accounts)
    |--------------------------------------------------------------------------
    |
    | Each connection overrides the settings above. Use it as "garanti:storeB":
    |
    |     $user->newSubscription('default', 'pro')->gateway('garanti:storeB')->create($method);
    |     Garanti::gateway('storeB')->installmentOptions(...);
    |
    | API calls are logged through cashier-core: set CASHIER_LOGGER to a log channel.
    |
    */

    'connections' => [
        // 'storeB' => [
        //     'switch_id' => env('GARANTI_STOREB_SWITCH_ID'),
        //     'switch_password' => env('GARANTI_STOREB_SWITCH_PASSWORD'),
        // ],
    ],

];

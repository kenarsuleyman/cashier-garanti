<?php

namespace CashierGaranti;

use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Validated configuration of one Garanti connection (config/cashier-garanti.php).
 */
final readonly class GarantiConfig
{
    public const TEST_URL = 'https://gbtaksimtunel-integration.garanti.com.tr';

    public const LIVE_URL = 'https://kartsaklamabackend.garanti.com.tr';

    /** Garanti's public test Switch credentials, printed in the Kart Saklama docs. */
    public const TEST_SWITCH_ID = 'CC82C381E078482AB328943FCCB7100C';

    public const TEST_SWITCH_PASSWORD = '123asdASD@';

    public function __construct(
        /** "garanti", or "garanti:connection". */
        public string $gateway,
        public bool $sandbox,
        public string $switchId,
        #[\SensitiveParameter] public string $switchPassword,
        public string $baseUrl,
        public string $userId = 'cashier',
        /** Acquiring bank POS (62 Garanti, 64 İş, 46 Akbank…); null lets Switch route by card. */
        public ?string $acquirerId = '62',
        #[\SensitiveParameter] public string $tokenScopeSecret = '',
        public string $companyName = '',
        public string $lang = 'tr',
        public string $serverIp = '127.0.0.1',
        public int $timeout = 45,
        public int $connectTimeout = 10,
    ) {
    }

    /**
     * @param  array  $config  the "cashier-garanti" config array
     *
     * @throws GatewayMisconfigured
     */
    public static function fromConfig(array $config, ?string $connection = null): self
    {
        $gateway = 'garanti'.($connection !== null ? ":{$connection}" : '');

        if ($connection !== null) {
            $overrides = $config['connections'][$connection] ?? throw GatewayMisconfigured::unknownConnection('garanti', $connection);
            $config = array_replace_recursive($config, $overrides);
        }

        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOL);
        $switchId = (string) ($config['switch_id'] ?? '') ?: ($sandbox ? self::TEST_SWITCH_ID : '');
        $password = (string) ($config['switch_password'] ?? '') ?: ($sandbox ? self::TEST_SWITCH_PASSWORD : '');
        $baseUrl = rtrim((string) ($config['base_url'] ?? '') ?: ($sandbox ? self::TEST_URL : self::LIVE_URL), '/');

        if ($switchId === '' || $password === '') {
            throw GatewayMisconfigured::invalid($gateway, 'set GARANTI_SWITCH_ID and GARANTI_SWITCH_PASSWORD (or GARANTI_SANDBOX=true for the public test credentials).');
        }

        if (! $sandbox && ($baseUrl === self::TEST_URL || $switchId === self::TEST_SWITCH_ID)) {
            throw GatewayMisconfigured::invalid($gateway, 'the test environment or test credentials are configured while GARANTI_SANDBOX is false.');
        }

        $acquirer = (string) ($config['acquirer_id'] ?? '');

        return new self(
            gateway: $gateway,
            sandbox: $sandbox,
            switchId: $switchId,
            switchPassword: $password,
            baseUrl: $baseUrl,
            userId: (string) ($config['user_id'] ?? '') ?: 'cashier',
            acquirerId: $acquirer !== '' ? $acquirer : null,
            tokenScopeSecret: (string) ($config['token_scope_secret'] ?? '') ?: (string) config('app.key'),
            companyName: (string) ($config['company_name'] ?? ''),
            lang: (string) ($config['lang'] ?? 'tr'),
            serverIp: (string) ($config['server_ip'] ?? '') ?: '127.0.0.1',
            timeout: (int) ($config['http']['timeout'] ?? 45),
            connectTimeout: (int) ($config['http']['connect_timeout'] ?? 10),
        );
    }
}

<?php

namespace CashierGaranti\Operations;

use CashierCore\Gateway\Data\HealthCheck;
use CashierGaranti\Api\SwitchClient;
use CashierGaranti\GarantiConfig;
use Throwable;

/**
 * cashier:doctor checks: configuration, reachability, credentials and response signatures.
 */
final class Health
{
    public function __construct(private GarantiConfig $config, private SwitchClient $client)
    {
    }

    /**
     * @return list<HealthCheck>
     */
    public function check(): array
    {
        $checks = [HealthCheck::pass('configuration', ($this->config->sandbox ? 'sandbox' : 'live').", {$this->config->baseUrl}, acquirer ".($this->config->acquirerId ?? 'auto'))];

        if ($this->config->sandbox) {
            $checks[] = HealthCheck::warn('environment', 'GARANTI_SANDBOX is on: payments go to the Garanti test environment.');
        }

        try {
            // A cheap signed call: proves reachability, the Switch ID and the Switch password.
            $response = $this->client->post('/api/inquiry/installment', [
                'acquirer' => ['bankId' => $this->config->acquirerId ?? '62'],
                'firmSwtId' => $this->config->switchId,
            ]);
        } catch (Throwable $e) {
            return [...$checks, HealthCheck::fail('API', $e->getMessage())];
        }

        $checks[] = $response->ok()
            ? HealthCheck::pass('API', 'reachable, credentials accepted')
            : HealthCheck::fail('API', $response->code().' '.$response->errorSummary());

        $checks[] = $response->verified
            ? HealthCheck::pass('response signature', 'verified with the Switch password')
            : HealthCheck::fail('response signature', 'does not verify: check GARANTI_SWITCH_PASSWORD');

        return $checks;
    }
}

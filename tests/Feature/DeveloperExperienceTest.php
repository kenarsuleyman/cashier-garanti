<?php

namespace CashierGaranti\Tests\Feature;

use CashierCore\Cashier;
use CashierCore\Events\GatewayCalled;
use CashierCore\Exceptions\GatewayMisconfigured;
use CashierCore\Models\Payment;
use CashierGaranti\Garanti;
use CashierGaranti\GarantiConfig;
use CashierGaranti\GarantiGateway;
use CashierGaranti\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class DeveloperExperienceTest extends TestCase
{
    public function test_sandbox_mode_uses_the_public_test_credentials(): void
    {
        $config = GarantiConfig::fromConfig(['sandbox' => true]);

        $this->assertSame(GarantiConfig::TEST_URL, $config->baseUrl);
        $this->assertSame(GarantiConfig::TEST_SWITCH_ID, $config->switchId);
        $this->assertSame('garanti', $config->gateway);
    }

    public function test_live_mode_requires_credentials(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('set GARANTI_SWITCH_ID and GARANTI_SWITCH_PASSWORD');

        GarantiConfig::fromConfig(['sandbox' => false]);
    }

    public function test_live_mode_refuses_the_test_environment(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('test environment or test credentials');

        GarantiConfig::fromConfig(['sandbox' => false, 'switch_id' => GarantiConfig::TEST_SWITCH_ID, 'switch_password' => 'x']);
    }

    public function test_live_mode_defaults_to_the_production_host(): void
    {
        $config = GarantiConfig::fromConfig(['sandbox' => false, 'switch_id' => 'LIVE', 'switch_password' => 'secret', 'acquirer_id' => '']);

        $this->assertSame(GarantiConfig::LIVE_URL, $config->baseUrl);
        $this->assertNull($config->acquirerId);
    }

    public function test_connections_override_the_defaults_and_name_the_gateway(): void
    {
        config(['cashier-garanti.connections.storeB' => ['switch_id' => 'STOREB', 'switch_password' => 'secret-b', 'acquirer_id' => '64']]);

        $storeB = Garanti::gateway('storeB');

        $this->assertInstanceOf(GarantiGateway::class, $storeB);
        $this->assertSame('garanti:storeB', $storeB->name());
        $this->assertSame('STOREB', $storeB->config()->switchId);
        $this->assertSame('64', $storeB->config()->acquirerId);
        $this->assertSame(Cashier::gateway('garanti:storeB'), $storeB);
        $this->assertSame('garanti', Garanti::gateway()->name());

        $this->expectException(GatewayMisconfigured::class);
        Garanti::gateway('missing');
    }

    public function test_cards_saved_through_a_connection_charge_through_it(): void
    {
        config(['cashier-garanti.connections.storeB' => ['switch_id' => 'STOREB', 'switch_password' => 'secret-b']]);

        Http::fake([
            '*/api/token/generate' => fn (Request $request) => Http::response($this->signedFor('STOREB', 'secret-b', $request, ['card' => [
                'token' => 'TOKEN-B', 'binNumber' => '554960', 'maskedNumber' => '554960******2019',
            ]])),
        ]);

        $user = $this->createCustomer();
        $method = $user->addPaymentMethod($this->card(), gateway: 'garanti:storeB');

        $this->assertSame('garanti:storeB', $method->gateway);
        $this->assertSame('garanti:storeB', $user->cashierCustomer('garanti:storeB')->gateway);
        Http::assertSent(fn (Request $request) => $request['header']['swtId'] === 'STOREB');
    }

    public function test_api_calls_are_reported_with_card_data_masked(): void
    {
        Event::fake([GatewayCalled::class]);
        Http::fake(['*/api/token/generate' => fn (Request $request) => Http::response($this->tokenGenerated($request))]);

        $this->createCustomer()->addPaymentMethod($this->card());

        Event::assertDispatched(GatewayCalled::class, function (GatewayCalled $event) {
            $this->assertSame('garanti', $event->gateway);
            $this->assertSame('/api/token/generate', $event->endpoint);
            $this->assertSame('***', $event->request['card']['number']);
            $this->assertSame('***', $event->request['header']['hashedData']);
            $this->assertSame('05', $event->request['card']['expireMonth']);
            $this->assertSame(200, $event->status);
            $this->assertSame('00', $event->response['header']['returnCode']);

            return true;
        });
    }

    public function test_3ds_keeps_the_card_stored_before_3ds_in_the_payment_state(): void
    {
        Http::fake(['*/api/token/generate' => fn (Request $request) => Http::response($this->tokenGenerated($request))]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card(), 'save_card' => true])->payment();
        $state = Payment::find($payment->id)->gateway_state;

        $this->assertSame('3ds', $state['flow']);
        $this->assertSame('TOKEN00000000000000000000000001', $state['savedCard']['token']);
        $this->assertSame('2019', $state['savedCard']['lastFour']);
        $this->assertSame($payment->idempotency_key, $payment->gateway_reference);
    }

    public function test_doctor_checks_credentials_and_signatures(): void
    {
        Http::fake(['*/api/inquiry/installment' => fn (Request $request) => Http::response($this->respond($request, ['installmentList' => []]))]);

        $this->artisan('cashier:doctor', ['--gateway' => ['garanti']])
            ->expectsOutputToContain('configuration: sandbox')
            ->expectsOutputToContain('API: reachable, credentials accepted')
            ->expectsOutputToContain('response signature: verified')
            ->assertSuccessful();
    }

    public function test_doctor_fails_when_the_switch_password_is_wrong(): void
    {
        Http::fake(['*/api/inquiry/installment' => fn (Request $request) => Http::response($this->signedFor(self::SWITCH_ID, 'wrong', $request, []))]);

        $this->artisan('cashier:doctor', ['--gateway' => ['garanti']])
            ->expectsOutputToContain('response signature: does not verify')
            ->assertFailed();
    }

    protected function signedFor(string $switchId, string $password, Request $request, array $body): array
    {
        $timestamp = '2026-10-10T23:50:54.023+00:00';
        $header = ['requestId' => $request['header']['requestId'], 'swtId' => $switchId, 'returnCode' => '00', 'reasonCode' => '00', 'message' => 'Başarılı', 'timestamp' => $timestamp];
        $header['hashedData'] = (new \CashierGaranti\Api\Signature($switchId, $password))
            ->hash($header['requestId'], $switchId, '00', '00', 'Başarılı', \CashierGaranti\Api\Signature::epochMillis($timestamp));

        return ['header' => $header] + $body;
    }
}

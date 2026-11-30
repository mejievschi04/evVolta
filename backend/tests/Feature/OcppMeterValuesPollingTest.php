<?php

namespace Tests\Feature;

use App\Console\Commands\OcppServe;
use App\Models\ChargingSession;
use App\Models\OcppCommand;
use App\Models\Station;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * The station already sends periodic MeterValues; the gateway must only poll with
 * TriggerMessage when those stop arriving, otherwise every sample is received twice.
 */
class OcppMeterValuesPollingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ocpp.mode' => 'gateway',
            'services.ocpp.meter_value_sample_interval' => 5,
        ]);
    }

    public function test_no_meter_trigger_while_station_sends_periodic_meter_values(): void
    {
        [$gateway, $station] = $this->chargingStationWithGateway();

        $this->invoke($gateway, 'onMeterValues', $station->fresh(), [
            'connectorId' => 1,
            'transactionId' => 55,
            'meterValue' => [[
                'timestamp' => now()->toIso8601String(),
                'sampledValue' => [['value' => '1200', 'measurand' => 'Energy.Active.Import.Register', 'unit' => 'Wh']],
            ]],
        ]);

        $this->invoke($gateway, 'scheduleActiveSessionTelemetry');

        $this->assertSame(0, $this->meterTriggerCount($station));
    }

    public function test_meter_trigger_is_sent_when_station_is_silent(): void
    {
        [$gateway, $station] = $this->chargingStationWithGateway();

        $this->invoke($gateway, 'scheduleActiveSessionTelemetry');
        $this->assertSame(1, $this->meterTriggerCount($station));

        // Same tick window: no second trigger.
        $this->invoke($gateway, 'scheduleActiveSessionTelemetry');
        $this->assertSame(1, $this->meterTriggerCount($station));
    }

    /**
     * @return array{0: OcppServe, 1: Station}
     */
    private function chargingStationWithGateway(): array
    {
        $user = $this->createPersonalUser(['email' => 'meter-poll@example.test']);
        $station = Station::query()->create([
            'name' => 'VOLTA Meter',
            'location' => 'Chisinau',
            'status' => Station::STATUS_CHARGING,
            'ocpp_identity' => 'meter-poll',
            'ocpp_version' => '1.6J',
            'ocpp_connection_status' => Station::OCPP_CONNECTION_CONNECTED,
            'last_heartbeat_at' => now(),
            'ocpp_configuration' => ['connectors' => [
                1 => ['connectorId' => 1, 'status' => 'Charging'],
            ]],
        ]);
        ChargingSession::query()->create([
            'user_id' => $user->id,
            'station_id' => $station->id,
            'ocpp_connector_id' => 1,
            'ocpp_transaction_id' => '55',
            'start_time' => now()->subMinutes(5),
            'meter_start_kwh' => 1,
            'kwh_consumed' => 0,
        ]);

        $gateway = app(OcppServe::class);
        $gateway->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        (new \ReflectionProperty($gateway, 'clients'))->setValue($gateway, [
            1 => ['handshaken' => true, 'station' => $station],
        ]);

        return [$gateway, $station];
    }

    private function invoke(OcppServe $gateway, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($gateway, $method))->invoke($gateway, ...$args);
    }

    private function meterTriggerCount(Station $station): int
    {
        return OcppCommand::query()
            ->where('station_id', $station->id)
            ->where('action', 'TriggerMessage')
            ->get()
            ->filter(fn (OcppCommand $command) => ($command->payload['requestedMessage'] ?? null) === 'MeterValues')
            ->count();
    }
}

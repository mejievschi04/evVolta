<?php

namespace Tests\Feature;

use App\Models\ChargingSession;
use App\Models\OcppCommand;
use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * "Continua" (resume) was removed: RemoteStart from SuspendedEV never worked on the
 * station, and the app picked the first resumable port instead of the scanned one.
 * A stopped session is restarted with a normal Start (new session, new invoice).
 */
class ChargingResumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_resume_endpoint_is_disabled_and_changes_nothing(): void
    {
        Config::set('services.ocpp.mode', 'simulator');
        Config::set('billing.prepaid_wallet_enabled', false);

        $user = $this->createPersonalUser(['email' => 'resume-disabled@example.test']);
        $station = $this->dualStation('SuspendedEV', 'Available');

        $oldSession = ChargingSession::query()->create([
            'user_id' => $user->id,
            'station_id' => $station->id,
            'ocpp_connector_id' => 1,
            'ocpp_id_tag' => 'VOLTA00000001',
            'ocpp_transaction_id' => '77',
            'start_source' => 'app',
            'start_time' => now()->subMinutes(12),
            'kwh_consumed' => 1.5,
        ]);

        $this->actingAs($user, 'api')
            ->postJson('/api/charging/resume', [
                'station_id' => $station->id,
                'session_id' => $oldSession->id,
                'connector_id' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Sesiunea s-a încheiat. Apasă „Pornește” pentru o sesiune nouă.');

        $this->assertNull($oldSession->fresh()->end_time);
        $this->assertSame(1, ChargingSession::query()->count());
        $this->assertSame(0, OcppCommand::query()->count());
    }

    public function test_no_connector_offers_resume_for_finishing_or_suspended_ports(): void
    {
        Config::set('services.ocpp.mode', 'simulator');

        // Port 1 left in Finishing by another user's overnight session; port 2 paused.
        $otherUser = $this->createPersonalUser(['email' => 'resume-night@example.test']);
        $user = $this->createPersonalUser(['email' => 'resume-morning@example.test']);
        $station = $this->dualStation('Finishing', 'SuspendedEV');

        ChargingSession::query()->create([
            'user_id' => $otherUser->id,
            'station_id' => $station->id,
            'ocpp_connector_id' => 1,
            'ocpp_transaction_id' => '151',
            'start_time' => now()->subHours(9),
            'end_time' => now()->subMinutes(30),
            'kwh_consumed' => 93,
        ]);

        $connectors = collect($station->fresh()->liveStatus(null, $user)['connectors'] ?? []);

        $this->assertCount(2, $connectors);
        $connectors->each(fn (array $connector) => $this->assertFalse($connector['can_resume']));
    }

    public function test_session_live_never_exposes_can_resume(): void
    {
        Config::set('services.ocpp.mode', 'simulator');

        $user = $this->createPersonalUser(['email' => 'resume-live@example.test']);
        $station = Station::query()->create([
            'name' => 'Dual charger',
            'location' => 'Depou',
            'status' => Station::STATUS_CHARGING,
            'ocpp_connection_status' => Station::OCPP_CONNECTION_CONNECTED,
            'last_heartbeat_at' => now(),
            'ocpp_configuration' => [
                'connectors' => [
                    1 => ['connectorId' => 1, 'status' => 'SuspendedEV'],
                ],
            ],
        ]);

        $session = ChargingSession::query()->create([
            'user_id' => $user->id,
            'station_id' => $station->id,
            'ocpp_connector_id' => 1,
            'ocpp_transaction_id' => '91',
            'start_time' => now()->subMinutes(3),
            'kwh_consumed' => 0.2,
        ]);

        $this->actingAs($user, 'api')
            ->getJson("/api/sessions/{$session->id}/live")
            ->assertOk()
            ->assertJsonPath('can_resume', false)
            ->assertJsonPath('connector_status', 'SuspendedEV');
    }

    private function dualStation(string $connector1Status, string $connector2Status): Station
    {
        return Station::query()->create([
            'name' => 'Dual charger',
            'location' => 'Depou',
            'status' => Station::STATUS_CHARGING,
            'ocpp_identity' => 'resume-station-01',
            'ocpp_version' => '1.6J',
            'ocpp_connection_status' => Station::OCPP_CONNECTION_CONNECTED,
            'last_heartbeat_at' => now(),
            'ocpp_configuration' => [
                'NumberOfConnectors' => 2,
                'connectors' => [
                    1 => ['connectorId' => 1, 'status' => $connector1Status],
                    2 => ['connectorId' => 2, 'status' => $connector2Status],
                ],
            ],
        ]);
    }
}

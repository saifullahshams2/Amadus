<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAppIsInstalled;
use App\Models\Pnr;
use App\Models\SmtpSetting;
use App\Models\User;
use App\Services\Installer\InstallerService;
use App\Services\MailSettingsService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Mail;

class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'))]);
    }

    public function test_every_installer_endpoint_requires_operator_credentials(): void
    {
        EnsureAppIsInstalled::$bypassInTesting = false;
        try {
            config(['app.installer_token' => '']);
            $this->getJson('/install/requirements')->assertForbidden();
            config(['app.installer_token' => 'test-operator-secret']);
            foreach (['GET' => ['/install', '/install/requirements'], 'POST' => ['/install/test-db', '/install']] as $method => $paths) {
                foreach ($paths as $path) {
                    $this->json($method, $path)->assertUnauthorized();
                }
            }
            $this->withBasicAuth('installer', 'test-operator-secret')->getJson('/install/requirements')->assertOk();
        } finally {
            EnsureAppIsInstalled::$bypassInTesting = true;
        }
    }

    public function test_invalid_installer_submission_does_not_flash_database_credentials(): void
    {
        $this->post('/install', ['db_password' => 'test-secret', 'password' => 'test-secret'])
            ->assertSessionHasErrors('username')
            ->assertSessionMissing('_old_input.db_password')
            ->assertSessionMissing('_old_input.password');
    }

    public function test_database_check_rejects_a_destination_outside_server_configuration(): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('The MySQL driver is unavailable.');
        }
        config(['database.connections.mysql.host' => 'approved-db.example.org']);
        $this->postJson('/install/test-db', ['driver' => 'mysql', 'host' => 'another-db.example.org'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'The MySQL destination must match the server DB_HOST and DB_PORT settings.');
    }

    public function test_sqlite_connectivity_check_leaves_no_new_file(): void
    {
        $service = app(InstallerService::class);
        $name = 'test-'.bin2hex(random_bytes(12)).'.sqlite';
        $this->assertTrue($service->testDatabase(['driver' => 'sqlite', 'database_path' => $name])['success']);
        $this->assertFileDoesNotExist(database_path($name));
    }

    public function test_owner_must_reauthenticate_to_change_reset_mail_transport(): void
    {
        $this->actingAs(User::factory()->create());
        $this->put('/profile/smtp', ['enabled' => '0'])->assertSessionHasErrors('current_password');
        $this->assertDatabaseCount('smtp_settings', 0);

        $this->put('/profile/smtp', ['enabled' => '0', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('smtp_settings', 1);
    }

    public function test_profile_errors_do_not_flash_passwords(): void
    {
        $this->actingAs(User::factory()->create());
        $this->put('/profile/name', ['username' => 'guest', 'current_password' => 'password'])
            ->assertSessionHasErrors('username')->assertSessionMissing('_old_input.current_password');
        $this->put('/profile/smtp', [
            'enabled' => 1, 'host' => '127.0.0.1', 'from_address' => 'owner@example.org',
            'current_password' => 'password', 'password' => 'smtp-secret',
        ])->assertSessionHasErrors('host')->assertSessionMissing('_old_input.current_password')
            ->assertSessionMissing('_old_input.password');
    }

    public function test_smtp_connection_uses_the_checked_address_and_original_tls_peer_name(): void
    {
        SmtpSetting::create(['host' => 'relay.example.org', 'enabled' => true, 'port' => 587,
            'encryption' => 'tls', 'from_address' => 'owner@example.org']);
        $service = new class extends MailSettingsService
        {
            protected function resolveHost(string $host): array
            {
                return ['8.8.8.8'];
            }
        };
        $service->apply();
        $stream = Mail::mailer('smtp')->getSymfonyTransport()->getStream();
        $this->assertSame('8.8.8.8', $stream->getHost());
        $this->assertSame('relay.example.org', $stream->getStreamOptions()['ssl']['peer_name']);
    }

    public function test_guest_simulation_is_identical_before_and_after_a_booking_is_stored(): void
    {
        $path = '/api/terminal/execute';
        $request = ['command' => 'RTABC123'];
        $before = $this->postJson($path, $request)->assertOk()->json();
        $this->assertFalse($before['isError']);

        Pnr::create(['record_locator' => 'ABC123', 'user_id' => 'owner', 'data_json' => ['remarks' => ['private']]]);
        $this->postJson($path, $request)->assertOk()->assertExactJson($before);
        $this->postJson($path, ['command' => 'RT1', 'state' => ['lastPnrList' => [$before['updatedState']['activePnr']]]])
            ->assertOk()->assertJsonPath('isError', false);
    }
}

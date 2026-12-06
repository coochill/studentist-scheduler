<?php

namespace Tests\Feature;

use App\Http\Controllers\GoogleCalendarController;
use App\Models\GoogleCalendarConnection;
use App\Models\User;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class GoogleCalendarConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_google_calendar_routes_require_authentication(): void
    {
        $this->getJson('/api/google-calendar/status')->assertUnauthorized();
        $this->postJson('/api/google-calendar/connect')->assertUnauthorized();
        $this->deleteJson('/api/google-calendar/disconnect')->assertUnauthorized();
        $this->getJson('/api/google-calendar/sync/status')->assertUnauthorized();
        $this->postJson('/api/google-calendar/sync')->assertUnauthorized();
        $this->postJson('/api/google-calendar/sync/retry')->assertUnauthorized();
    }

    public function test_user_can_view_their_disconnected_status(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/google-calendar/status')
            ->assertOk()
            ->assertExactJson([
                'connected' => false,
                'email' => null,
                'status' => null,
                'last_synced_at' => null,
            ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/google-calendar/sync')
            ->assertStatus(409);
    }

    public function test_connection_refresh_token_is_encrypted_and_owned_by_user(): void
    {
        $user = User::factory()->create();

        $connection = GoogleCalendarConnection::create([
            'user_id' => $user->id,
            'google_account_id' => 'google-account-1',
            'google_email' => 'user@example.com',
            'refresh_token' => 'refresh-token-value',
            'status' => 'connected',
        ]);

        $this->assertSame('refresh-token-value', $connection->fresh()->refresh_token);
        $this->assertNotSame(
            'refresh-token-value',
            DB::table('google_calendar_connections')->where('id', $connection->id)->value('refresh_token'),
        );

        $otherUser = User::factory()->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/google-calendar/status')
            ->assertExactJson([
                'connected' => false,
                'email' => null,
                'status' => null,
                'last_synced_at' => null,
            ]);
    }

    public function test_connect_returns_google_authorization_url_with_required_scope(): void
    {
        config([
            'services.google_calendar.client_id' => 'client-id',
            'services.google_calendar.client_secret' => 'client-secret',
            'services.google_calendar.redirect_uri' => 'https://example.test/oauth/google-calendar/callback',
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/google-calendar/connect')
            ->assertOk()
            ->assertJsonStructure(['authorization_url']);

        $this->assertStringContainsString(
            rawurlencode('https://www.googleapis.com/auth/calendar.events.owned'),
            $response->json('authorization_url'),
        );
    }

    public function test_callback_rejects_an_unknown_oauth_state(): void
    {
        $this->get('/oauth/google-calendar/callback?state=unknown-state')
            ->assertRedirectContains('google_calendar=invalid_state');
    }

    public function test_callback_saves_verified_identity_when_an_id_token_is_returned(): void
    {
        $user = User::factory()->create();
        $client = Mockery::mock(GoogleClient::class);
        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with('valid-code')
            ->andReturn(['access_token' => 'access-token', 'refresh_token' => 'refresh-token', 'id_token' => 'id-token']);
        $client->shouldReceive('setAccessToken')->once();
        $client->shouldReceive('verifyIdToken')
            ->once()
            ->andReturn(['sub' => 'google-user-123', 'email' => 'owner@example.test']);
        $this->useGoogleClient($client);
        Cache::put('google-calendar-oauth:state-123', $user->getKey(), now()->addMinutes(10));

        $this->get('/oauth/google-calendar/callback?state=state-123&code=valid-code')
            ->assertRedirectContains('google_calendar=connected');

        $this->assertDatabaseHas('google_calendar_connections', [
            'user_id' => $user->getKey(),
            'google_account_id' => 'google-user-123',
            'google_email' => 'owner@example.test',
        ]);
    }

    public function test_callback_succeeds_without_optional_id_token_identity(): void
    {
        $user = User::factory()->create();
        $client = Mockery::mock(GoogleClient::class);
        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with('valid-code')
            ->andReturn(['access_token' => 'access-token', 'refresh_token' => 'refresh-token']);
        $client->shouldReceive('setAccessToken')->once();
        $client->shouldNotReceive('verifyIdToken');
        $this->useGoogleClient($client);
        Cache::put('google-calendar-oauth:state-456', $user->getKey(), now()->addMinutes(10));

        $this->get('/oauth/google-calendar/callback?state=state-456&code=valid-code')
            ->assertRedirectContains('google_calendar=connected');

        $this->assertDatabaseHas('google_calendar_connections', [
            'user_id' => $user->getKey(),
            'google_account_id' => null,
            'google_email' => null,
        ]);
    }

    public function test_callback_handles_access_denial(): void
    {
        $user = User::factory()->create();
        Cache::put('google-calendar-oauth:state-denied', $user->getKey(), now()->addMinutes(10));
        $this->get('/oauth/google-calendar/callback?state=state-denied&error=access_denied')
            ->assertRedirectContains('google_calendar=denied');
        $this->assertDatabaseMissing('google_calendar_connections', ['user_id' => $user->getKey()]);
    }

    public function test_callback_handles_an_invalid_authorization_code(): void
    {
        $user = User::factory()->create();
        $client = Mockery::mock(GoogleClient::class);
        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with('invalid-code')
            ->andReturn(['error' => 'invalid_grant']);
        $this->useGoogleClient($client);
        Cache::put('google-calendar-oauth:state-789', $user->getKey(), now()->addMinutes(10));

        $this->get('/oauth/google-calendar/callback?state=state-789&code=invalid-code')
            ->assertRedirectContains('google_calendar=authorization_failed');
        $this->assertDatabaseMissing('google_calendar_connections', ['user_id' => $user->getKey()]);
    }

    private function useGoogleClient(GoogleClient $client): void
    {
        $controller = new class($client) extends GoogleCalendarController
        {
            public function __construct(private GoogleClient $mockClient) {}

            protected function client(): GoogleClient
            {
                return $this->mockClient;
            }
        };

        $this->app->instance(GoogleCalendarController::class, $controller);
    }
}

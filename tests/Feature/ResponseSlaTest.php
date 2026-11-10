<?php

namespace Tests\Feature;

use App\Services\FirebaseRealtimeDatabase;
use Tests\TestCase;

class ResponseSlaTest extends TestCase
{
    public function test_admin_can_update_the_response_threshold(): void
    {
        $this->mock(FirebaseRealtimeDatabase::class, function ($mock): void {
            $mock->shouldReceive('put')
                ->once()
                ->withArgs(fn (string $url, string $path, array $settings): bool =>
                    $path === 'system_settings/response_sla'
                    && $settings['threshold_minutes'] === 10
                    && $settings['updated_by'] === 'admin@example.test'
                );
        });

        $this->withSession([
            'web_logged_in' => true,
            'web_role' => 'admin',
            'web_user_email' => 'admin@example.test',
        ])->putJson('/admin/settings/response-sla', ['threshold_minutes' => 10])
            ->assertOk()
            ->assertJsonPath('settings.threshold_minutes', 10);
    }

    public function test_non_admin_cannot_update_the_response_threshold(): void
    {
        $firebase = $this->mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldNotReceive('put');

        $this->withSession([
            'web_logged_in' => true,
            'web_role' => 'petugas',
        ])->putJson('/admin/settings/response-sla', ['threshold_minutes' => 10])
            ->assertRedirect('/petugas/dashboard');
    }

    public function test_admin_cannot_set_a_threshold_outside_the_supported_range(): void
    {
        $firebase = $this->mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldNotReceive('put');

        $this->withSession([
            'web_logged_in' => true,
            'web_role' => 'admin',
        ])->putJson('/admin/settings/response-sla', ['threshold_minutes' => 90])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('threshold_minutes');
    }
}

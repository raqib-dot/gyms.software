<?php

namespace Tests\Feature;

use App\Services\GitHubDeployKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GitHubDeployKeyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_deploy_key_sends_read_only_true_by_default(): void
    {
        Http::fake([
            'https://api.github.com/repos/*/keys' => Http::response([
                'id' => 123,
                'key' => 'ssh-rsa AAA...',
            ], 201),
        ]);

        $service = app(GitHubDeployKeyService::class);
        $service->createDeployKey(
            apiToken: 'ghp_test',
            owner: 'acme',
            repo: 'gym-software',
            title: 'test-key',
            publicKey: 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQC',
        );

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.github.com/repos/acme/gym-software/keys') {
                return false;
            }

            $data = $request->data();
            return ($data['read_only'] ?? null) === true;
        });
    }

    public function test_create_deploy_key_reuses_existing_key_when_github_returns_validation_failed(): void
    {
        Http::fake([
            'https://api.github.com/repos/acme/gym-software/keys' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'message' => 'Validation Failed',
                        'errors' => [
                            ['message' => 'key is already in use'],
                        ],
                    ], 422);
                }

                return Http::response([
                    [
                        'id' => 987,
                        'title' => 'test-key',
                        'key' => 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQC existing-comment',
                    ],
                ], 200);
            },
        ]);

        $service = app(GitHubDeployKeyService::class);
        $payload = $service->createDeployKey(
            apiToken: 'ghp_test',
            owner: 'acme',
            repo: 'gym-software',
            title: 'test-key',
            publicKey: 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQC runcloud-node',
        );

        $this->assertSame(987, $payload['id']);

        Http::assertSentCount(2);
    }
}

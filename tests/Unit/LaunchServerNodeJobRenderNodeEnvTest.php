<?php

namespace Tests\Unit;

use App\Jobs\LaunchServerNodeJob;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class LaunchServerNodeJobRenderNodeEnvTest extends TestCase
{
    #[Test]
    public function render_node_env_includes_mail_from_fields_when_provided(): void
    {
        $job = new LaunchServerNodeJob(123);

        $method = new ReflectionMethod(LaunchServerNodeJob::class, 'renderNodeEnv');
        $method->setAccessible(true);

        /** @var string $env */
        $env = $method->invoke($job, [
            'app_url' => 'https://us-01.gyms.software',
            'node_id' => 'f13ace81-fcbe-4549-b1b0-d5584d747e7f',
            'cluster_admin_url' => 'https://gyms.software',
            'cluster_api_token' => 'cluster-token',
            'db_database' => 'gym_us_01',
            'db_username' => 'db_user',
            'db_password' => 'db_pass',
            'tenancy_mode' => 'single_db',
            'php_version' => '8.4',
            'mail_from_address' => 'noreply@gyms.software',
            'mail_from_name' => 'Gyms Software',
        ]);

        $this->assertStringContainsString('MAIL_FROM_ADDRESS=noreply@gyms.software', $env);
        $this->assertStringContainsString('MAIL_FROM_NAME=Gyms Software', $env);
    }

    /**
     * Signature verification records the nonce before accepting a request, so a
     * node with no store rejects every signed cluster call as unauthenticated.
     */
    #[Test]
    public function render_node_env_sets_an_atomic_replay_nonce_store(): void
    {
        config()->set('cluster.replay.cache_store', 'file');

        $job = new LaunchServerNodeJob(123);

        $method = new ReflectionMethod(LaunchServerNodeJob::class, 'renderNodeEnv');
        $method->setAccessible(true);

        /** @var string $env */
        $env = $method->invoke($job, [
            'app_url' => 'https://us-01.gyms.software',
            'node_id' => 'f13ace81-fcbe-4549-b1b0-d5584d747e7f',
            'cluster_admin_url' => 'https://gyms.software',
            'cluster_api_token' => 'cluster-token',
            'db_database' => 'gym_us_01',
            'db_username' => 'db_user',
            'db_password' => 'db_pass',
            'tenancy_mode' => 'single_db',
        ]);

        $this->assertStringContainsString('CLUSTER_REPLAY_CACHE_STORE=database', $env);
        $this->assertStringNotContainsString('CLUSTER_REPLAY_CACHE_STORE=file', $env);
    }
}


<?php

namespace Tests\Unit;

use App\Jobs\LaunchServerNodeJob;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * .env must end up owned by the site's Linux user.
 *
 * NodePanel treats .env as a shared path, so its release-tree normalization
 * deliberately skips it. If the launcher leaves it root-owned, every deploy
 * fails at `npm run build` — vite's loadEnv reads .env before anything else
 * and gets EACCES.
 */
class LaunchServerNodeJobEnvOwnershipTest extends TestCase
{
    private function build(string $method, array $args): string
    {
        $reflection = new ReflectionMethod(LaunchServerNodeJob::class, $method);
        $reflection->setAccessible(true);

        return (string) $reflection->invokeArgs(new LaunchServerNodeJob(1), $args);
    }

    #[Test]
    public function env_write_chowns_to_the_site_user_not_the_directory_owner(): void
    {
        $script = $this->build('buildRemoteEnvWriteCommand', [
            ['/home/gymuklondon1/webapps/gym-node-uk-london-1'],
            "APP_ENV=production\n",
            'gymuklondon1',
        ]);

        // escapeshellarg() quotes with ' on Linux and " on Windows, so match either.
        $this->assertMatchesRegularExpression('/SITE_USER=[\'"]gymuklondon1[\'"]/', $script);
        $this->assertStringContainsString('chown "$SITE_USER:$SITE_GROUP"', $script);

        // The bug: sampling the app directory's owner races with NodePanel
        // chowning the release tree, and root-owns .env when it loses.
        $this->assertStringNotContainsString('stat -c', $script);
        $this->assertStringNotContainsString('root:root', $script);
    }

    #[Test]
    public function env_write_fails_loudly_when_ownership_cannot_be_handed_over(): void
    {
        $script = $this->build('buildRemoteEnvWriteCommand', [
            ['/home/gymuklondon1/webapps/gym-node-uk-london-1'],
            "APP_ENV=production\n",
            'gymuklondon1',
        ]);

        // Previously every chown was suffixed with `2>/dev/null || true`, so a
        // failed handover surfaced only later as an opaque deploy error.
        $this->assertStringNotContainsString('chown "$SITE_USER:$SITE_GROUP" "$APP_PATH/.env" 2>/dev/null || true', $script);
        $this->assertStringContainsString('Failed to chown', $script);
        $this->assertStringContainsString('does not exist on this node', $script);
    }

    #[Test]
    public function env_patch_reapplies_ownership_after_rewriting_the_file(): void
    {
        $script = $this->build('buildRemoteEnvPatchCommand', [
            ['/home/gymuklondon1/webapps/gym-node-uk-london-1'],
            ['APP_URL' => 'https://uk-london-1.gyms.software'],
            'gymuklondon1',
        ]);

        // escapeshellarg() quotes with ' on Linux and " on Windows, so match either.
        $this->assertMatchesRegularExpression('/SITE_USER=[\'"]gymuklondon1[\'"]/', $script);
        $this->assertStringContainsString('chown "$SITE_USER:$SITE_GROUP"', $script);
        $this->assertStringNotContainsString('root:root', $script);
    }

    #[Test]
    public function deploy_artifact_wait_reasserts_ownership_for_the_site_user(): void
    {
        $script = $this->build('buildWaitForRemoteDeployArtifactsCommand', [
            ['/home/gymuklondon1/webapps/gym-node-uk-london-1'],
            'gymuklondon1',
        ]);

        // escapeshellarg() quotes with ' on Linux and " on Windows, so match either.
        $this->assertMatchesRegularExpression('/SITE_USER=[\'"]gymuklondon1[\'"]/', $script);
        $this->assertStringContainsString('chown "$SITE_USER:$(id -gn "$SITE_USER")"', $script);
        $this->assertStringNotContainsString('stat -c', $script);
    }
}

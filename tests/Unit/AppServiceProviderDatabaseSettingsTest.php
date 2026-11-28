<?php

namespace Tests\Unit;

use App\Models\Setting;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AppServiceProviderDatabaseSettingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function database_backed_mailcow_settings_override_runtime_config(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'log');
        config()->set('mail.driver', 'log');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'smtp');
        config()->set('mail.mailers.mailcow.host', 'env-mail.example.com');
        config()->set('mail.mailers.mailcow.port', 587);
        config()->set('mail.mailers.mailcow.username', 'env-noreply@example.com');
        config()->set('mail.mailers.mailcow.password', 'env-secret');
        config()->set('mail.mailers.mailcow.scheme', 'smtp');
        config()->set('mail.mailers.mailcow.timeout', 60);
        config()->set('mail.mailers.mailcow.local_domain', 'example.com');

        Setting::set('mail.platform_mailer', 'mailcow');
        Setting::set('mail.mailers.mailcow.host', 'mail.gyms.software');
        Setting::set('mail.mailers.mailcow.port', 465, 'integer');
        Setting::set('mail.mailers.mailcow.username', 'noreply@gyms.software');
        Setting::set('mail.mailers.mailcow.password', 'db-mailcow-secret', 'encrypted');
        Setting::set('mail.mailers.mailcow.scheme', 'smtps');
        Setting::set('mail.mailers.mailcow.timeout', 45, 'integer');
        Setting::set('mail.mailers.mailcow.local_domain', 'gyms.software');

        $provider = new class($this->app) extends AppServiceProvider
        {
            public function applyDatabaseSettings(): void
            {
                $this->bootDatabaseSettings();
            }
        };

        $provider->applyDatabaseSettings();

        $this->assertSame('mailcow', config('mail.default'));
        $this->assertNull(config('mail.driver'));
        $this->assertSame('mailcow', config('mail.mailers.cluster_relay.admin_mailer'));
        $this->assertSame('mail.gyms.software', config('mail.mailers.mailcow.host'));
        $this->assertSame(465, config('mail.mailers.mailcow.port'));
        $this->assertSame('noreply@gyms.software', config('mail.mailers.mailcow.username'));
        $this->assertSame('db-mailcow-secret', config('mail.mailers.mailcow.password'));
        $this->assertSame('smtps', config('mail.mailers.mailcow.scheme'));
        $this->assertSame(45, config('mail.mailers.mailcow.timeout'));
        $this->assertSame('gyms.software', config('mail.mailers.mailcow.local_domain'));
    }
}

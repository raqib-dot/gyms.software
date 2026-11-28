<?php

namespace Tests\Unit;

use App\Jobs\LaunchServerNodeJob;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * NodePanel site usernames must match /^[a-z][a-z0-9]{0,31}$/ and must not
 * shadow one of its reserved system accounts.
 */
class LaunchServerNodeJobSystemUsernameTest extends TestCase
{
    private function username(string $subdomain): string
    {
        $method = new ReflectionMethod(LaunchServerNodeJob::class, 'buildSystemUsername');
        $method->setAccessible(true);

        return (string) $method->invoke(new LaunchServerNodeJob(1), $subdomain);
    }

    private function assertSatisfiesNodePanelPolicy(string $username): void
    {
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9]{0,31}$/', $username);
        $this->assertLessThanOrEqual(32, mb_strlen($username));
    }

    #[Test]
    public function ordinary_subdomains_keep_their_own_name(): void
    {
        // Hyphens go because NodePanel forbids them, but nothing else is added.
        $this->assertSame('uklon', $this->username('uk-lon'));
        $this->assertSame('uklondon1', $this->username('uk-london-1'));
        $this->assertSame('london2', $this->username('london2'));
    }

    #[Test]
    public function digit_leading_subdomains_are_prefixed_because_useradd_rejects_them(): void
    {
        $username = $this->username('1-london');

        $this->assertSame('gym1london', $username);
        $this->assertSatisfiesNodePanelPolicy($username);
    }

    #[Test]
    public function reserved_names_are_prefixed_rather_than_rejected_by_the_api(): void
    {
        foreach (['mail', 'admin', 'backup', 'root', 'ftp', 'news'] as $reserved) {
            $username = $this->username($reserved);

            $this->assertSame('gym' . $reserved, $username);
            $this->assertSatisfiesNodePanelPolicy($username);
        }
    }

    #[Test]
    public function an_empty_subdomain_still_yields_a_usable_name(): void
    {
        $this->assertSatisfiesNodePanelPolicy($this->username(''));
        $this->assertSatisfiesNodePanelPolicy($this->username('---'));
    }

    #[Test]
    public function overlong_subdomains_are_truncated_but_stay_distinct(): void
    {
        $a = $this->username('london-datacentre-rack-seventeen-alpha');
        $b = $this->username('london-datacentre-rack-seventeen-beta');

        $this->assertSatisfiesNodePanelPolicy($a);
        $this->assertSatisfiesNodePanelPolicy($b);

        // Both share a 32-char prefix, so without a digest they would collide.
        $this->assertNotSame($a, $b);
    }
}

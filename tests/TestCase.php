<?php

namespace Tests;

use App\Models\GymPackageAddon;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // storageReady() remembers a "yes" for the life of the PHP process —
        // right in production, where tables only change at migrate time, but
        // wrong across tests: one that drops these tables to exercise the
        // missing-storage paths must not inherit an earlier test's answer.
        GymPackageAddon::flushStorageReadyMemo();
        GymPaymentConnection::flushStorageReadyMemo();
        MemberBillingProfile::flushStorageReadyMemo();

        // A test that forgets to fake an outbound call would otherwise reach the
        // real API. On CI that is a slow, flaky test at best; at worst the live
        // response — a 401 from Stripe for a fixture key, say — writes itself
        // into the database and fails the test for the wrong reason. Make the
        // unstubbed call throw instead, so the missing fake is what you see.
        Http::preventStrayRequests();
    }
}

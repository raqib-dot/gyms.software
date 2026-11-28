<?php

namespace Tests\Support;

use App\Models\GymPaymentConnection;
use App\Services\GoCardlessClientFactory;

/**
 * A GoCardless client for the staff member console tests: instalment
 * schedules, mandates and outbound payments, recording every call.
 *
 *     $factory = new FakeGoCardlessMemberClientFactory;
 *     $this->app->instance(GoCardlessClientFactory::class, $factory);
 *     ...
 *     $factory->calls['instalment_schedules.create'][0]['params'];
 */
class FakeGoCardlessMemberClientFactory extends GoCardlessClientFactory
{
    /** @var array<string, array<int, mixed>> */
    public array $calls = [];

    /** When set, the named call ("instalment_schedules.create", ...) throws this message. */
    public array $failures = [];

    public string $customerBankAccountId = 'BA_MEMBER_1';

    public string $outboundStatus = 'pending_approval';

    /** Mandate status GoCardless reports; empty leaves the stored one alone on a profile sync. */
    public string $mandateStatus = '';

    /** Direct Debit scheme GoCardless reports for the mandate ("bacs", "sepa_core"); empty when unknown. */
    public string $mandateScheme = '';

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        $factory = $this;

        return new class($factory) {
            public function __construct(private FakeGoCardlessMemberClientFactory $factory) {}

            public function instalmentSchedules(): object
            {
                $factory = $this->factory;

                return new class($factory) {
                    public function __construct(private FakeGoCardlessMemberClientFactory $factory) {}

                    public function createWithSchedule(array $payload = []): object
                    {
                        $this->factory->record('instalment_schedules.create', $payload);

                        return (object) ['id' => 'IS_TEST_1', 'status' => 'pending'];
                    }

                    public function cancel(string $id, array $payload = []): object
                    {
                        $this->factory->record('instalment_schedules.cancel', $id);

                        return (object) ['id' => $id, 'status' => 'cancelled'];
                    }

                    public function get(string $id): object
                    {
                        return (object) ['id' => $id, 'status' => 'active'];
                    }
                };
            }

            public function mandates(): object
            {
                $factory = $this->factory;

                return new class($factory) {
                    public function __construct(private FakeGoCardlessMemberClientFactory $factory) {}

                    public function get(string $id): object
                    {
                        $this->factory->record('mandates.get', $id);

                        return (object) [
                            'id' => $id,
                            'status' => $this->factory->mandateStatus,
                            'scheme' => $this->factory->mandateScheme,
                            'links' => (object) ['customer_bank_account' => $this->factory->customerBankAccountId],
                        ];
                    }
                };
            }

            public function outboundPayments(): object
            {
                $factory = $this->factory;

                return new class($factory) {
                    public function __construct(private FakeGoCardlessMemberClientFactory $factory) {}

                    public function create(array $payload = []): object
                    {
                        $this->factory->record('outbound_payments.create', $payload);

                        return (object) [
                            'id' => 'OUT_TEST_1',
                            'status' => $this->factory->outboundStatus,
                            'amount' => $payload['params']['amount'] ?? 0,
                            'currency' => 'GBP',
                        ];
                    }

                    public function cancel(string $id, array $payload = []): object
                    {
                        $this->factory->record('outbound_payments.cancel', $id);

                        return (object) ['id' => $id, 'status' => 'cancelled'];
                    }

                    public function get(string $id): object
                    {
                        return (object) ['id' => $id, 'status' => $this->factory->outboundStatus];
                    }
                };
            }
        };
    }

    public function record(string $call, mixed $payload): void
    {
        if (isset($this->failures[$call])) {
            throw new \RuntimeException($this->failures[$call]);
        }

        $this->calls[$call][] = $payload;
    }
}

<?php

namespace App\Data;

use Illuminate\Support\Facades\Validator;

final readonly class TidePaymentReceived
{
    public function __construct(
        public string $eventId,
        public string $transactionId,
        public string $reference,
        public int $amountMinor,
        public string $currency,
        public string $accountId,
        public string $direction,
        public string $payloadHash,
    ) {}

    public static function fromPayload(array $payload, string $rawBody): self
    {
        $data = Validator::make($payload, [
            'id' => ['required', 'string', 'max:191'],
            'event_type' => ['required', 'in:payment.received'],
            'data.transaction_id' => ['required', 'string', 'max:191'],
            'data.reference' => ['required', 'string', 'max:191'],
            'data.amount' => ['required', 'string', 'regex:/\A\d{1,12}\.\d{2}\z/'],
            'data.currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
            'data.account_id' => ['required', 'string', 'max:191'],
            'data.direction' => ['required', 'string', 'max:32'],
        ])->validate();
        [$whole, $fraction] = explode('.', $data['data']['amount'], 2);

        return new self(
            $data['id'],
            $data['data']['transaction_id'],
            $data['data']['reference'],
            ((int) $whole * 100) + (int) $fraction,
            strtoupper($data['data']['currency']),
            $data['data']['account_id'],
            strtolower($data['data']['direction']),
            hash('sha256', $rawBody),
        );
    }

    public function reconciliationData(): array
    {
        return [
            'transaction_id' => $this->transactionId,
            'reference' => $this->reference,
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'account_id' => $this->accountId,
            'direction' => $this->direction,
        ];
    }
}

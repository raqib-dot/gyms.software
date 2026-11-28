<?php

namespace App\Http\Controllers\Webhooks;

use App\Data\TidePaymentReceived;
use App\Exceptions\TideWebhookConflict;
use App\Http\Controllers\Controller;
use App\Services\TideService;
use App\Services\TideWebhookProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

class TideWebhookController extends Controller
{
    public function __construct(
        private readonly TideService $tide,
        private readonly TideWebhookProcessor $processor,
    ) {}

    public function handle(Request $request): Response
    {
        $rawBody = $request->getContent();
        if (! $this->tide->verifyWebhookSignature($rawBody, $request->header('X-Tide-Signature'))) {
            Log::warning('Tide webhook signature verification failed');

            return response('Invalid signature', 401);
        }

        try {
            $payload = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                throw new JsonException('Webhook payload must be an object.');
            }

            $this->processor->process(TidePaymentReceived::fromPayload($payload, $rawBody));

            return response('OK', 200);
        } catch (TideWebhookConflict $exception) {
            Log::warning('Tide webhook event ID conflict');

            return response('Event conflict', 409);
        } catch (ValidationException|JsonException $exception) {
            Log::notice('Tide webhook payload rejected', ['exception' => $exception::class]);

            return response('Invalid payload', 422);
        } catch (Throwable $exception) {
            Log::error('Tide webhook processing failed', ['exception' => $exception::class]);

            return response('Retry later', 503);
        }
    }
}

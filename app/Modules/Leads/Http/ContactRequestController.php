<?php

declare(strict_types=1);

namespace App\Modules\Leads\Http;

use App\Modules\Leads\Actions\ReceiveContactRequest;
use App\Modules\Leads\Data\ContactRequest;
use App\Support\WebhookSignature;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /webhooks/leads: the server of a site hands over what its contact
 * form received. The answer never says anything about the lead.
 */
final class ContactRequestController
{
    public function __invoke(Request $request, ReceiveContactRequest $receive, Config $config): JsonResponse
    {
        $secret = $config->get('leads.webhook_secret');
        if (! WebhookSignature::verify($request->getContent(), $request->header('X-Signature-256'), is_string($secret) ? $secret : null)) {
            return new JsonResponse(['outcome' => 'rejected'], 401);
        }

        $body = json_decode($request->getContent(), true);

        try {
            return new JsonResponse(['outcome' => $receive->receive(ContactRequest::fromArray(is_array($body) ? $body : []))]);
        } catch (ValidationException $exception) {
            return new JsonResponse(['outcome' => 'invalid', 'errors' => $exception->errors()], 422);
        }
    }
}

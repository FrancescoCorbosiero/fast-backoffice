<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Http;

use App\Modules\Audit\Enums\AuditChannel;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whatever this request writes to the audit trail says it came through Claude.
 */
final readonly class MarkAssistantChannel
{
    public function __construct(private Context $context) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->context->add(AuditChannel::CONTEXT_KEY, AuditChannel::Assistant->value);

        return $next($request);
    }
}

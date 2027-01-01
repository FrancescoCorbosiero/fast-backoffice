<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Queries\Websites;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class WebsitesStatusTool extends Tool
{
    protected string $name = 'websites_status';

    protected string $title = 'Siti online e offline';

    protected string $description = 'I siti attivi e se rispondono, con prima quelli offline. Il gestionale li controlla ogni pochi minuti: last_checked_at dice quando l\'ultima volta. down: non risponde da almeno due controlli di fila. failing: l\'ultimo controllo è fallito, forse è passeggero. not_checked: il controllo è spento o non è ancora avvenuto.';

    public function __construct(private readonly Websites $websites) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): ResponseFactory
    {
        $order = ['down' => 0, 'failing' => 1, 'not_checked' => 2, 'up' => 3];
        $sites = array_map(fn (WebsiteData $website): array => [
            'id' => $website->id,
            'contact_id' => $website->contactId,
            'name' => $website->name,
            'address' => $website->url,
            'state' => self::state($website),
            'down_since' => self::time($website->isMonitored() ? $website->downSince : null),
            'last_checked_at' => self::time($website->lastCheckedAt),
            'last_status_code' => $website->lastStatusCode,
            'url' => Present::link($website->reference()),
        ], $this->websites->active());
        usort($sites, fn (array $a, array $b): int => [$order[$a['state']], $a['name']] <=> [$order[$b['state']], $b['name']]);

        return Response::structured([
            'down' => count(array_filter($sites, fn (array $site): bool => $site['state'] === 'down')),
            'websites' => $sites,
        ]);
    }

    /**
     * @return 'down'|'failing'|'not_checked'|'up'
     */
    private static function state(WebsiteData $website): string
    {
        return match (true) {
            ! $website->isMonitored(), $website->lastCheckedAt === null => 'not_checked',
            $website->downSince !== null => 'down',
            $website->isUp !== true => 'failing',
            default => 'up',
        };
    }

    private static function time(?CarbonImmutable $time): ?string
    {
        return $time?->format('Y-m-d H:i');
    }
}

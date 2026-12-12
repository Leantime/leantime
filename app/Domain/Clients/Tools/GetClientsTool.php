<?php

namespace Leantime\Domain\Clients\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Clients\Services\Clients;

/**
 * Lists the clients, so an assistant can find the ID of the client a project is for.
 * Wraps Clients::getAll(), which needs clients.view.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetClientsTool extends Tool
{
    public function __construct(
        private Clients $clientService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function name(): string
    {
        return 'getClients';
    }

    public function title(): string
    {
        return 'Get Clients';
    }

    public function description(): string
    {
        return 'Lists the clients (id, name, website, number of projects). Use it to find the ID of the client a project is for, for example before addProject.'
            .' Listing clients needs permission to view clients (administrators by default). If it is refused, ask the person which client it is, or leave the client out.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $clients = $this->clientService->getAll();

        if ($clients === []) {
            return Response::text('There are no clients yet.');
        }

        // One labelled record per client (as getAllProjects does), so the id is clearly the id.
        $response = "## Clients\n";
        foreach ($clients as $client) {
            $response .= Str::toMarkdown([
                'id' => (int) $client['id'],
                'name' => Str::sanitizeForLLM((string) ($client['name'] ?? '')),
                'website' => Str::sanitizeForLLM((string) ($client['internet'] ?? '')),
                'projects' => (int) ($client['numberOfProjects'] ?? 0),
            ])."\n\n";
        }

        return Response::text($response);
    }
}

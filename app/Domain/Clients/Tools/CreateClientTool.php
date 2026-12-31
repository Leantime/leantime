<?php

namespace Leantime\Domain\Clients\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Clients\Services\Clients;

/**
 * Adds a client. Wraps Clients::createClient().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateClientTool extends Tool
{
    /** Optional fields, and the column each is stored in. */
    private const FIELDS = ['email' => 'email', 'phone' => 'phone', 'website' => 'internet'];

    public function __construct(
        private readonly Clients $clientsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('The client\'s name, e.g. "Harbor Coffee".')
                ->required(),
            'email' => $schema->string()
                ->description('The client\'s email address.'),
            'phone' => $schema->string()
                ->description('The client\'s phone number.'),
            'website' => $schema->string()
                ->description('The client\'s website.'),
        ];
    }

    public function name(): string
    {
        return 'createClient';
    }

    public function title(): string
    {
        return 'Create Client';
    }

    public function description(): string
    {
        return 'Adds a client: a company or person that projects are for. Client names are unique, ignoring case. Needs permission to create clients (administrators by default).';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $name = $request->get('name');
        if (! is_string($name) || trim($name) === '') {
            return Response::error('Give name: the client\'s name.');
        }

        $values = ['name' => $name];
        foreach (self::FIELDS as $argument => $column) {
            $value = $request->get($argument);
            if ($value === null) {
                continue;
            }
            if (! is_string($value)) {
                return Response::error("{$argument} must be text.");
            }
            $values[$column] = trim($value);
        }

        try {
            $id = $this->clientsService->createClient($values);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $id > 0
            ? Response::text("Created client #{$id}.")
            : Response::error('The client could not be saved.');
    }
}

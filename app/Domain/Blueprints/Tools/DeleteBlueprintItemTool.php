<?php

namespace Leantime\Domain\Blueprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Blueprints\Services\Blueprints;

/**
 * Deletes one Blueprints item for good, after a confirm. Wraps Blueprints::deleteBlueprintItem().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteBlueprintItemTool extends Tool
{
    public function __construct(
        private readonly Blueprints $blueprints,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('Item ID.')
                ->required(),
            // Optional in the schema, so a call without it reaches handle() and gets the "ask first" answer.
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this item. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteBlueprintItem';
    }

    public function title(): string
    {
        return 'Delete Blueprint Item';
    }

    public function description(): string
    {
        return 'Deletes one item from a Blueprints board for good; it can\'t be undone. Nothing is deleted without confirm: true. '
            .'Whole boards can\'t be deleted this way; that is done by a person in Leantime itself.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call again with confirm: true.');
        }

        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT);
        if (! is_int($id) || $id <= 0) {
            return Response::error('id must be an item ID.');
        }

        try {
            $text = $this->blueprints->deleteBlueprintItem($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(Str::sanitizeForLLM($e->getClientMessage(), true));
        }

        $text = trim(Str::sanitizeForLLM($text, true));

        return Response::text('Deleted item '.$id.($text === '' ? '' : ' ('.$text.')').'.');
    }
}

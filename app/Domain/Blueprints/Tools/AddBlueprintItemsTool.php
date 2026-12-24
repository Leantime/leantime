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
 * Adds items to a Blueprints board. Wraps Blueprints::addBlueprintItems().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddBlueprintItemsTool extends Tool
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
                ->description('Board ID.')
                ->required(),
            'items' => $schema->array()->items($schema->object())
                ->description('Items to add, up to '.Blueprints::MAX_ITEMS_PER_CALL.'. Each has box (a box key of the board\'s type) and description (the item\'s title, one line). '
                    .'Optional: status and relates (keys of the type; the type\'s first one when left out) and the type\'s text fields by key, which hold longer text as plain text or HTML.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'addBlueprintItems';
    }

    public function title(): string
    {
        return 'Add Blueprint Items';
    }

    public function description(): string
    {
        return 'Adds items to a Blueprints board, all or none: when one item doesn\'t fit the board\'s type, nothing is added and the error names the item and the valid keys. '
            .'Box, status, relates and text field keys are the ones the board\'s type lists. The signed-in person is the author.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT);
        if (! is_int($id) || $id <= 0) {
            return Response::error('id must be a board ID.');
        }

        $items = $request->get('items');
        if (! is_array($items)) {
            return Response::error('items must be a list of items.');
        }

        try {
            $ids = $this->blueprints->addBlueprintItems($id, $items);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(Str::sanitizeForLLM($e->getClientMessage(), true));
        }

        return Response::text('Added '.count($ids).' '.(count($ids) === 1 ? 'item' : 'items').' to board '.$id.': '.implode(', ', $ids).'.');
    }
}

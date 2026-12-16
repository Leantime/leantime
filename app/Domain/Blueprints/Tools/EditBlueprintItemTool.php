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
 * Changes one Blueprints item. Wraps Blueprints::editBlueprintItem().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class EditBlueprintItemTool extends Tool
{
    public function __construct(
        private Blueprints $blueprints,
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
            'changes' => $schema->object()
                ->description('What to change: description (the item\'s title, one line), box (moves the item), status, relates, or a text field of the board\'s type, by key. Text fields hold longer text as plain text or HTML.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'editBlueprintItem';
    }

    public function title(): string
    {
        return 'Edit Blueprint Item';
    }

    public function description(): string
    {
        return 'Changes one item on a Blueprints board. Only the fields sent change; a text field sent empty is cleared, and a field sent as null stays as it is. '
            .'Keys are the ones the board\'s type lists.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT);
        if (! is_int($id) || $id <= 0) {
            return Response::error('id must be an item ID.');
        }

        $changes = $request->get('changes');
        if (! is_array($changes) || array_is_list($changes)) {
            return Response::error('changes must be an object of fields to change.');
        }

        try {
            $saved = $this->blueprints->editBlueprintItem($id, $changes);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(Str::sanitizeForLLM($e->getClientMessage(), true));
        }

        $changed = array_keys(array_filter($changes, static fn ($value): bool => $value !== null));

        return $saved
            ? Response::text('Changed item '.$id.': '.implode(', ', $changed).'.')
            : Response::error('The item could not be changed.');
    }
}

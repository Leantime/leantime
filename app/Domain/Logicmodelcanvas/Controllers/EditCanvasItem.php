<?php

/**
 * Controller / Edit Canvas Item
 */

namespace Leantime\Domain\Logicmodelcanvas\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Blueprints\Permissions\BlueprintsPermissions;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;

class EditCanvasItem extends \Leantime\Domain\Canvas\Controllers\EditCanvasItem
{
    protected const CANVAS_NAME = 'logicmodel';

    /** The number columns are DECIMAL(10,2). */
    private const LARGEST_NUMBER = 99999999.99;

    private const NUMBER_FIELDS = ['currentValue', 'endValue'];

    /**
     * Persist the Stage (box), Priority (impact), Target (endValue), Current (currentValue)
     * and the two authored texts on save.
     *
     * The shared Canvas save path (parent::post → service::updateCanvasItem) doesn't
     * forward them, so without this the window would show fields that never save.
     * Existing items are patched after the base save; new items get the same values on
     * insert, see extraItemValues().
     *
     * The base post() already EDIT-authorizes the item against its real project; the extra
     * patch is routed through the same project-authorized service method for consistency.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(BlueprintsPermissions::EDIT, entityScoped: true)]
    public function post($params)
    {
        $response = parent::post($params);

        if (! isset($params['changeItem']) || empty($params['description'])) {
            return $response;
        }

        if ($this->hasRefusedNumber($params)) {
            $this->tpl->setNotification($this->language->__('logicmodel.notification.number_not_saved'), 'error');
        }

        if (! empty($params['itemId'])) {
            $patch = $this->extraItemValues($params);
            if (! empty($params['box'])) {
                $patch['box'] = $params['box'];
            }

            if ($patch !== []) {
                app()->make(BlueprintsService::class)
                    ->patchCanvasItem((int) $params['itemId'], $patch, static::CANVAS_NAME.'canvas');
            }
        }

        return $response;
    }

    /**
     * The Logic Model's own fields as the window sent them. A field that wasn't sent is left out,
     * so a save without it keeps the stored value.
     *
     * @param  array<string, mixed>  $params  Request parameters
     * @return array<string, mixed>
     */
    protected function extraItemValues(array $params): array
    {
        // A new item has no stored value to keep: a number that is missing or refused is empty, not 0.
        $values = empty($params['itemId']) ? array_fill_keys(self::NUMBER_FIELDS, null) : [];

        if (array_key_exists('impact', $params)) {
            $values['impact'] = $params['impact'];
        }

        // The window shows these numbers on some boards only.
        foreach (self::NUMBER_FIELDS as $field) {
            if (! array_key_exists($field, $params)) {
                continue;
            }
            if ($this->isBlank($params[$field])) {
                $values[$field] = null;
            } elseif ($this->canStoreNumber($params[$field])) {
                $values[$field] = $params[$field];
            }
        }

        // Authored-meaning fields. Both are stage-gated in the UI
        // (Impact only shows starting_picture; Outputs/Outcomes only
        // show why_this_matters) — the hidden inputs preserve any
        // pre-existing value so a stage change doesn't silently
        // erase authored text.
        foreach (['why_this_matters', 'starting_picture'] as $field) {
            if (array_key_exists($field, $params)) {
                $values[$field] = (string) $params[$field];
            }
        }

        return $values;
    }

    /**
     * Whether Target or Current holds something the database would store as another number
     * without saying so.
     *
     * @param  array<string, mixed>  $params  Request parameters
     */
    private function hasRefusedNumber(array $params): bool
    {
        foreach (self::NUMBER_FIELDS as $field) {
            if (! $this->isBlank($params[$field] ?? null) && ! $this->canStoreNumber($params[$field])) {
                return true;
            }
        }

        return false;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function canStoreNumber(mixed $value): bool
    {
        return is_numeric($value) && abs(round((float) $value, 2)) <= self::LARGEST_NUMBER;
    }
}

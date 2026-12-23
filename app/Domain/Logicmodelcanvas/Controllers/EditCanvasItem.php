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

    /**
     * Persist the Stage (box), Priority (impact), Target (endValue) and Current
     * (currentValue) on save.
     *
     * The shared Canvas save path (parent::post → service::updateCanvasItem) doesn't
     * forward them, so without this the window would show fields that never save.
     * Patch them after the base save for existing items; new items already receive
     * their box on insert via the create path.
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

        $isExistingItemSave = isset($params['changeItem'])
            && ! empty($params['itemId'])
            && ! empty($params['description']);

        if ($isExistingItemSave) {
            $patch = [];

            if (! empty($params['box'])) {
                $patch['box'] = $params['box'];
            }

            if (array_key_exists('impact', $params)) {
                $patch['impact'] = $params['impact'];
            }

            // The window shows these numbers on some boards only: a save without them keeps them.
            foreach (['currentValue', 'endValue'] as $field) {
                if (! array_key_exists($field, $params)) {
                    continue;
                }
                if ($params[$field] === null || $params[$field] === '') {
                    $patch[$field] = null;
                } elseif (is_numeric($params[$field])) {
                    // Anything else (a number field sends none) would be stored as a wrong number.
                    $patch[$field] = $params[$field];
                }
            }

            // Authored-meaning fields. Both are stage-gated in the UI
            // (Impact only shows starting_picture; Outputs/Outcomes only
            // show why_this_matters) — the hidden inputs preserve any
            // pre-existing value so a stage change doesn't silently
            // erase authored text.
            if (array_key_exists('why_this_matters', $params)) {
                $patch['why_this_matters'] = (string) $params['why_this_matters'];
            }
            if (array_key_exists('starting_picture', $params)) {
                $patch['starting_picture'] = (string) $params['starting_picture'];
            }

            if ($patch !== []) {
                app()->make(BlueprintsService::class)
                    ->patchCanvasItem((int) $params['itemId'], $patch, static::CANVAS_NAME.'canvas');
            }
        }

        return $response;
    }
}

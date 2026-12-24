<?php

namespace Leantime\Domain\Reports\Composers;

use Leantime\Core\UI\Composer;
use Leantime\Domain\Reports\Services\LogicModelEvidence;

/**
 * Reads the milestones linked to the Logic Model for the stakeholder report. The caller works out
 * its verdict from goals only, so the milestones are added to it here, unless someone set the
 * verdict by hand.
 */
class StakeholderDeck extends Composer
{
    public static array $views = [
        'reports::partials.stakeholder.deck',
    ];

    private LogicModelEvidence $evidence;

    public function init(LogicModelEvidence $evidence): void
    {
        $this->evidence = $evidence;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $logicModel = $this->data->get('logicModel');
        if (! is_array($logicModel)) {
            return ['lmEvidence' => null];
        }

        $lmEvidence = $this->evidence->forLogicModel($logicModel);
        $counted = $this->data->get('verdictOverride') === null
            ? $this->evidence->verdictWithMilestones((string) $this->data->get('verdict'), $logicModel, $lmEvidence)
            : null;
        if ($counted === null) {
            return ['lmEvidence' => $lmEvidence];
        }

        return [
            'lmEvidence' => $lmEvidence,
            'verdict' => $counted['verdict'],
            'verdictLabel' => __('stakeholder.verdict.'.$counted['verdict']),
            'verdictSource' => $counted['onTrack'] === 0 && $counted['verdict'] === 'inprogress'
                ? sprintf(__('stakeholder.verdict.in_flight'), $counted['total'])
                : sprintf(__('stakeholder.verdict.from_metrics'), $counted['onTrack'], $counted['total']),
        ];
    }
}

<?php

// Paste into the business process action "PHP-код" without the opening PHP tag.
$entityTypeId = 0; // Set your smart process entityTypeId.
$itemId = null; // Set a numeric ID here to use a specific card. Null uses the workflow card.
$targetField = 'UF_CRM_123456789';
$targetStages = ['TARGET_STAGE_CODE_1', 'TARGET_STAGE_CODE_2'];
$preview = true;

$this->WriteToTrackingService(
    'Target date PHP reached. Document ' . json_encode($this->GetDocumentId()),
    0,
    \CBPTrackingType::Report
);

$timelineBinding = null;
$logResult = function (string $message, int $trackingType = -1, string $technicalDetails = '') use (&$timelineBinding): void {
    $this->WriteToTrackingService(trim($message . ' ' . $technicalDetails), 0, $trackingType);
    if ($timelineBinding === null) {
        return;
    }

    try {
        $commentId = \Bitrix\Crm\Timeline\CommentEntry::create([
            'TEXT' => $message,
            'AUTHOR_ID' => (int) \Bitrix\Main\Engine\CurrentUser::get()->getId(),
            'BINDINGS' => [$timelineBinding],
        ]);
        if (!$commentId) {
            throw new \RuntimeException('Bitrix did not create the timeline comment.');
        }

        \Bitrix\Crm\Timeline\CommentController::getInstance()->onCreate(
            $commentId,
            ['COMMENT' => $message] + $timelineBinding
        );
    } catch (\Throwable $error) {
        $this->WriteToTrackingService('Timeline comment error. ' . $error->getMessage(), 0, \CBPTrackingType::Error);
    }
};

try {
    \Bitrix\Main\Loader::includeModule('crm');
    [$workflowTypeId, $workflowItemId] = \CCrmBizProcHelper::resolveEntityId($this->GetDocumentId());
    if ($workflowTypeId > 0 && $workflowItemId > 0) {
        $timelineBinding = ['ENTITY_TYPE_ID' => $workflowTypeId, 'ENTITY_ID' => $workflowItemId];
    }

    if ($preview) {
        $logResult("Target date started. Workflow card #{$workflowItemId}, entityTypeId {$workflowTypeId}.");
    }

    if ($itemId === null && (int) $workflowTypeId !== (int) $entityTypeId) {
        $logResult(
            "Target date skipped. Workflow card #{$workflowItemId} has entityTypeId {$workflowTypeId}. "
            . "The configured entityTypeId is {$entityTypeId}. Set the target smart-process card ID explicitly.",
            \CBPTrackingType::Error
        );
        return;
    }
    $itemId = $itemId ?? $workflowItemId;
    $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
    $item = $factory ? $factory->getItem($itemId) : null;
    if (!$item) {
        $logResult("Target date failed. Card {$itemId} was not found for entityTypeId {$entityTypeId}.", \CBPTrackingType::Error);
        return;
    }

    $timelineBinding = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $itemId];
    if ($item->get($targetField)) {
        $logResult("Target date #{$itemId} skipped. {$targetField} is already filled.");
        return;
    }

    $entry = \Bitrix\Crm\History\Entity\EntityStageHistoryTable::getList([
        'select' => ['STAGE_ID', 'CREATED_TIME'],
        'filter' => [
            '=OWNER_TYPE_ID' => $entityTypeId,
            '=OWNER_ID' => $itemId,
            '@STAGE_ID' => $targetStages,
            '@TYPE_ID' => [1, 2, 3, 5], // Creation, stage change, finalization, and pipeline change.
        ],
        'order' => ['CREATED_TIME' => 'ASC', 'ID' => 'ASC'],
        'limit' => 1,
    ])->fetch();

    if (!$entry) {
        $codes = implode(', ', $targetStages);
        $logResult("Target date #{$itemId} skipped. No entry for {$codes} in stage history of entityTypeId {$entityTypeId}.");
        return;
    }

    $date = $entry['CREATED_TIME'];
    $stage = $entry['STAGE_ID'];
    $dateText = $date->format('Y-m-d H:i:s');
    if ($preview) {
        $logResult("Target date #{$itemId} preview. {$stage} at {$dateText}.");
        return;
    }

    $item = $factory->getItem($itemId);
    if ($item->get($targetField)) {
        $logResult("Target date #{$itemId} skipped. {$targetField} was filled during the lookup.");
        return;
    }

    $expectedTimestamp = $date->getTimestamp();
    $item->set($targetField, $date);
    $result = $factory->getUpdateOperation($item)
        ->disableAutomation()
        ->disableBizProc()
        ->launch();
    if (!$result->isSuccess()) {
        $reason = implode('. ', $result->getErrorMessages());
        $logResult("Target date #{$itemId} failed. {$reason}", \CBPTrackingType::Error);
        return;
    }

    $storedItem = $factory->getItem($itemId);
    $storedDate = $storedItem ? $storedItem->get($targetField) : null;
    if (!$storedDate instanceof \Bitrix\Main\Type\DateTime || $storedDate->getTimestamp() !== $expectedTimestamp) {
        $logResult(
            "Target date #{$itemId} failed. CRM reported success, but {$targetField} did not contain {$dateText} on reread.",
            \CBPTrackingType::Error
        );
        return;
    }

    $logResult("Target date #{$itemId} saved to {$targetField}. {$stage} at {$dateText}.");
} catch (\Throwable $error) {
    $logResult(
        "Target date #{$itemId} failed. Technical details are in the workflow journal.",
        \CBPTrackingType::Error,
        $error->getMessage()
    );
}

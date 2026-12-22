<?php

// Paste into the business process action "PHP-код" without the opening PHP tag.
$entityTypeId = 0; // Set your smart process entityTypeId.
$itemId = null; // Set a numeric ID here to use a specific card. Null uses the workflow card.
$targetField = 'UF_CRM_123456789';
$targetStages = ['TARGET_STAGE_CODE_1', 'TARGET_STAGE_CODE_2'];
$preview = true;
$errorBinding = null;

try {
    \Bitrix\Main\Loader::includeModule('crm');
    [$workflowTypeId, $workflowItemId] = \CCrmBizProcHelper::resolveEntityId($this->GetDocumentId());

    if ($workflowTypeId > 0 && $workflowItemId > 0) {
        $errorBinding = ['ENTITY_TYPE_ID' => $workflowTypeId, 'ENTITY_ID' => $workflowItemId];
    }

    if ($itemId === null && (int) $workflowTypeId !== (int) $entityTypeId) {
        throw new \DomainException(
            "Workflow card #{$workflowItemId} has entityTypeId {$workflowTypeId}. "
            . "Set the target card ID for entityTypeId {$entityTypeId}."
        );
    }

    $itemId = $itemId ?? $workflowItemId;
    $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
    $item = $factory ? $factory->getItem($itemId) : null;
    if (!$item) {
        throw new \DomainException("Card #{$itemId} was not found for entityTypeId {$entityTypeId}.");
    }

    $errorBinding = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $itemId];
    if ($item->get($targetField)) {
        $this->WriteToTrackingService("Target date #{$itemId} skipped. {$targetField} is already filled.");
        return;
    }

    $entry = null;
    if (class_exists(\Bitrix\Crm\History\Entity\EntityStageHistoryTable::class)) {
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
    }

    $timelineFilter = [
        '=TYPE_ID' => \Bitrix\Crm\Timeline\TimelineType::MODIFICATION,
        '=ASSOCIATED_ENTITY_TYPE_ID' => $entityTypeId,
        '=ASSOCIATED_ENTITY_ID' => $itemId,
    ];
    if ($entry) {
        $timelineFilter['<CREATED'] = $entry['CREATED_TIME'];
    }
    $timeline = \Bitrix\Crm\Timeline\Entity\TimelineTable::getList([
        'select' => ['CREATED', 'SETTINGS'],
        'filter' => $timelineFilter,
        'order' => ['CREATED' => 'ASC', 'ID' => 'ASC'],
    ]);

    while ($event = $timeline->fetch()) {
        $settings = $event['SETTINGS'];
        $stage = [
            'STAGE_ID' => $settings['FINISH'] ?? null,
            'CATEGORY_ID' => $settings['FINISH_STAGE_ID'] ?? null,
        ][$settings['FIELD'] ?? ''] ?? null;
        if (in_array($stage, $targetStages, true)) {
            $entry = ['STAGE_ID' => $stage, 'CREATED_TIME' => $event['CREATED']];
            break;
        }
    }

    if (!$entry) {
        $this->WriteToTrackingService("Target date #{$itemId} skipped. No recorded entry into a target stage.");
        return;
    }

    $stage = $entry['STAGE_ID'];
    $date = $entry['CREATED_TIME'];
    $dateText = $date->format('Y-m-d H:i:s');
    if ($preview) {
        $this->WriteToTrackingService("Target date #{$itemId} preview. {$stage} at {$dateText}.");
        return;
    }

    $item = $factory->getItem($itemId);
    if ($item->get($targetField)) {
        $this->WriteToTrackingService("Target date #{$itemId} skipped. {$targetField} was filled during the lookup.");
        return;
    }

    $expectedTimestamp = $date->getTimestamp();
    $item->set($targetField, $date);
    $result = $factory->getUpdateOperation($item)
        ->disableAutomation()
        ->disableBizProc()
        ->launch();
    if (!$result->isSuccess()) {
        throw new \DomainException(implode('. ', $result->getErrorMessages()));
    }

    $storedItem = $factory->getItem($itemId);
    $storedDate = $storedItem ? $storedItem->get($targetField) : null;
    if (!$storedDate instanceof \Bitrix\Main\Type\DateTime || $storedDate->getTimestamp() !== $expectedTimestamp) {
        throw new \DomainException("CRM reported success, but {$targetField} did not contain {$dateText} on reread.");
    }

    $this->WriteToTrackingService("Target date #{$itemId} saved to {$targetField}. {$stage} at {$dateText}.");
} catch (\Throwable $error) {
    $this->WriteToTrackingService(
        "Target date #{$itemId} failed. " . $error->getMessage(),
        0,
        \CBPTrackingType::Error
    );

    if ($errorBinding === null) {
        return;
    }

    $reason = $error instanceof \DomainException || $error instanceof \Bitrix\Main\ArgumentException
        ? $error->getMessage()
        : get_class($error) . '. See the workflow journal for details.';
    $message = 'Target date failed. ' . $reason;

    try {
        $commentId = \Bitrix\Crm\Timeline\CommentEntry::create([
            'TEXT' => $message,
            'AUTHOR_ID' => (int) \Bitrix\Main\Engine\CurrentUser::get()->getId(),
            'BINDINGS' => [$errorBinding],
        ]);
        if ($commentId <= 0) {
            throw new \RuntimeException('Bitrix did not create the timeline comment.');
        }

        \Bitrix\Crm\Timeline\CommentController::getInstance()->onCreate(
            $commentId,
            ['COMMENT' => $message] + $errorBinding
        );
    } catch (\Throwable $timelineError) {
        $this->WriteToTrackingService(
            'Could not report the error in the timeline. ' . $timelineError->getMessage(),
            0,
            \CBPTrackingType::Error
        );
    }
}

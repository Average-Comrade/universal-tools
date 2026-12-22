<?php

// Paste into the business process action "PHP-код" without the opening PHP tag.
$entityTypeId = 0; // Set your smart process entityTypeId.
$itemId = null; // Set a numeric ID here to use a specific card. Null uses the workflow card.
$targetField = 'UF_CRM_123456789';
$targetStages = ['TARGET_STAGE_CODE_1', 'TARGET_STAGE_CODE_2'];
$preview = true;

$logResult = function (string $message, int $trackingType = -1): void {
    $this->WriteToTrackingService($message, 0, $trackingType);
    $response = \Bitrix\Main\Context::getCurrent()?->getResponse();
    if (!$response instanceof \Bitrix\Main\HttpResponse) {
        return;
    }

    // Expose the result to DevTools for AJAX requests.
    $response->getHeaders()->add('Server-Timing', 'bitrix-target-date;desc="' . rawurlencode($message) . '"');
    $json = \Bitrix\Main\Web\Json::encode($message, JSON_HEX_TAG);
    \Bitrix\Main\Page\Asset::getInstance()->addString("<script>console.log({$json});</script>");
};

try {
    \Bitrix\Main\Loader::includeModule('crm');
    $itemId ??= \CCrmBizProcHelper::resolveEntityId($this->GetDocumentId())[1];
    $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
    $item = $factory?->getItem($itemId);
    if (!$item) {
        throw new \RuntimeException("Card {$itemId} was not found for entityTypeId {$entityTypeId}.");
    }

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
        throw new \RuntimeException(implode('. ', $result->getErrorMessages()));
    }

    $storedDate = $factory->getItem($itemId)?->get($targetField);
    if (!$storedDate instanceof \Bitrix\Main\Type\DateTime || $storedDate->getTimestamp() !== $expectedTimestamp) {
        throw new \RuntimeException("CRM reported success, but {$targetField} did not contain {$dateText} on reread.");
    }

    $logResult("Target date #{$itemId} saved to {$targetField}. {$stage} at {$dateText}.");
} catch (\Throwable $error) {
    $logResult("Target date #{$itemId} failed. " . $error->getMessage(), \CBPTrackingType::Error);
}

<?php

// Paste into the business process action "PHP-код" without the opening PHP tag.
$entityTypeId = 0; // Set your smart process entityTypeId.
$itemId = (int) '{=Document:ID}';
$targetField = 'UF_CRM_123456789';
$targetStages = ['TARGET_STAGE_CODE_1', 'TARGET_STAGE_CODE_2'];
$preview = true;

$logPreview = function (string $message): void {
    $this->WriteToTrackingService($message);
    $response = \Bitrix\Main\Context::getCurrent()?->getResponse();
    if (!$response instanceof \Bitrix\Main\HttpResponse) {
        return;
    }

    // The browser can read the preview from an AJAX response without changing its JSON body.
    $response->getHeaders()->add('Server-Timing', 'bitrix-target-date;desc="' . rawurlencode($message) . '"');
    $json = \Bitrix\Main\Web\Json::encode($message, JSON_HEX_TAG);
    \Bitrix\Main\Page\Asset::getInstance()->addString("<script>console.log({$json});</script>");
};

try {
    \Bitrix\Main\Loader::includeModule('crm');
    $factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
    $item = $factory->getItem($itemId);
    if ($item->get($targetField)) {
        if ($preview) {
            $logPreview("Target date #{$itemId} skipped. Field already filled.");
        }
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
        $message = "Target date #{$itemId} skipped. No target stage in history.";
        if ($preview) {
            $logPreview($message);
        } else {
            $this->WriteToTrackingService($message);
        }
        return;
    }

    $date = $entry['CREATED_TIME'];
    $stage = $entry['STAGE_ID'];
    $dateText = $date->format('Y-m-d H:i:s');
    if ($preview) {
        $logPreview("Target date #{$itemId} preview. {$stage} at {$dateText}.");
        return;
    }

    $item = $factory->getItem($itemId);
    if ($item->get($targetField)) {
        return;
    }

    $item->set($targetField, $date);
    $result = $factory->getUpdateOperation($item)
        ->disableAutomation()
        ->disableBizProc()
        ->launch();
    if (!$result->isSuccess()) {
        throw new \RuntimeException(implode('. ', $result->getErrorMessages()));
    }

    $this->WriteToTrackingService("Target date #{$itemId} saved. {$stage} at {$dateText}.");
} catch (\Throwable $error) {
    $this->WriteToTrackingService('Target date failed. ' . $error->getMessage(), 0, \CBPTrackingType::Error);
}

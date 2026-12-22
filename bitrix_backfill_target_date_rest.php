<?php

// Paste into the business process action "PHP-код" without the opening PHP tag.
$entityTypeId = 0; // Set your smart process entityTypeId.
$itemId = (int) '{=Document:ID}';
$targetField = 'UF_CRM_123456789';
$targetStages = ['TARGET_STAGE_CODE_1', 'TARGET_STAGE_CODE_2'];
$preview = true;
$webhook = rtrim((string) getenv('BITRIX24_TARGET_DATE_WEBHOOK'), '/');

try {
    $rest = static function (string $method, array $params) use ($webhook): array {
        $request = curl_init($webhook . '/' . $method . '.json');
        curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($request);
        $response = is_string($body) ? json_decode($body, true) : null;
        if (!isset($response['result'])) {
            $error = $response['error'] ?? 'HTTP ' . curl_getinfo($request, CURLINFO_HTTP_CODE);
            throw new \RuntimeException("{$method} failed ({$error}).");
        }
        return $response;
    };

    $itemParams = ['entityTypeId' => $entityTypeId, 'id' => $itemId, 'useOriginalUfNames' => 'Y'];
    $isEmpty = static function () use ($rest, $itemParams, $targetField): bool {
        $item = $rest('crm.item.get', $itemParams)['result']['item'];
        return empty($item[$targetField]);
    };

    if (!$isEmpty()) {
        return;
    }

    $historyParams = [
        'entityTypeId' => $entityTypeId,
        'order' => ['CREATED_TIME' => 'ASC', 'ID' => 'ASC'],
        'filter' => ['OWNER_ID' => $itemId],
        'select' => ['ID', 'TYPE_ID', 'STAGE_ID', 'CREATED_TIME'],
    ];
    $first = null;
    $start = 0;
    do {
        $page = $rest('crm.stagehistory.list', $historyParams + ['start' => $start]);
        $rows = $page['result']['items'] ?? $page['result'];
        foreach ($rows as $record) {
            if (in_array($record['STAGE_ID'], $targetStages, true)
                && in_array((int) ($record['TYPE_ID'] ?? 0), [1, 2, 3, 5], true)
            ) {
                $first = $record;
                break 2;
            }
        }
        $start = $page['next'] ?? null;
    } while ($start !== null);

    if ($first === null) {
        $this->WriteToTrackingService("Target date #{$itemId} skipped. No target stage in history.");
        return;
    }

    $stage = $first['STAGE_ID'];
    $date = $first['CREATED_TIME'];
    if ($preview) {
        $this->WriteToTrackingService("Target date #{$itemId} preview. {$stage} at {$date}.");
        return;
    }

    if (!$isEmpty()) {
        return;
    }
    $rest('crm.item.update', $itemParams + ['fields' => [$targetField => $date]]);
    $this->WriteToTrackingService("Target date #{$itemId} saved. {$stage} at {$date}.");
} catch (\Throwable $error) {
    $this->WriteToTrackingService('Target date failed. ' . $error->getMessage(), 0, \CBPTrackingType::Error);
}

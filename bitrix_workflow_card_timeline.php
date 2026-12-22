<?php

// Paste into the "PHP-код" workflow action without the opening PHP tag.
\Bitrix\Main\Loader::includeModule('crm');

[$entityTypeId, $itemId] = \CCrmBizProcHelper::resolveEntityId($this->GetDocumentId());
$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
$item = $factory ? $factory->getItem($itemId) : null;
if (!$item) {
    $this->WriteToTrackingService(
        "Card probe failed. Card #{$itemId} was not found for entityTypeId {$entityTypeId}.",
        0,
        \CBPTrackingType::Error
    );
    return;
}

$binding = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $itemId];
$title = $item->getTitle();
$message = "Workflow card #{$itemId}, entityTypeId {$entityTypeId}. {$title}";
$commentId = \Bitrix\Crm\Timeline\CommentEntry::create([
    'TEXT' => $message,
    'AUTHOR_ID' => (int) \Bitrix\Main\Engine\CurrentUser::get()->getId(),
    'BINDINGS' => [$binding],
]);

if ($commentId <= 0) {
    $this->WriteToTrackingService('Card probe failed. Bitrix did not create the timeline comment.', 0, \CBPTrackingType::Error);
    return;
}

\Bitrix\Crm\Timeline\CommentController::getInstance()->onCreate(
    $commentId,
    ['COMMENT' => $message] + $binding
);

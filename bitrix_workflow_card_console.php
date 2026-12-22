<?php

// Paste into the "PHP-код" workflow action without the opening PHP tag.
\Bitrix\Main\Loader::includeModule('crm');
\Bitrix\Main\Loader::includeModule('pull');

[$entityTypeId, $itemId] = \CCrmBizProcHelper::resolveEntityId($this->GetDocumentId());
$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
$item = $factory ? $factory->getItem($itemId) : null;
$userId = (int) \Bitrix\Main\Engine\CurrentUser::get()->getId();

\CPullStack::AddByUser($userId, [
    'module_id' => 'crm',
    'command' => 'targetDateWorkflowCard',
    'params' => [
        'entityTypeId' => $entityTypeId,
        'itemId' => $itemId,
        'title' => $item ? $item->getTitle() : null,
    ],
]);

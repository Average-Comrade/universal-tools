<?php

declare(strict_types=1);

namespace Local\Crm;

use Bitrix\Crm\History\Entity\DealStageHistoryTable;
use Bitrix\Crm\History\Entity\EntityStageHistoryTable;
use Bitrix\Crm\History\Entity\LeadStatusHistoryTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use CCrmOwnerType;
use InvalidArgumentException;
use RuntimeException;

final class TargetDateBackfill
{
    public static function run(
        array $documentId,
        string $field,
        array $targetStages,
        bool $preview = true,
        ?int $userId = null
    ): string {
        global $USER_FIELD_MANAGER;

        if (!Loader::includeModule('crm')) {
            throw new RuntimeException('The Bitrix CRM module is required.');
        }
        [$typeId, $itemId] = self::resolveDocument($documentId);
        $factory = Container::getInstance()->getFactory($typeId);
        if (!$factory) {
            throw new RuntimeException("No CRM factory found for entity type {$typeId}.");
        }
        $fieldInfo = $USER_FIELD_MANAGER->getUserFields($factory->getUserFieldEntityId())[$field] ?? [];
        if (($fieldInfo['USER_TYPE_ID'] ?? null) !== 'datetime' || ($fieldInfo['MULTIPLE'] ?? null) !== 'N') {
            throw new InvalidArgumentException("{$field} must be an existing single-value Date and Time field.");
        }
        if (!$targetStages) {
            throw new InvalidArgumentException('Configure at least one target stage code.');
        }
        foreach ($targetStages as $stage) {
            if (!is_string($stage) || trim($stage) === '') {
                throw new InvalidArgumentException('Target stage codes must be nonempty strings.');
            }
        }
        $targetStages = array_map('trim', $targetStages);
        if ($preview) {
            return self::backfill($factory, $itemId, $field, $targetStages, null);
        }
        if ($userId === null || $userId < 1) {
            throw new InvalidArgumentException('Set the CRM user ID for the update operation.');
        }

        $context = new Context();
        $context->setUserId($userId);
        $connection = Application::getConnection();
        $lockName = "crm_backfill_target_date_{$typeId}_{$itemId}";
        if (!$connection->lock($lockName, 5)) {
            throw new RuntimeException("Could not lock backfill for CRM item {$itemId}.");
        }
        try {
            return self::backfill($factory, $itemId, $field, $targetStages, $context);
        } finally {
            $connection->unlock($lockName);
        }
    }

    private static function resolveDocument(array $documentId): array
    {
        if (($documentId[0] ?? null) === 'crm') {
            $id = (string) ($documentId[2] ?? '');
            if (preg_match('/^LEAD_([1-9][0-9]*)$/D', $id, $match)) {
                return [CCrmOwnerType::Lead, (int) $match[1]];
            }
            if (preg_match('/^DEAL_([1-9][0-9]*)$/D', $id, $match)) {
                return [CCrmOwnerType::Deal, (int) $match[1]];
            }
            if (preg_match('/^DYNAMIC_([1-9][0-9]*)_([1-9][0-9]*)$/D', $id, $match)) {
                return [(int) $match[1], (int) $match[2]];
            }
        }

        throw new InvalidArgumentException('Expected a lead, deal, or smart process workflow document.');
    }

    private static function firstTargetEntry(int $typeId, int $itemId, array $targetStages): ?array
    {
        $stageField = $typeId === CCrmOwnerType::Lead ? 'STATUS_ID' : 'STAGE_ID';
        $timeline = TimelineTable::getList([
            'select' => ['CREATED', 'SETTINGS'],
            'filter' => [
                '=TYPE_ID' => TimelineType::MODIFICATION,
                '=ASSOCIATED_ENTITY_TYPE_ID' => $typeId,
                '=ASSOCIATED_ENTITY_ID' => $itemId,
            ],
            'order' => ['CREATED' => 'ASC', 'ID' => 'ASC'],
        ]);

        $first = null;
        while ($event = $timeline->fetch()) {
            $settings = $event['SETTINGS'];
            $stage = null;
            if (($settings['FIELD'] ?? null) === $stageField) {
                $stage = $settings['FINISH'] ?? null;
            } elseif (($settings['FIELD'] ?? null) === 'CATEGORY_ID') {
                $stage = $settings['FINISH_STAGE_ID'] ?? null;
            }
            if (in_array($stage, $targetStages, true) && $event['CREATED'] instanceof DateTime) {
                $first = ['date' => $event['CREATED'], 'stage' => $stage, 'source' => 'timeline'];
                break;
            }
        }

        // Stage history also records the initial stage when a card is created.
        // These entry types are creation, stage change, finalization, and category change.
        $filter = ['=OWNER_ID' => $itemId, '@' . $stageField => $targetStages, '@TYPE_ID' => [1, 2, 3, 5]];
        if ($typeId === CCrmOwnerType::Lead) {
            $historyTable = LeadStatusHistoryTable::class;
        } elseif ($typeId === CCrmOwnerType::Deal) {
            $historyTable = DealStageHistoryTable::class;
        } else {
            $historyTable = EntityStageHistoryTable::class;
            $filter['=OWNER_TYPE_ID'] = $typeId;
        }

        if (class_exists($historyTable)) {
            $event = $historyTable::getList([
                'select' => ['CREATED_TIME', $stageField],
                'filter' => $filter,
                'order' => ['CREATED_TIME' => 'ASC', 'ID' => 'ASC'],
                'limit' => 1,
            ])->fetch();
            if ($event && $event['CREATED_TIME'] instanceof DateTime
                && ($first === null || $event['CREATED_TIME']->getTimestamp() <= $first['date']->getTimestamp())
            ) {
                $first = ['date' => $event['CREATED_TIME'], 'stage' => $event[$stageField], 'source' => 'stage_history'];
            }
        }

        return $first;
    }

    private static function backfill(
        Factory $factory,
        int $itemId,
        string $field,
        array $targetStages,
        ?Context $context
    ): string {
        $item = $factory->getItem($itemId);
        if (!$item) {
            throw new RuntimeException("CRM item {$itemId} was not found.");
        }
        if (self::hasValue($item->get($field))) {
            return "SKIP {$itemId} field already filled";
        }

        $entry = self::firstTargetEntry($factory->getEntityTypeId(), $itemId, $targetStages);
        if ($entry === null) {
            return "SKIP {$itemId} no recorded entry into a target stage";
        }
        $description = sprintf(
            '%d %s %s %s',
            $itemId,
            $entry['date']->format('Y-m-d H:i:s'),
            $entry['stage'],
            $entry['source']
        );
        if ($context === null) {
            return "PREVIEW {$description}";
        }

        // Re-read the field immediately before saving in case CRM populated it during the lookup.
        $item = $factory->getItem($itemId);
        if (!$item) {
            throw new RuntimeException("CRM item {$itemId} no longer exists.");
        }
        if (self::hasValue($item->get($field))) {
            return "SKIP {$itemId} field already filled";
        }

        $item->set($field, $entry['date']);
        $operation = $factory->getUpdateOperation($item, $context);
        $operation->disableAutomation()->disableBizProc();
        $result = $operation->launch();
        if (!$result->isSuccess()) {
            throw new RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return "UPDATED {$description}";
    }

    private static function hasValue($value): bool
    {
        return $value !== null && $value !== '' && $value !== false;
    }
}

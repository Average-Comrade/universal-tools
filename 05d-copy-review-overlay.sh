#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ ${1:-} == --hash-preview ]]; then
    shift
fi
if (( $# != 4 )); then
    printf 'Usage: %s SITE_ROOT LOOKUP.tsv PLAN_OR_HASH_PREVIEW.tsv PORTAL_URL\n' "${0##*/}" >&2
    exit 2
fi

site=$(realpath -e -- "$1")
lookup=$(realpath -e -- "$2")
review_input=$(realpath -e -- "$3")
partial=$(mktemp -- "${review_input%/*}/.05d-copy-review.XXXXXX")
name=${partial##*/}
report=${review_input%/*}/${name#.}.html
trap 'rm -f -- "$partial"' EXIT

php /dev/stdin "$site" "$lookup" "$review_input" "$4" > "$partial" <<'BITRIX_COPY_REVIEW_PHP'
<?php

declare(strict_types=1);

namespace BitrixDedupCopyReview;

use Bitrix\Crm\DealTable;
use Bitrix\Crm\Integration\StorageType;
use Bitrix\Disk\Internals\AttachedObjectTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Application;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Internals\TaskTable;
use Generator;
use RuntimeException;
use Throwable;

const PLAN_COLUMNS = [
    'decision', 'sha256', 'bytes', 'general_disk', 'keeper_id', 'file_ids',
    'estimated_extra_bytes', 'fingerprint', 'paths', 'reason',
];
const HASH_PREVIEW_COLUMNS = ['status', 'sha256', 'bytes', 'keeper_id', 'md5', 'reason'];
const MISSING_HASH_REASON = 'Preferred keeper has no matching Bitrix hash entry.';
const LOOKUP_COLUMNS = [
    'sha256', 'bytes', 'physical_copies', 'device_inode', 'subdir', 'file_name',
    'file_id', 'db_bytes', 'module_id', 'disk_object_id', 'storage_id', 'reference_type',
    'version_id', 'deleted_type', 'lookup_status',
];

function readRows(string $filename, array $columns): Generator
{
    $stream = fopen($filename, 'rb');
    if (!$stream) {
        throw new RuntimeException("Cannot read {$filename}.");
    }
    try {
        $header = fgets($stream);
        if ($header === false || explode("\t", rtrim($header, "\r\n")) !== $columns) {
            throw new RuntimeException("Unexpected TSV header in {$filename}.");
        }
        while (($line = fgets($stream)) !== false) {
            $values = explode("\t", rtrim($line, "\r\n"));
            if (count($values) !== count($columns)) {
                throw new RuntimeException("Invalid TSV row in {$filename}.");
            }
            yield array_combine($columns, $values);
        }
        if (!feof($stream)) {
            throw new RuntimeException("Could not finish reading {$filename}.");
        }
    } finally {
        fclose($stream);
    }
}

function positiveInt(string $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new RuntimeException("Invalid positive integer in review input: {$value}");
    }
    return $id;
}

function plannedGroups(string $plan): array
{
    $groups = $blocked = $seen = [];
    foreach (readRows($plan, PLAN_COLUMNS) as $row) {
        $decision = $row['decision'];
        $digest = $row['sha256'];
        if (isset($seen[$digest]) || !preg_match('/^[0-9a-f]{64}$/D', $digest)
            || !in_array($decision, ['APPROVE', 'REVIEW', 'SKIP'], true)) {
            throw new RuntimeException('Invalid or repeated group in keeper plan.');
        }
        $seen[$digest] = true;
        if ($decision === 'SKIP') {
            if ($row['reason'] !== MISSING_HASH_REASON) {
                $blocked[$digest] = true;
            }
            continue;
        }
        $ids = array_map(__NAMESPACE__ . '\positiveInt', explode(',', $row['file_ids']));
        $keeper = positiveInt($row['keeper_id']);
        if (count($ids) < 2 || count(array_unique($ids)) !== count($ids) || !in_array($keeper, $ids, true)) {
            throw new RuntimeException("Invalid file IDs for group {$digest}.");
        }
        $groups[$digest] = [
            'keeper' => $keeper,
            'copies' => array_values(array_diff($ids, [$keeper])),
            'bytes' => positiveInt($row['bytes']),
            'status' => $decision,
        ];
    }
    return [$groups, $blocked];
}

function hashPreviewGroups(string $preview, string $lookup, array $excluded): array
{
    $groups = $files = $counts = [];
    foreach (readRows($preview, HASH_PREVIEW_COLUMNS) as $row) {
        $digest = $row['sha256'];
        if ($row['status'] !== 'would-add' || isset($excluded[$digest])) {
            continue;
        }
        if (isset($groups[$digest]) || !preg_match('/^[0-9a-f]{64}$/D', $digest)) {
            throw new RuntimeException('Invalid or repeated group in hash preview.');
        }
        $groups[$digest] = [
            'keeper' => positiveInt($row['keeper_id']),
            'bytes' => positiveInt($row['bytes']),
            'status' => $row['status'],
        ];
    }
    if (!$groups) {
        return [];
    }
    foreach (readRows($lookup, LOOKUP_COLUMNS) as $row) {
        $digest = $row['sha256'];
        if (!isset($groups[$digest])) {
            continue;
        }
        $count = positiveInt($row['physical_copies']);
        $bytes = (string) $groups[$digest]['bytes'];
        if (!in_array($row['lookup_status'], ['MATCHED', 'NO_DISK_REFERENCE', 'NO_STORAGE_ID'], true)
            || $row['bytes'] !== $bytes || $row['db_bytes'] !== $bytes
            || ($counts[$digest] ?? $count) !== $count) {
            throw new RuntimeException("Lookup does not match the hash preview for group {$digest}.");
        }
        $files[$digest][positiveInt($row['file_id'])] = true;
        $counts[$digest] = $count;
    }
    foreach ($groups as $digest => &$group) {
        $ids = array_keys($files[$digest] ?? []);
        if (count($ids) < 2 || count($ids) !== $counts[$digest] || !isset($files[$digest][$group['keeper']])) {
            throw new RuntimeException("Missing or inconsistent file IDs for hash preview group {$digest}.");
        }
        $group['copies'] = array_values(array_diff($ids, [$group['keeper']]));
    }
    unset($group);
    return $groups;
}

function reviewGroups(string $input, string $lookup): array
{
    $stream = fopen($input, 'rb');
    if (!$stream) {
        throw new RuntimeException("Cannot read {$input}.");
    }
    $header = explode("\t", rtrim((string) fgets($stream), "\r\n"));
    fclose($stream);

    $directory = dirname($input);
    if ($header === PLAN_COLUMNS) {
        $plan = $input;
        $preview = $directory . '/05a-preview-hashes.tsv';
    } elseif ($header === HASH_PREVIEW_COLUMNS) {
        $preview = $input;
        $plan = $directory . '/04-keeper-plan-after-hashes.tsv';
        if (!is_file($plan)) {
            $plan = $directory . '/04-keeper-plan.tsv';
        }
    } else {
        throw new RuntimeException("Expected a keeper plan or hash preview TSV in {$input}.");
    }

    [$groups, $blocked] = is_file($plan) ? plannedGroups($plan) : [[], []];
    if (is_file($preview)) {
        $groups += hashPreviewGroups($preview, $lookup, $groups + $blocked);
    }
    if (!$groups) {
        throw new RuntimeException('No REVIEW, APPROVE, or would-add groups found in the reports.');
    }
    ksort($groups, SORT_STRING);
    return $groups;
}

function rowsById(string $table, array $columns, array $ids): array
{
    $rows = [];
    foreach (array_chunk(array_unique($ids), 300) as $chunk) {
        $result = $table::getList(['select' => $columns, 'filter' => ['@ID' => array_values($chunk)]]);
        while ($row = $result->fetch()) {
            $rows[(int) $row['ID']] = $row;
        }
    }
    return $rows;
}

function copyDetails(string $lookup, array $groups): array
{
    $fileGroups = $details = $objectIds = $versionIds = [];
    foreach ($groups as $digest => $group) {
        foreach (array_merge([$group['keeper']], $group['copies']) as $id) {
            if (isset($fileGroups[$id])) {
                throw new RuntimeException("File ID {$id} is in more than one group.");
            }
            $fileGroups[$id] = $digest;
        }
    }
    foreach (readRows($lookup, LOOKUP_COLUMNS) as $row) {
        $id = (int) $row['file_id'];
        if (($fileGroups[$id] ?? null) !== $row['sha256']) {
            continue;
        }
        $path = '/' . ltrim($row['subdir'] . '/' . $row['file_name'], '/');
        if (isset($details[$id]) && $details[$id]['path'] !== $path) {
            throw new RuntimeException("Lookup lists different physical paths for file ID {$id}.");
        }
        $details[$id]['path'] = $path;
        $objectId = (int) $row['disk_object_id'];
        if ($objectId > 0 && $row['deleted_type'] === '0') {
            $details[$id]['references'][] = $row;
            $objectIds[] = $objectId;
            if ($row['reference_type'] === 'version') {
                $versionIds[] = (int) $row['version_id'];
            }
        }
    }
    if ($missing = array_diff_key($fileGroups, $details)) {
        throw new RuntimeException('Missing paths in lookup for file IDs ' . implode(', ', array_keys($missing)) . '.');
    }

    $objects = rowsById(ObjectTable::class, ['ID', 'NAME', 'FILE_ID', 'DELETED_TYPE', 'REAL_OBJECT_ID'], $objectIds);
    $originals = rowsById(ObjectTable::class, ['ID', 'FILE_ID', 'DELETED_TYPE'],
        array_filter(array_map('intval', array_column($objects, 'REAL_OBJECT_ID'))));
    $versions = rowsById(VersionTable::class, ['ID', 'OBJECT_ID', 'FILE_ID'], $versionIds);
    $files = rowsById(FileTable::class, ['ID', 'ORIGINAL_NAME'], array_keys($details));
    foreach ($details as $id => &$detail) {
        $detail['links'] = [];
        foreach ($detail['references'] ?? [] as $reference) {
            $objectId = (int) $reference['disk_object_id'];
            $object = $objects[$objectId] ?? null;
            if (!$object || (int) $object['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE) {
                continue;
            }
            $version = 0;
            $fileId = (int) $object['FILE_ID'];
            if ($reference['reference_type'] === 'link') {
                $original = $originals[(int) $object['REAL_OBJECT_ID']] ?? [];
                $fileId = (int) ($original['DELETED_TYPE'] ?? -1) === ObjectTable::DELETED_TYPE_NONE
                    ? (int) $original['FILE_ID'] : 0;
            } elseif ($reference['reference_type'] === 'version') {
                $version = (int) $reference['version_id'];
                $saved = $versions[$version] ?? [];
                $fileId = (int) ($saved['OBJECT_ID'] ?? 0) === $objectId ? (int) $saved['FILE_ID'] : 0;
            }
            if ($fileId === $id) {
                $detail['links']["{$objectId}:{$version}"] = [
                    'object' => $objectId, 'name' => $object['NAME'], 'version' => $version,
                ];
            }
        }
        $detail['name'] = ($files[$id]['ORIGINAL_NAME'] ?? '') ?: basename($detail['path']);
    }
    unset($detail);
    return $details;
}

function taskLocations(array $objectIds, string $portal): array
{
    $attachments = $taskIds = $locations = [];
    foreach (array_chunk($objectIds, 300) as $chunk) {
        $result = AttachedObjectTable::getList([
            'select' => ['OBJECT_ID', 'ENTITY_ID', 'VERSION_ID'],
            'filter' => ['@OBJECT_ID' => $chunk, '@ENTITY_TYPE' => ['tasks_task', 'TASKS_TASK']],
        ]);
        while ($row = $result->fetch()) {
            $attachments[] = $row;
            $taskIds[] = (int) $row['ENTITY_ID'];
        }
    }

    $tasks = rowsById(TaskTable::class, ['ID', 'TITLE', 'RESPONSIBLE_ID'], $taskIds);
    foreach ($attachments as $attachment) {
        $taskId = (int) $attachment['ENTITY_ID'];
        $task = $tasks[$taskId] ?? null;
        if ($task && (int) $task['RESPONSIBLE_ID'] > 0) {
            $user = (int) $task['RESPONSIBLE_ID'];
            $object = (int) $attachment['OBJECT_ID'];
            $version = (int) $attachment['VERSION_ID'];
            $locations["{$object}:{$version}"]["task:{$taskId}"] = [
                'type' => 'tasks',
                'url' => $portal . "/company/personal/user/{$user}/tasks/task/view/{$taskId}/",
                'label' => 'Задача · ' . $task['TITLE'],
                'description' => '',
            ];
        }
    }
    return $locations;
}

function crmLocations(array $objectIds, array $fileIds, string $portal): array
{
    $attachments = $activityIds = $activities = $dealIds = [];
    $locations = [StorageType::Disk => [], StorageType::File => []];
    $connection = Application::getConnection();
    $table = \CCrmActivity::ELEMENT_TABLE_NAME;
    foreach ([StorageType::Disk => $objectIds, StorageType::File => $fileIds] as $storage => $ids) {
        foreach (array_chunk($ids, 300) as $chunk) {
            $idList = implode(',', array_map('intval', $chunk));
            $result = $connection->query(
                "SELECT ACTIVITY_ID, STORAGE_TYPE_ID, ELEMENT_ID FROM {$table}"
                . " WHERE STORAGE_TYPE_ID = {$storage} AND ELEMENT_ID IN ({$idList})"
            );
            while ($row = $result->fetch()) {
                $attachments[] = $row;
                $activityIds[(int) $row['ACTIVITY_ID']] = true;
            }
        }
    }

    foreach (array_chunk(array_keys($activityIds), 300) as $chunk) {
        $result = \CCrmActivity::GetList(
            [], ['@ID' => $chunk, 'CHECK_PERMISSIONS' => 'N'], false, false,
            ['ID', 'OWNER_TYPE_ID', 'OWNER_ID', 'SUBJECT']
        );
        while ($row = $result->Fetch()) {
            $activities[(int) $row['ID']] = $row;
            if ((int) $row['OWNER_TYPE_ID'] === \CCrmOwnerType::Deal) {
                $dealIds[] = (int) $row['OWNER_ID'];
            }
        }
    }

    $deals = rowsById(DealTable::class, ['ID', 'TITLE'], $dealIds);
    foreach ($attachments as $attachment) {
        $activityId = (int) $attachment['ACTIVITY_ID'];
        $activity = $activities[$activityId] ?? null;
        if (!$activity) {
            continue;
        }
        $ownerTypeId = (int) $activity['OWNER_TYPE_ID'];
        $ownerId = (int) $activity['OWNER_ID'];
        $path = (string) \CCrmOwnerType::GetEntityShowPath($ownerTypeId, $ownerId);
        if ($path === '' || $path[0] !== '/' || substr($path, 0, 2) === '//') {
            continue;
        }
        $title = $ownerTypeId === \CCrmOwnerType::Deal
            ? ($deals[$ownerId]['TITLE'] ?? "Сделка №{$ownerId}") : "Карточка №{$ownerId}";
        $locations[(int) $attachment['STORAGE_TYPE_ID']][(int) $attachment['ELEMENT_ID']]["crm:{$activityId}"] = [
            'type' => 'crm',
            'url' => $portal . $path,
            'label' => 'CRM · ' . $title,
            'description' => "Дело №{$activityId} · {$activity['SUBJECT']}",
        ];
    }
    return $locations;
}

function addLocations(array $details, string $portal, bool $hasTasks, bool $hasCrm): array
{
    $ids = [];
    foreach ($details as $detail) {
        foreach ($detail['links'] as $link) {
            $ids[$link['object']] = true;
        }
    }
    $objectIds = array_keys($ids);
    $tasks = $hasTasks ? taskLocations($objectIds, $portal) : [];
    $crm = $hasCrm ? crmLocations($objectIds, array_keys($details), $portal) : [];

    foreach ($details as $id => &$detail) {
        $locations = $hasCrm ? ($crm[StorageType::File][$id] ?? []) : [];
        foreach ($detail['links'] as $link) {
            $object = $link['object'];
            $version = $link['version'];
            $locations += $tasks["{$object}:{$version}"] ?? [];
            if ($hasCrm && $version === 0) {
                $locations += $crm[StorageType::Disk][$object] ?? [];
            }
        }
        $detail['locations'] = $locations;
        $detail['types'] = $locations ? array_unique(array_column($locations, 'type')) : ['disk'];
    }
    unset($detail);
    return $details;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function showLinks(array $detail, string $portal): void
{
    if (!$detail['links']) {
        ?><strong><?= h($detail['name']) ?></strong>
        <?php if (!$detail['locations']): ?><small>Ссылка в Битрикс24 недоступна</small><?php endif;
    }
    foreach ($detail['links'] as $link) {
        $url = $portal . '/bitrix/tools/disk/focus.php?' . http_build_query([
            'objectId' => $link['object'], 'action' => 'showObjectInGrid', 'ncc' => 1,
        ]);
        ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h($link['name']) ?></a>
        <?php if ($link['version']): ?>
            <small>Версия №<?= $link['version'] ?> в истории файла</small>
        <?php endif;
    }
    foreach ($detail['locations'] as $location) {
        ?><a href="<?= h($location['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($location['label']) ?></a>
        <?php if ($location['description'] !== ''): ?><small><?= h($location['description']) ?></small><?php endif;
    }
}

function renderReport(array $groups, array $details, string $portal): void
{
    $total = $bytes = 0;
    foreach ($groups as $group) {
        $total += count($group['copies']);
        $bytes += count($group['copies']) * $group['bytes'];
    }
    $statusNames = [
        'APPROVE' => 'Согласовано',
        'REVIEW' => 'На согласовании',
        'would-add' => 'Требуется регистрация хеша',
    ];
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Копии для проверки</title>
<style>
    body { font: 16px/1.5 system-ui, sans-serif; color: #172534; background: #f3f5f8; margin: 0; }
    main { max-width: 1080px; margin: auto; padding: 1.5rem 1rem; }
    h1 { margin-bottom: .35rem; }
    h2 { font-size: 1.1rem; margin-top: 0; }
    a { color: #125a91; }
    a, small { display: block; }
    small { color: #44566a; }
    section { background: white; border: 1px solid #d5dfe8; border-radius: .65rem; padding: 1rem; margin: 1rem 0; }
    table { border-collapse: collapse; width: 100%; }
    td, th { text-align: left; vertical-align: top; border-top: 1px solid #e1e7ee; padding: .65rem .5rem; }
    td { overflow-wrap: anywhere; }
    tr:has(input:checked) { background: #edf6ef; }
    .tools { background: #f3f5f8; display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
    .tools input[type="search"] { padding: .45rem; font: inherit; max-width: 100%; }
    .path, .hash { overflow-wrap: anywhere; }
</style>
</head>
<body>
<main>
<h1>Копии для проверки</h1>
<p>Копий для проверки — <strong><?= $total ?></strong> · Групп — <?= count($groups) ?> · Объём — <?= number_format($bytes, 0, ',', ' ') ?> Б</p>
<p>Откройте файл по ссылке и отметьте проверенную копию. Согласование выполняется по итоговому плану.</p>
<div class="tools">
    <label>Поиск <input id="query" type="search" placeholder="Имя, путь или ID"></label>
    <label>Где используется
        <select id="location">
            <option value="">Все</option>
            <option value="disk">Без задачи или CRM</option>
            <option value="tasks">Задачи</option>
            <option value="crm">CRM</option>
        </select>
    </label>
    <label><input id="pending" type="checkbox"> Только непроверенные</label>
    <output id="progress" aria-live="polite">Проверено 0 из <?= $total ?></output>
</div>
<?php foreach ($groups as $digest => $group): ?>
    <?php $keeper = $group['keeper']; ?>
    <section>
        <h2>Группа <?= h(strtoupper(substr($digest, 0, 12))) ?> · Копий — <?= count($group['copies']) ?></h2>
        <p><?= h($statusNames[$group['status']]) ?></p>
        <div><strong>Храним файл №<?= $keeper ?></strong><?php showLinks($details[$keeper], $portal); ?></div>
        <details><summary>SHA-256 группы</summary><code class="hash"><?= h($digest) ?></code></details>
        <table>
            <thead><tr><th scope="col">Проверено</th><th scope="col">Файл в Битрикс24</th><th scope="col">Путь копии в upload</th></tr></thead>
            <tbody>
            <?php foreach ($group['copies'] as $id): ?>
                <tr data-copy data-locations="<?= h(implode(' ', $details[$id]['types'])) ?>">
                    <td><input type="checkbox" id="file-<?= $id ?>" aria-label="Файл №<?= $id ?> проверен"></td>
                    <td><?php showLinks($details[$id], $portal); ?><small>Файл №<?= $id ?> · <?= $group['bytes'] ?> байт</small></td>
                    <td><code class="path"><?= h(ltrim($details[$id]['path'], '/')) ?></code></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
<?php endforeach; ?>
</main>
<script>
const rows = Array.from(document.querySelectorAll('[data-copy]'), row => ({
    row, box: row.querySelector('input'), text: row.textContent.toLowerCase(),
    locations: row.dataset.locations.split(' ')
}));
const query = document.getElementById('query');
const locationFilter = document.getElementById('location');
const pending = document.getElementById('pending');
const progress = document.getElementById('progress');
const storageKey = 'bitrix-copy-review:' + location.pathname;
try {
    const saved = new Set(JSON.parse(localStorage.getItem(storageKey) || '[]'));
    for (const {box} of rows) box.checked = saved.has(box.id);
} catch (error) {
    // The checklist also works when the browser blocks storage for local files.
}
function refresh() {
    const term = query.value.trim().toLowerCase();
    const checked = [];
    for (const {row, box, text, locations} of rows) {
        if (box.checked) checked.push(box.id);
        row.hidden = !text.includes(term) || (pending.checked && box.checked) ||
            (locationFilter.value !== '' && !locations.includes(locationFilter.value));
    }
    progress.value = 'Проверено ' + checked.length + ' из ' + rows.length;
    try {
        localStorage.setItem(storageKey, JSON.stringify(checked));
    } catch (error) {
        // Keep the selections in the current page.
    }
}
query.addEventListener('input', refresh);
locationFilter.addEventListener('change', refresh);
pending.addEventListener('change', refresh);
for (const {box} of rows) box.addEventListener('change', refresh);
refresh();
</script>
</body>
</html>
    <?php
}

try {
    $DOCUMENT_ROOT = $argv[1];
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    $portal = rtrim($argv[4], '/');
    $url = parse_url($portal);
    if (!filter_var($portal, FILTER_VALIDATE_URL) || empty($url['host'])
        || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        throw new RuntimeException('Use the portal URL without credentials, a query, or a fragment.');
    }
    if (!is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $groups = reviewGroups($argv[3], $argv[2]);
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    $level = ob_get_level();
    ob_start();
    try {
        require $prolog;
        $hasDisk = Loader::includeModule('disk');
        $hasTasks = Loader::includeModule('tasks');
        $hasCrm = Loader::includeModule('crm');
    } finally {
        while (ob_get_level() > $level) {
            $message = trim(str_replace("\xEF\xBB\xBF", '', (string) ob_get_clean()));
            if ($message !== '') {
                fwrite(STDERR, $message . "\n");
            }
        }
    }
    if (!$hasDisk) {
        throw new RuntimeException('The Bitrix Disk module is unavailable.');
    }
    $details = addLocations(copyDetails($argv[2], $groups), $portal, $hasTasks, $hasCrm);
    renderReport($groups, $details, $portal);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
BITRIX_COPY_REVIEW_PHP

if ! grep -q '^<html lang="ru">' "$partial"; then
    printf 'Bitrix exited before producing the copy review.\n' >&2
    exit 1
fi
ln -- "$partial" "$report"
printf 'Copy review saved to %s\n' "$report"

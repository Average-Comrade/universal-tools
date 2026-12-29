#!/usr/bin/env bash
set -euo pipefail
umask 077

if (( $# != 4 )); then
    printf 'Usage: %s SITE_ROOT LOOKUP.tsv KEEPER_PLAN.tsv PORTAL_URL\n' "${0##*/}" >&2
    exit 2
fi

site=$(realpath -e -- "$1")
lookup=$(realpath -e -- "$2")
plan=$(realpath -e -- "$3")
if [[ ! -f $lookup || ! -f $plan ]]; then
    printf 'Provide the existing lookup and keeper plan files.\n' >&2
    exit 2
fi

partial=$(mktemp -- "${plan%/*}/.05c-client-review.XXXXXX")
report_name=${partial##*/}
report=${plan%/*}/${report_name#.}.html
trap 'rm -f -- "$partial"' EXIT
php /dev/stdin "$site" "$lookup" "$plan" "$4" > "$partial" <<'BITRIX_REVIEW_PHP'
<?php

declare(strict_types=1);

use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\StorageTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Disk\ProxyType\User;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;

const LOOKUP_HEADER = [
    'sha256', 'bytes', 'physical_copies', 'device_inode', 'subdir', 'file_name',
    'file_id', 'db_bytes', 'module_id', 'disk_object_id', 'storage_id', 'reference_type',
    'version_id', 'deleted_type', 'lookup_status',
];
const PLAN_HEADER = [
    'decision', 'sha256', 'bytes', 'general_disk', 'keeper_id', 'file_ids',
    'estimated_extra_bytes', 'fingerprint', 'paths', 'reason',
];

function reviewTsvRows(string $path, array $columns): Generator
{
    $stream = fopen($path, 'rb');
    if ($stream === false) {
        throw new RuntimeException("Cannot read {$path}.");
    }
    try {
        $header = fgets($stream);
        if ($header === false || explode("\t", rtrim($header, "\r\n")) !== $columns) {
            throw new RuntimeException("Unexpected TSV header in {$path}.");
        }
        while (($line = fgets($stream)) !== false) {
            $fields = explode("\t", rtrim($line, "\r\n"));
            if (count($fields) !== count($columns)) {
                throw new RuntimeException("Invalid TSV row in {$path}.");
            }
            yield array_combine($columns, $fields);
        }
        if (!feof($stream)) {
            throw new RuntimeException("Could not finish reading {$path}.");
        }
    } finally {
        fclose($stream);
    }
}

function reviewNumber(string $value): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($number === false) {
        throw new RuntimeException('Invalid numeric field in the review plan.');
    }
    return $number;
}

function reviewRowsById(string $table, array $columns, array $ids): array
{
    $rows = [];
    foreach (array_chunk(array_values(array_unique($ids)), 300) as $chunk) {
        $result = $table::getList(['select' => $columns, 'filter' => ['@ID' => $chunk]]);
        while ($row = $result->fetch()) {
            $rows[(int) $row['ID']] = $row;
        }
    }
    return $rows;
}

function reviewObjects(array $ids): array
{
    $objects = $visited = [];
    while ($ids) {
        $visited += array_fill_keys($ids, true);
        $rows = reviewRowsById(ObjectTable::class, [
            'ID', 'NAME', 'FILE_ID', 'PARENT_ID', 'STORAGE_ID', 'DELETED_TYPE', 'REAL_OBJECT_ID',
        ], $ids);
        $objects += $rows;
        $pending = [];
        foreach ($rows as $object) {
            foreach (['PARENT_ID', 'REAL_OBJECT_ID'] as $field) {
                $id = (int) $object[$field];
                if ($id > 0 && !isset($visited[$id])) {
                    $pending[$id] = $id;
                }
            }
        }
        $ids = array_values($pending);
    }
    return $objects;
}

function reviewStorages(array $objects): array
{
    $storages = reviewRowsById(StorageTable::class, ['ID', 'NAME', 'ROOT_OBJECT_ID', 'ENTITY_TYPE', 'ENTITY_ID'],
        array_map('intval', array_column($objects, 'STORAGE_ID')));
    $owners = [];
    foreach ($storages as $storage) {
        if (ltrim((string) $storage['ENTITY_TYPE'], '\\') === User::class) {
            $owners[] = (int) $storage['ENTITY_ID'];
        }
    }
    $users = reviewRowsById(UserTable::class, ['ID', 'NAME', 'LAST_NAME', 'LOGIN'], $owners);
    foreach ($storages as &$storage) {
        if (ltrim((string) $storage['ENTITY_TYPE'], '\\') !== User::class) {
            continue;
        }
        $owner = $users[(int) $storage['ENTITY_ID']] ?? [];
        $name = trim(($owner['NAME'] ?? '') . ' ' . ($owner['LAST_NAME'] ?? ''));
        $name = $name !== '' ? $name : ($owner['LOGIN'] ?? '');
        $storage['NAME'] = $name !== '' ? 'Личный диск · ' . $name : 'Личный диск';
    }
    unset($storage);
    return $storages;
}

function reviewLocation(array $object, array $objects, array $storages, int $generalDisk): string
{
    $storageId = (int) $object['STORAGE_ID'];
    $storage = $storages[$storageId] ?? [];
    $parentId = (int) $object['PARENT_ID'];
    $rootId = (int) ($storage['ROOT_OBJECT_ID'] ?? 0);
    $folders = $seen = [];
    while ($parentId > 0 && $parentId !== $rootId && isset($objects[$parentId]) && !isset($seen[$parentId])) {
        $seen[$parentId] = true;
        $folders[] = $objects[$parentId]['NAME'];
        $parentId = (int) $objects[$parentId]['PARENT_ID'];
    }
    $disk = $storageId === $generalDisk ? 'Общий диск' : ($storage['NAME'] ?? '');
    return implode(' / ', array_merge([$disk !== '' ? $disk : 'Диск'], array_reverse($folders)));
}

function reviewReferenceMatches(array $row, array $objects, array $versions): bool
{
    $objectId = (int) $row['disk_object_id'];
    $object = $objects[$objectId] ?? null;
    if (!$object || (int) $object['DELETED_TYPE'] !== (int) ObjectTable::DELETED_TYPE_NONE) {
        return false;
    }
    $fileId = (int) $row['file_id'];
    switch ($row['reference_type']) {
        case 'current':
            return (int) $object['FILE_ID'] === $fileId;
        case 'link':
            $original = $objects[(int) $object['REAL_OBJECT_ID']] ?? [];
            return (int) ($original['FILE_ID'] ?? 0) === $fileId
                && (int) ($original['DELETED_TYPE'] ?? -1) === (int) ObjectTable::DELETED_TYPE_NONE;
        case 'version':
            $version = $versions[(int) $row['version_id']] ?? [];
            return (int) ($version['FILE_ID'] ?? 0) === $fileId && (int) ($version['OBJECT_ID'] ?? 0) === $objectId;
        default:
            return false;
    }
}

function reviewEscape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function reviewSize(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', ' ') . ' МиБ'
        : number_format($bytes, 0, ',', ' ') . ' байт';
}

function renderClientReview(string $lookup, string $plan, string $portal): void
{
    $portal = rtrim($portal, '/');
    $url = parse_url($portal);
    if (!filter_var($portal, FILTER_VALIDATE_URL) || empty($url['host'])
        || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        throw new RuntimeException('Use the portal URL without credentials, a query, or a fragment.');
    }

    $groups = $files = [];
    foreach (reviewTsvRows($plan, PLAN_HEADER) as $row) {
        if ($row['decision'] !== 'REVIEW') {
            continue;
        }
        $digest = $row['sha256'];
        $ids = array_map('reviewNumber', explode(',', $row['file_ids']));
        $keeper = reviewNumber($row['keeper_id']);
        if (!preg_match('/^[0-9a-f]{64}$/D', $digest) || isset($groups[$digest])
            || !in_array($keeper, $ids, true) || count($ids) < 2) {
            throw new RuntimeException('Invalid review group in the keeper plan.');
        }
        $groups[$digest] = [
            'ids' => array_merge([$keeper], array_values(array_diff($ids, [$keeper]))),
            'general' => reviewNumber($row['general_disk']),
            'bytes' => reviewNumber($row['estimated_extra_bytes']),
        ];
        foreach ($ids as $id) {
            if (isset($files[$id])) {
                throw new RuntimeException("File ID {$id} appears twice in the review plan.");
            }
            $files[$id] = $digest;
        }
    }
    if (!$groups) {
        throw new RuntimeException('The keeper plan has no REVIEW groups to share.');
    }

    $references = $objectIds = $versionIds = [];
    foreach (reviewTsvRows($lookup, LOOKUP_HEADER) as $row) {
        $id = (int) $row['file_id'];
        if (($files[$id] ?? null) !== $row['sha256']) {
            continue;
        }
        $references[$id][] = $row;
        $objectId = (int) $row['disk_object_id'];
        if ($objectId > 0 && $row['deleted_type'] === '0') {
            $objectIds[] = $objectId;
            if ($row['reference_type'] === 'version' && (int) $row['version_id'] > 0) {
                $versionIds[] = (int) $row['version_id'];
            }
        }
    }
    if (array_diff_key($files, $references)) {
        throw new RuntimeException('The lookup does not contain every file in the keeper plan.');
    }

    $objects = reviewObjects(array_values(array_unique($objectIds)));
    $versions = reviewRowsById(VersionTable::class, ['ID', 'OBJECT_ID', 'FILE_ID'], $versionIds);
    $storages = reviewStorages($objects);
    $names = reviewRowsById(FileTable::class, ['ID', 'ORIGINAL_NAME'], array_keys($files));
    $savedBytes = array_sum(array_column($groups, 'bytes'));
    $extraCopies = count($files) - count($groups);
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Дедупликация Диска — список на согласование</title>
<style>
    :root { color-scheme: light; font-family: system-ui, sans-serif; color: #172534; background: #f2f5f8; }
    body { margin: 0; }
    main { max-width: 930px; margin: auto; padding: 2rem 1rem 3rem; }
    h1 { margin: 0 0 .7rem; font-size: clamp(1.55rem, 3.5vw, 2.2rem); }
    h2 { font-size: 1.1rem; margin: 0; }
    p { line-height: 1.5; }
    a { color: #125a91; text-underline-offset: .15em; overflow-wrap: anywhere; }
    .stats { display: flex; flex-wrap: wrap; gap: .75rem; margin: 1.4rem 0; }
    .stats span { background: white; border: 1px solid #d5dfe8; border-radius: .55rem; padding: .6rem .8rem; }
    section { background: white; border: 1px solid #d5dfe8; border-radius: .75rem; margin-top: 1rem; }
    .group-header { display: flex; flex-wrap: wrap; gap: .45rem 1rem; align-items: baseline; padding: .9rem 1rem; border-bottom: 1px solid #e4e9ef; }
    .items { list-style: none; margin: 0; padding: 0; }
    .item { display: grid; grid-template-columns: minmax(0, 1fr) 11rem; gap: .7rem; padding: .85rem 1rem; align-items: start; }
    .item + .item { border-top: 1px solid #e4e9ef; }
    .detail { color: #455668; display: block; margin-top: .25rem; font-size: .9rem; overflow-wrap: anywhere; }
    .file + .file { margin-top: .55rem; }
    .role { display: inline-block; font-size: .85rem; border-radius: .35rem; padding: .28rem .48rem; background: #edf2f7; }
    .keeper { color: #195433; background: #e4f4e9; }
    .unlinked { color: #784515; }
    @media (max-width: 620px) { .item { grid-template-columns: 1fr; } }
    @media print { :root { background: white; } section { break-inside: avoid; } }
</style>
</head>
<body>
<main>
<h1>Файлы на согласование</h1>
<p>Откройте файлы по ссылкам в Битрикс24. Если всё в порядке, пришлите коды групп, которые можно обработать. После теста по этим же ссылкам можно проверить открытие и скачивание.</p>
<p>В каждой группе хранится одна физическая копия. Файлы останутся доступны под своими именами и в своих папках. Для ссылок действуют обычные права доступа на портале.</p>
<div class="stats">
    <span><strong><?= count($groups) ?></strong> групп</span>
    <span><strong><?= $extraCopies ?></strong> лишних копий</span>
    <span>Освободится около <strong><?= reviewSize($savedBytes) ?></strong></span>
</div>
<?php foreach ($groups as $digest => $group): ?>
    <section>
        <div class="group-header">
            <h2>Группа <?= reviewEscape(strtoupper(substr($digest, 0, 12))) ?></h2>
            <span class="detail"><?= count($group['ids']) ?> копий · <?= reviewSize($group['bytes']) ?> к освобождению</span>
        </div>
        <ul class="items">
        <?php foreach ($group['ids'] as $index => $id): ?>
            <li class="item">
                <div>
                <?php
                $shown = [];
                foreach ($references[$id] as $row):
                    if ($row['deleted_type'] !== '0' || !reviewReferenceMatches($row, $objects, $versions)) {
                        continue;
                    }
                    $objectId = (int) $row['disk_object_id'];
                    $version = $row['reference_type'] === 'version' ? (int) $row['version_id'] : 0;
                    $key = $objectId . ':' . $version;
                    if (isset($shown[$key])) {
                        continue;
                    }
                    $shown[$key] = true;
                    $object = $objects[$objectId];
                    $href = $portal . '/bitrix/tools/disk/focus.php?objectId=' . $objectId . '&action=showObjectInGrid&ncc=1';
                    ?>
                    <div class="file">
                        <a href="<?= reviewEscape($href) ?>" target="_blank" rel="noopener noreferrer"><?= reviewEscape($object['NAME']) ?></a>
                        <span class="detail"><?= reviewEscape(reviewLocation($object, $objects, $storages, $group['general'])) ?>
                            <?php if ($version): ?> · версия №<?= $version ?> в истории<?php endif; ?>
                        </span>
                    </div>
                <?php endforeach; ?>
                <?php if (!$shown): ?>
                    <strong><?= reviewEscape(($names[$id]['ORIGINAL_NAME'] ?? '') ?: $references[$id][0]['file_name']) ?></strong>
                    <span class="detail unlinked">Ссылка на Диск не найдена · ID файла <?= $id ?></span>
                <?php endif; ?>
                </div>
                <div><span class="role<?= $index === 0 ? ' keeper' : '' ?>"><?= $index === 0 ? 'Храним эту копию' : 'Объединяем копию' ?></span></div>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
</main>
</body>
</html>
    <?php
}

try {
    $DOCUMENT_ROOT = $argv[1];
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if (!is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);

    $bootstrapped = false;
    register_shutdown_function(static function () use (&$bootstrapped): void {
        if (!$bootstrapped) {
            fwrite(STDERR, "Bitrix stopped before the review report could start.\n");
            exit(1);
        }
    });
    $bufferLevel = ob_get_level();
    ob_start();
    try {
        require $prolog;
        $hasDisk = Loader::includeModule('disk');
    } finally {
        $bootstrapped = true;
        while (ob_get_level() > $bufferLevel) {
            $output = trim(str_replace("\xEF\xBB\xBF", '', (string) ob_get_clean()));
            if ($output !== '') {
                fwrite(STDERR, $output . "\n");
            }
        }
    }
    if (!$hasDisk) {
        throw new RuntimeException('Bitrix Disk module is unavailable.');
    }
    renderClientReview($argv[2], $argv[3], $argv[4]);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
BITRIX_REVIEW_PHP
ln -- "$partial" "$report"
printf 'Customer review saved to %s\n' "$report"

<?php

declare(strict_types=1);

use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\StorageTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Disk\ProxyType\Common;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\File\Internal\FileDuplicateTable;
use Bitrix\Main\File\Internal\FileHashTable;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;

const LOOKUP_HEADER = [
    'sha256', 'bytes', 'physical_copies', 'device_inode', 'subdir', 'file_name',
    'file_id', 'db_bytes', 'module_id', 'disk_object_id', 'storage_id', 'reference_type',
    'version_id', 'deleted_type', 'lookup_status',
];
const PLAN_HEADER = [
    'decision', 'sha256', 'bytes', 'general_disk', 'keeper_id', 'file_ids',
    'estimated_extra_bytes', 'fingerprint', 'paths', 'reason',
];

final class GroupSkipped extends RuntimeException
{
}

function usage($stream): void
{
    fwrite($stream, <<<'HELP'
Usage:
  php bitrix_merge_duplicates.php storages SITE_ROOT
  php bitrix_merge_duplicates.php plan SITE_ROOT LOOKUP.tsv GENERAL_DISK_ID [MAX_GROUPS] > plan.tsv
  php bitrix_merge_duplicates.php check SITE_ROOT plan.tsv
  php bitrix_merge_duplicates.php apply SITE_ROOT plan.tsv BACKUP_DIRECTORY

Use the original TSV from lookup_duplicate_bitrix_ids.sh.
After reviewing the old paths and checking for direct URLs, change REVIEW to APPROVE
for the groups to merge. SKIP rows require separate investigation.
Test on a staging portal. Apply during maintenance with a consistent DB and upload backup.
Apply also saves one verified file and the previous mappings in BACKUP_DIRECTORY per group.

HELP
    );
}

function number(string $value): int
{
    if (!preg_match('/^[1-9][0-9]*$/D', $value) || (string) (int) $value !== $value) {
        throw new RuntimeException('Expected a positive integer.');
    }
    return (int) $value;
}

function tsvRows(string $path, array $columns): Generator
{
    $stream = fopen($path, 'rb');
    if ($stream === false) {
        throw new RuntimeException("Could not open {$path}.");
    }
    try {
        $header = fgets($stream);
        if ($header === false || explode("\t", rtrim($header, "\r\n")) !== $columns) {
            throw new RuntimeException("Unexpected TSV header in {$path}.");
        }
        $lineNumber = 1;
        while (($line = fgets($stream)) !== false) {
            $lineNumber++;
            $values = explode("\t", rtrim($line, "\r\n"));
            if (count($values) !== count($columns)) {
                throw new RuntimeException("Invalid TSV row {$lineNumber} in {$path}.");
            }
            yield array_combine($columns, $values);
        }
        if (!feof($stream)) {
            throw new RuntimeException("Could not finish reading {$path}.");
        }
    } finally {
        fclose($stream);
    }
}

function display(string $value): string
{
    return preg_replace_callback('/[\x00-\x1F\x7F]/', static function (array $match): string {
        return sprintf('\\x%02X', ord($match[0]));
    }, str_replace('\\', '\\\\', $value));
}

function validDigest(string $digest): void
{
    if (!preg_match('/^[0-9a-f]{64}$/D', $digest)) {
        throw new RuntimeException('Invalid SHA-256 in input.');
    }
}

function fileRows(array $ids): array
{
    $files = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $result = FileTable::getList([
            'select' => ['ID', 'SUBDIR', 'FILE_NAME', 'FILE_SIZE', 'HANDLER_ID'],
            'filter' => ['@ID' => $chunk],
        ]);
        while ($row = $result->fetch()) {
            $files[(int) $row['ID']] = $row;
        }
    }
    return $files;
}

function duplicateRows(array $ids): array
{
    $rows = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $result = FileDuplicateTable::getList([
            'select' => ['ORIGINAL_ID', 'DUPLICATE_ID', 'COUNTER', 'ORIGINAL_DELETED'],
            'filter' => [['LOGIC' => 'OR', '@ORIGINAL_ID' => $chunk, '@DUPLICATE_ID' => $chunk]],
        ]);
        while ($row = $result->fetch()) {
            $rows[$row['ORIGINAL_ID'] . ':' . $row['DUPLICATE_ID']] = $row;
        }
    }
    return $rows;
}

function metadata(array $ids, int $generalDisk): array
{
    $files = fileRows($ids);
    $blocked = [];
    foreach (duplicateRows($ids) as $row) {
        $blocked[(int) $row['ORIGINAL_ID']] = true;
        $blocked[(int) $row['DUPLICATE_ID']] = true;
    }

    $versionAge = $objectAge = $onGeneralDisk = $hashes = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $result = FileHashTable::getList([
            'select' => ['FILE_ID', 'FILE_SIZE', 'FILE_HASH'],
            'filter' => ['@FILE_ID' => $chunk],
        ]);
        while ($row = $result->fetch()) {
            $hashes[(int) $row['FILE_ID']] = $row;
        }

        $objects = ObjectTable::getList([
            'select' => ['ID', 'REAL_OBJECT_ID', 'FILE_ID', 'STORAGE_ID', 'CREATE_TIME'],
            'filter' => ['@FILE_ID' => $chunk, '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE],
        ]);
        $versions = VersionTable::getList([
            'select' => [
                'DISK_OBJECT_ID' => 'OBJECT_ID', 'REAL_OBJECT_ID' => 'OBJECT.REAL_OBJECT_ID',
                'FILE_ID', 'STORAGE_ID' => 'OBJECT.STORAGE_ID', 'CREATE_TIME',
            ],
            'filter' => ['@FILE_ID' => $chunk, '=OBJECT.DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE],
        ]);
        foreach ([false, true] as $isVersion) {
            $result = $isVersion ? $versions : $objects;
            while ($row = $result->fetch()) {
                $objectId = $isVersion ? $row['DISK_OBJECT_ID'] : $row['ID'];
                if ((int) $objectId !== (int) $row['REAL_OBJECT_ID'] || !$row['CREATE_TIME']) {
                    continue;
                }
                $id = (int) $row['FILE_ID'];
                $timestamp = $row['CREATE_TIME']->getTimestamp();
                if ($isVersion) {
                    $versionAge[$id] = min($versionAge[$id] ?? $timestamp, $timestamp);
                } else {
                    $objectAge[$id] = min($objectAge[$id] ?? $timestamp, $timestamp);
                }
                if ((int) $row['STORAGE_ID'] === $generalDisk) {
                    $onGeneralDisk[$id] = true;
                }
            }
        }
    }
    return [
        'files' => $files,
        'blocked' => $blocked,
        'age' => $versionAge + $objectAge,
        'general' => $onGeneralDisk,
        'hashes' => $hashes,
    ];
}

function uploadPath(string $upload, array $file): string
{
    $subdir = (string) $file['SUBDIR'];
    $name = (string) $file['FILE_NAME'];
    if ($name === '' || $name === '.' || $name === '..' || strpbrk($name, "/\\\0") !== false
        || strpos($subdir, '\\') !== false || strpos($subdir, "\0") !== false
        || ($subdir !== '' && preg_match('~(?:^|/)\.{1,2}(?:/|$)|^/|/$|//~', $subdir))) {
        throw new GroupSkipped('Unsafe upload path.');
    }
    return $upload . '/' . ($subdir === '' ? '' : $subdir . '/') . $name;
}

function currentStat(string $path): array
{
    clearstatcache(true, $path);
    if (realpath($path) !== $path || !is_file($path) || !is_readable($path)) {
        throw new GroupSkipped('Missing, unreadable, or symlinked upload path.');
    }
    $stat = stat($path);
    if ($stat === false || $stat['nlink'] !== 1) {
        throw new GroupSkipped('Missing file or hard-linked paths.');
    }
    return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime', 'mode', 'uid', 'gid']));
}

function prepareGroup(array $ids, int $bytes, string $upload, array $data): array
{
    $ranked = $general = $files = $inodes = [];
    sort($ids, SORT_NUMERIC);
    foreach ($ids as $id) {
        $row = $data['files'][$id] ?? null;
        if ($row === null || (int) $row['FILE_SIZE'] !== $bytes
            || !in_array((string) $row['HANDLER_ID'], ['', '0'], true)) {
            throw new GroupSkipped('Missing, resized, or non-local Bitrix file.');
        }
        if (isset($data['blocked'][$id])) {
            throw new GroupSkipped('Existing Bitrix duplicate relationship.');
        }
        $path = uploadPath($upload, $row);
        $stat = currentStat($path);
        if ($stat['size'] !== $bytes) {
            throw new GroupSkipped('Size on disk differs from lookup.');
        }
        $inode = $stat['dev'] . ':' . $stat['ino'];
        if (isset($inodes[$inode])) {
            throw new GroupSkipped('Multiple paths resolve to the same physical file.');
        }
        $inodes[$inode] = true;
        $files[$id] = ['row' => $row, 'path' => $path, 'stat' => $stat];
        $ranked[$id] = $data['age'][$id] ?? null;
        if (isset($data['general'][$id])) {
            $general[$id] = $ranked[$id];
        }
    }
    if (count(array_unique(array_column($files, 'path'))) !== count($ids)) {
        throw new GroupSkipped('Multiple Bitrix IDs already share a physical path.');
    }

    $preferred = $general ?: $ranked;
    if (count($preferred) > 1 && in_array(null, $preferred, true)) {
        throw new GroupSkipped('Some keeper candidates have no reliable Disk creation date.');
    }
    $keeper = array_key_first($preferred);
    foreach ($preferred as $id => $timestamp) {
        if ($timestamp < $preferred[$keeper]) {
            $keeper = $id;
        }
    }
    $nativeHash = $data['hashes'][$keeper] ?? null;
    if ($nativeHash === null || (int) $nativeHash['FILE_SIZE'] !== $bytes || !$nativeHash['FILE_HASH']) {
        throw new GroupSkipped('Preferred keeper has no matching Bitrix hash entry.');
    }
    foreach ($files as $file) {
        if ($file['row']['HANDLER_ID'] !== $files[$keeper]['row']['HANDLER_ID']) {
            throw new GroupSkipped('Different Bitrix storage handlers.');
        }
    }
    return [
        'files' => $files,
        'keeper' => $keeper,
        'reason' => $general ? 'General Disk' : 'Oldest recorded Disk date',
        'fingerprint' => hash('sha256', serialize([$files, $keeper, $nativeHash])),
    ];
}

function lookupBatches(string $path, int $limit): Generator
{
    $digest = '';
    $batch = [];
    $count = 0;
    foreach (tsvRows($path, LOOKUP_HEADER) as $row) {
        $next = $row['sha256'];
        validDigest($next);
        if ($next !== $digest) {
            if (strcmp($next, $digest) < 0) {
                throw new RuntimeException('Lookup TSV must be sorted by SHA-256.');
            }
            if (count($batch) >= 100 || $count >= $limit) {
                yield $batch;
                $batch = [];
                if ($count >= $limit) {
                    return;
                }
            }
            $count++;
            $digest = $next;
        }
        $batch[$digest][] = $row;
    }
    if ($batch) {
        yield $batch;
    }
}

function writeTsv(array $fields): void
{
    $line = implode("\t", $fields) . "\n";
    if (fwrite(STDOUT, $line) !== strlen($line)) {
        throw new RuntimeException('Could not write the plan.');
    }
}

function makePlan(string $lookup, int $generalDisk, string $upload, int $limit): void
{
    writeTsv(PLAN_HEADER);
    foreach (lookupBatches($lookup, $limit) as $batch) {
        $ids = [];
        foreach ($batch as $rows) {
            foreach ($rows as $row) {
                if ($row['file_id'] !== '') {
                    $ids[number($row['file_id'])] = true;
                }
            }
        }
        $data = metadata(array_keys($ids), $generalDisk);
        foreach ($batch as $digest => $rows) {
            $bytes = number($rows[0]['bytes']);
            $copies = number($rows[0]['physical_copies']);
            $groupIds = [];
            $paths = [];
            foreach ($rows as $row) {
                $path = '/' . ($row['subdir'] === '' ? '' : $row['subdir'] . '/') . $row['file_name'];
                $paths[$path] = $path . ($row['file_id'] === '' ? '' : " (ID {$row['file_id']})");
            }
            try {
                foreach ($rows as $row) {
                    if (!in_array($row['lookup_status'], ['MATCHED', 'NO_DISK_REFERENCE', 'NO_STORAGE_ID'], true)
                        || $row['bytes'] !== (string) $bytes || $row['db_bytes'] !== (string) $bytes
                        || $row['physical_copies'] !== (string) $copies) {
                        throw new GroupSkipped('Lookup has unresolved file rows or conflicting sizes.');
                    }
                    $id = number($row['file_id']);
                    $groupIds[$id] = true;
                }
                if (count($groupIds) !== $copies || $copies < 2) {
                    throw new GroupSkipped('Lookup does not map one ID to each physical copy.');
                }
                $group = prepareGroup(array_keys($groupIds), $bytes, $upload, $data);
                foreach ($rows as $row) {
                    $file = $group['files'][(int) $row['file_id']];
                    $stat = $file['stat'];
                    if (display((string) $file['row']['SUBDIR']) !== $row['subdir']
                        || display((string) $file['row']['FILE_NAME']) !== $row['file_name']
                        || $stat['dev'] . ':' . $stat['ino'] !== $row['device_inode']) {
                        throw new GroupSkipped('File path or inode changed since lookup.');
                    }
                }
                writeTsv([
                    'REVIEW', $digest, $bytes, $generalDisk, $group['keeper'],
                    implode(',', array_keys($group['files'])), ($copies - 1) * $bytes,
                    $group['fingerprint'], implode(' | ', $paths), $group['reason'],
                ]);
            } catch (GroupSkipped $error) {
                writeTsv(['SKIP', $digest, $bytes, $generalDisk, '', '', '', '',
                    implode(' | ', $paths), $error->getMessage()]);
            }
        }
    }
}

function checkPathOwners(array $files): void
{
    foreach (array_chunk($files, 100, true) as $chunk) {
        $paths = $names = $subdirs = [];
        foreach ($chunk as $id => $file) {
            $subdir = (string) $file['row']['SUBDIR'];
            $name = (string) $file['row']['FILE_NAME'];
            $paths[$subdir . "\0" . $name] = $id;
            $names[] = $name;
            $subdirs[] = $subdir;
        }
        $result = FileTable::getList([
            'select' => ['ID', 'SUBDIR', 'FILE_NAME'],
            'filter' => [
                '@FILE_NAME' => array_unique($names),
                ['LOGIC' => 'OR', '@SUBDIR' => array_unique($subdirs), '=SUBDIR' => null],
            ],
        ]);
        while ($row = $result->fetch()) {
            $path = (string) $row['SUBDIR'] . "\0" . (string) $row['FILE_NAME'];
            if (isset($paths[$path]) && (int) $row['ID'] !== $paths[$path]) {
                throw new GroupSkipped('Another Bitrix file points to a path in this group.');
            }
        }
    }
}

function saveBackup(string $backupRoot, string $digest, array $group): string
{
    $directory = $backupRoot . '/' . $digest;
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException("Cannot create a new recovery directory at {$directory}.");
    }
    $content = $directory . '/content';
    if (!copy($group['files'][$group['keeper']]['path'], $content) || hash_file('sha256', $content) !== $digest) {
        throw new RuntimeException("Cannot make a verified recovery copy in {$directory}.");
    }
    $before = ['sha256' => $digest, 'keeper' => $group['keeper'], 'files' => []];
    foreach ($group['files'] as $id => $file) {
        $before['files'][$id] = [
            'path_base64' => base64_encode($file['path']),
            'subdir_base64' => base64_encode((string) $file['row']['SUBDIR']),
            'name_base64' => base64_encode((string) $file['row']['FILE_NAME']),
            'stat' => $file['stat'],
            'bitrix_hash' => $file['native_hash'] ?? null,
        ];
        if (currentStat($file['path']) !== $file['stat']) {
            throw new GroupSkipped('File changed while preparing recovery copy.');
        }
    }
    saveJournal($directory . '/before.json', $before);
    return $directory;
}

function saveJournal(string $path, array $data): void
{
    $contents = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException("Could not save recovery journal {$path}.");
    }
}

function mergeGroup(array $group, string $directory): void
{
    $keeper = $group['keeper'];
    $files = $group['files'];
    $duplicates = array_values(array_diff(array_keys($files), [$keeper]));
    $nativeError = null;
    try {
        CFile::DeleteDuplicates($keeper, $duplicates);
    } catch (Throwable $error) {
        $nativeError = $error->getMessage();
    }
    $verification = [];
    $keeperIntact = false;
    $verificationError = null;
    try {
        $after = fileRows(array_keys($files));
        $references = duplicateRows($duplicates);
        foreach ($duplicates as $id) {
            clearstatcache(true, $files[$id]['path']);
            $row = $after[$id] ?? [];
            $samePath = isset($row['FILE_NAME'])
                && (string) $row['SUBDIR'] === (string) $files[$keeper]['row']['SUBDIR']
                && $row['FILE_NAME'] === $files[$keeper]['row']['FILE_NAME'];
            $verification[$id] = [
                'points_to_keeper' => $samePath,
                'tracked_by_bitrix' => isset($references["{$keeper}:{$id}"]),
                'old_path_removed' => !file_exists($files[$id]['path']) && !is_link($files[$id]['path']),
            ];
        }
        $keeperIntact = currentStat($files[$keeper]['path']) === $files[$keeper]['stat'];
    } catch (Throwable $error) {
        $verificationError = $error->getMessage();
    }
    saveJournal($directory . '/after.json', [
        'keeper_intact' => $keeperIntact,
        'native_error' => $nativeError,
        'verification_error' => $verificationError,
        'copies' => $verification,
    ]);
    $incomplete = !$keeperIntact || $nativeError !== null || $verificationError !== null;
    foreach ($verification as $entry) {
        $incomplete = $incomplete || in_array(false, $entry, true);
    }
    if ($incomplete) {
        throw new RuntimeException("Merge incomplete. See {$directory}/before.json and after.json.");
    }
}

function processPlan(string $plan, string $upload, ?string $backup): void
{
    $approved = 0;
    foreach (tsvRows($plan, PLAN_HEADER) as $row) {
        if ($row['decision'] !== 'APPROVE') {
            if (!in_array($row['decision'], ['REVIEW', 'SKIP'], true)) {
                throw new RuntimeException('Unknown decision in plan.');
            }
            continue;
        }
        $digest = $row['sha256'];
        validDigest($digest);
        $ids = array_map('number', explode(',', $row['file_ids']));
        if (count($ids) < 2 || count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Expected separate file IDs for an approved group.');
        }
        $disk = number($row['general_disk']);
        $data = metadata($ids, $disk);
        $group = prepareGroup($ids, number($row['bytes']), $upload, $data);
        if ($group['keeper'] !== number($row['keeper_id']) || $group['fingerprint'] !== $row['fingerprint']) {
            throw new GroupSkipped("The approved plan is stale for {$digest}.");
        }
        checkPathOwners($group['files']);
        foreach ($group['files'] as $id => &$file) {
            if (hash_file('sha256', $file['path']) !== $digest || currentStat($file['path']) !== $file['stat']) {
                throw new GroupSkipped("File {$id} no longer matches {$digest}.");
            }
            $file['native_hash'] = $data['hashes'][$id] ?? null;
        }
        unset($file);
        if ($backup !== null) {
            $directory = saveBackup($backup, $digest, $group);
            mergeGroup($group, $directory);
        }
        $approved++;
        printf("%s %s keeper=%d copies=%d\n", $backup === null ? 'Verified' : 'Merged', $digest,
            $group['keeper'], count($ids) - 1);
    }
    printf("Approved groups %s: %d\n", $backup === null ? 'verified' : 'merged', $approved);
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$mode = $argv[1] ?? '--help';
if (in_array($mode, ['--help', '-h'], true)) {
    usage(STDOUT);
    exit(0);
}
if (!(($mode === 'storages' && $argc === 3) || ($mode === 'plan' && in_array($argc, [5, 6], true))
    || ($mode === 'check' && $argc === 4) || ($mode === 'apply' && $argc === 5))) {
    usage(STDERR);
    exit(2);
}

try {
    $documentRoot = realpath($argv[2]);
    if ($documentRoot === false || !is_file($documentRoot . '/bitrix/modules/main/include/prolog_before.php')) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT = $documentRoot;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    require $documentRoot . '/bitrix/modules/main/include/prolog_before.php';
    if (!Loader::includeModule('disk') || !is_callable([CFile::class, 'DeleteDuplicates'])) {
        throw new RuntimeException('The Bitrix Disk module and CFile::DeleteDuplicates are required.');
    }

    if ($mode === 'storages') {
        $storages = StorageTable::getList(['select' => ['ID', 'NAME', 'ENTITY_TYPE'], 'order' => ['ID' => 'ASC']]);
        while ($row = $storages->fetch()) {
            if (ltrim((string) $row['ENTITY_TYPE'], '\\') === Common::class) {
                printf("%d\t%s\n", $row['ID'], display((string) $row['NAME']));
            }
        }
        exit(0);
    }

    $upload = realpath($documentRoot . '/' . Option::get('main', 'upload_dir', 'upload'));
    if ($upload === false || !is_dir($upload) || $upload === '/') {
        throw new RuntimeException('Bitrix upload directory is unavailable.');
    }
    if ($mode === 'plan') {
        $generalDisk = number($argv[4]);
        $storage = StorageTable::getById($generalDisk)->fetch();
        if (!$storage || ltrim((string) $storage['ENTITY_TYPE'], '\\') !== Common::class) {
            throw new RuntimeException('Choose a General Disk storage ID from the storages command.');
        }
        makePlan($argv[3], $generalDisk, $upload, isset($argv[5]) ? number($argv[5]) : PHP_INT_MAX);
    } elseif ($mode === 'check') {
        processPlan($argv[3], $upload, null);
    } else {
        $backup = realpath($argv[4]);
        if ($backup === false || !is_dir($backup) || !is_writable($backup)
            || $backup === $upload || strpos($backup, $upload . '/') === 0) {
            throw new RuntimeException('Provide a writable recovery directory outside Bitrix upload.');
        }
        $connection = Application::getConnection();
        $lock = 'bitrix_duplicate_merge_' . substr(hash('sha256', $upload), 0, 32);
        if (!$connection->lock($lock, 0)) {
            throw new RuntimeException('A duplicate merge is already running.');
        }
        try {
            processPlan($argv[3], $upload, $backup);
        } finally {
            $connection->unlock($lock);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

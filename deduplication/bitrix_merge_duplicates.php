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
const HASH_HEADER = ['status', 'sha256', 'bytes', 'keeper_id', 'md5', 'reason'];
const TEST_COPY_LIMIT = 500;

final class GroupSkipped extends RuntimeException
{
}

function usage($stream): void
{
    fwrite($stream, <<<'HELP'
Usage:
  php bitrix_merge_duplicates.php storages SITE_ROOT
  php bitrix_merge_duplicates.php settings SITE_ROOT
  php bitrix_merge_duplicates.php plan SITE_ROOT LOOKUP.tsv [GENERAL_DISK_ID [MAX_GROUPS]] > plan.tsv
  php bitrix_merge_duplicates.php plan-resume SITE_ROOT LOOKUP.tsv PLAN.tsv.partial
  php bitrix_merge_duplicates.php hash-preview SITE_ROOT LOOKUP.tsv [GENERAL_DISK_ID [MAX_GROUPS]]
  php bitrix_merge_duplicates.php hash-apply SITE_ROOT LOOKUP.tsv [GENERAL_DISK_ID [MAX_GROUPS]]
  php bitrix_merge_duplicates.php check SITE_ROOT plan.tsv
  php bitrix_merge_duplicates.php apply SITE_ROOT plan.tsv BACKUP_DIRECTORY
  php bitrix_merge_duplicates.php check-test SITE_ROOT plan.tsv
  php bitrix_merge_duplicates.php apply-test SITE_ROOT plan.tsv BACKUP_DIRECTORY

Use the lookup TSV created by 03-lookup-ids.php.
Hash preview and hash apply use the same keeper selection as plan.
Hash apply adds missing keeper hashes. Run plan again afterwards.
After reviewing the old paths and checking for direct URLs, change REVIEW to APPROVE
for the groups to merge. SKIP rows require separate investigation.
Test on a staging portal. Apply during maintenance with a consistent DB and upload backup.
Apply also saves one verified file and the previous mappings in BACKUP_DIRECTORY per group.
To resume apply, use the same plan and recovery directory. Verified completed groups are skipped.
Test modes accept up to 500 approved extra copies.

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

function generalDiskId(?string $provided = null): int
{
    if ($provided !== null) {
        $id = number($provided);
        $storage = StorageTable::getById($id)->fetch();
        if (!$storage || ltrim((string) $storage['ENTITY_TYPE'], '\\') !== Common::class) {
            throw new RuntimeException('Choose a General Disk storage ID from the storages command.');
        }
        return $id;
    }

    $siteId = defined('SITE_ID') ? (string) SITE_ID : '';
    $candidates = [];
    $storages = StorageTable::getList([
        'select' => ['ID', 'ENTITY_ID'],
        'filter' => [
            '@ENTITY_TYPE' => [Common::class, '\\' . Common::class],
            '%ENTITY_ID' => 'shared_files_',
        ],
    ]);
    while ($storage = $storages->fetch()) {
        $entityId = (string) $storage['ENTITY_ID'];
        if (strpos($entityId, 'shared_files_') !== 0) {
            continue;
        }
        $id = number((string) $storage['ID']);
        if ($siteId !== '' && $entityId === 'shared_files_' . $siteId) {
            return $id;
        }
        $candidates[] = $id;
    }
    if (count($candidates) === 1) {
        return $candidates[0];
    }
    throw new RuntimeException('Could not identify General Disk automatically. Use storages and pass its ID.');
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

function prepareGroup(array $ids, int $bytes, string $upload, array $data, bool $requireHash = true): array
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
    if ($requireHash && ($nativeHash === null || (int) $nativeHash['FILE_SIZE'] !== $bytes || !$nativeHash['FILE_HASH'])) {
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
        'native_hash' => $nativeHash,
        'fingerprint' => hash('sha256', serialize([$files, $keeper, $nativeHash])),
    ];
}

function lookupGroups(string $path): Generator
{
    $digest = '';
    $rows = [];
    foreach (tsvRows($path, LOOKUP_HEADER) as $row) {
        $next = $row['sha256'];
        validDigest($next);
        if ($next !== $digest) {
            if (strcmp($next, $digest) < 0) {
                throw new RuntimeException('Lookup TSV must be sorted by SHA-256.');
            }
            if ($rows) {
                yield $digest => $rows;
                $rows = [];
            }
            $digest = $next;
        }
        $rows[] = $row;
    }
    if ($rows) {
        yield $digest => $rows;
    }
}

function lookupBatches(Generator $groups, int $limit): Generator
{
    $batch = [];
    $count = 0;
    while ($groups->valid()) {
        $batch[$groups->key()] = $groups->current();
        $count++;
        if (count($batch) === 100 || $count === $limit) {
            yield $batch;
            if ($count === $limit) {
                return;
            }
            $batch = [];
        }
        $groups->next();
    }
    if ($batch) {
        yield $batch;
    }
}

function writeTsv(array $fields, $stream = STDOUT): void
{
    $line = implode("\t", $fields) . "\n";
    if (fwrite($stream, $line) !== strlen($line)) {
        throw new RuntimeException('Could not write the plan.');
    }
}

function lookupGroupPaths(array $rows): string
{
    $paths = [];
    foreach ($rows as $row) {
        $path = '/' . ($row['subdir'] === '' ? '' : $row['subdir'] . '/') . $row['file_name'];
        $paths[$path] = $path . ($row['file_id'] === '' ? '' : " (ID {$row['file_id']})");
    }
    return implode(' | ', $paths);
}

function keeperHashRow(array $group, string $digest, int $bytes, string $upload, bool $apply): array
{
    $keeper = $group['keeper'];
    $nativeHash = $group['native_hash'];
    if ($nativeHash !== null) {
        if ((int) $nativeHash['FILE_SIZE'] !== $bytes || !$nativeHash['FILE_HASH']) {
            throw new GroupSkipped('Existing keeper hash has missing data or a conflicting size.');
        }
        return ['already-indexed', $digest, $bytes, $keeper, $nativeHash['FILE_HASH'], $group['reason']];
    }

    checkPathOwners($group['files']);
    $expected = $group['files'][$keeper];
    $file = findFiles(['=ID' => $keeper], 1)->fetch();
    if (!$file || array_replace($file, $expected['row']) !== $file
        || currentStat($expected['path']) !== $expected['stat']) {
        throw new GroupSkipped('Keeper changed during hash preparation.');
    }
    [$status, $hash] = indexFile($file, $upload, $apply, $digest);
    return [$status, $digest, $bytes, $keeper, $hash, $group['reason']];
}

function makePlan(Generator $groups, int $generalDisk, string $upload, int $limit, string $mode = 'plan',
    $output = STDOUT, bool $writeHeader = true): void
{
    $hashMode = $mode !== 'plan';
    if ($writeHeader) {
        writeTsv($hashMode ? HASH_HEADER : PLAN_HEADER, $output);
    }
    foreach (lookupBatches($groups, $limit) as $batch) {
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
            $paths = lookupGroupPaths($rows);
            $keeper = '';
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
                $group = prepareGroup(array_keys($groupIds), $bytes, $upload, $data, !$hashMode);
                $keeper = $group['keeper'];
                foreach ($rows as $row) {
                    $file = $group['files'][(int) $row['file_id']];
                    $stat = $file['stat'];
                    if (display((string) $file['row']['SUBDIR']) !== $row['subdir']
                        || display((string) $file['row']['FILE_NAME']) !== $row['file_name']
                        || $stat['dev'] . ':' . $stat['ino'] !== $row['device_inode']) {
                        throw new GroupSkipped('File path or inode changed since lookup.');
                    }
                }
                if ($hashMode) {
                    writeTsv(keeperHashRow($group, $digest, $bytes, $upload, $mode === 'hash-apply'), $output);
                    continue;
                }
                writeTsv([
                    'REVIEW', $digest, $bytes, $generalDisk, $group['keeper'],
                    implode(',', array_keys($group['files'])), ($copies - 1) * $bytes,
                    $group['fingerprint'], $paths, $group['reason'],
                ], $output);
            } catch (GroupSkipped $error) {
                writeTsv($hashMode
                    ? ['skip', $digest, $bytes, $keeper, '', $error->getMessage()]
                    : ['SKIP', $digest, $bytes, $generalDisk, '', '', '', '',
                        $paths, $error->getMessage()], $output);
            }
        }
    }
}

function resumeKeeperPlan(string $lookup, string $partial, int $generalDisk, string $upload): void
{
    $lookup = realpath($lookup);
    if ($lookup === false) {
        throw new RuntimeException('The Step 03 lookup is missing.');
    }
    if (is_link($partial) || (file_exists($partial) && (!is_file($partial) || stat($partial)['nlink'] !== 1))) {
        throw new RuntimeException("Unexpected partial keeper plan at {$partial}.");
    }
    umask(0077);
    $stream = fopen($partial, 'c+b');
    if ($stream === false) {
        throw new RuntimeException("Could not open the partial keeper plan at {$partial}.");
    }
    try {
        if (!flock($stream, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('The partial keeper plan is already in use.');
        }
        $lookupStat = currentStat($lookup);
        $digest = hash_file('sha256', $lookup);
        if ($digest === false) {
            throw new RuntimeException('Could not hash the Step 03 lookup.');
        }
        $input = ['lookup_sha256' => $digest, 'general_disk' => $generalDisk, 'upload' => $upload];
        $marker = $partial . '.input.json';
        $savedInput = file_exists($marker) || is_link($marker);
        if ($savedInput && readJournal($marker) !== $input) {
            throw new RuntimeException('Keeper-plan checkpoint inputs changed. Use the original Step 03 lookup.');
        }

        $groups = lookupGroups($lookup);
        $offset = $retained = 0;
        $header = fgets($stream);
        if ($header !== false && substr($header, -1) === "\n") {
            if (explode("\t", rtrim($header, "\r\n")) !== PLAN_HEADER) {
                throw new RuntimeException("Unexpected TSV header in {$partial}.");
            }
            $offset = strlen($header);
            while (($line = fgets($stream)) !== false && substr($line, -1) === "\n") {
                $row = explode("\t", rtrim($line, "\r\n"));
                if (count($row) !== count(PLAN_HEADER) || !in_array($row[0], ['REVIEW', 'SKIP'], true)
                    || !$groups->valid() || $row[1] !== $groups->key() || $row[2] !== $groups->current()[0]['bytes']
                    || $row[3] !== (string) $generalDisk || $row[8] !== lookupGroupPaths($groups->current())) {
                    throw new RuntimeException(sprintf('Partial keeper plan row %d does not match the Step 03 lookup.',
                        $retained + 2));
                }
                $offset += strlen($line);
                $retained++;
                $groups->next();
            }
        }
        if (!feof($stream)) {
            throw new RuntimeException("Could not finish reading the partial keeper plan at {$partial}.");
        }
        if (!$savedInput) {
            saveJournal($marker, $input);
        }
        // A stop during a write can leave one incomplete line at the end of the file.
        if ((ftell($stream) !== $offset && !ftruncate($stream, $offset)) || fseek($stream, $offset) !== 0) {
            throw new RuntimeException("Could not position the partial keeper plan at {$partial}.");
        }
        if ($offset === 0) {
            writeTsv(PLAN_HEADER, $stream);
        }
        if ($retained > 0) {
            fprintf(STDERR, "Resuming keeper plan after %d completed groups.\n", $retained);
        }
        makePlan($groups, $generalDisk, $upload, PHP_INT_MAX, 'plan', $stream, false);
        if (!fflush($stream) || currentStat($lookup) !== $lookupStat) {
            throw new RuntimeException('Could not finalize the keeper plan from an unchanged Step 03 lookup.');
        }
    } finally {
        fclose($stream);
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

function saveBackup(string $backupRoot, array $row, array $group): string
{
    $digest = $row['sha256'];
    $directory = $backupRoot . '/' . $digest;
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException("Cannot create a new recovery directory at {$directory}.");
    }
    $content = $directory . '/content';
    if (!copy($group['files'][$group['keeper']]['path'], $content) || hash_file('sha256', $content) !== $digest) {
        throw new RuntimeException("Cannot make a verified recovery copy in {$directory}.");
    }
    $before = [
        'sha256' => $digest,
        'fingerprint' => $row['fingerprint'],
        'keeper' => $group['keeper'],
        'files' => [],
    ];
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
    $partial = $path . '.partial';
    if (file_put_contents($partial, $contents) !== strlen($contents) || !rename($partial, $path)) {
        throw new RuntimeException("Could not save recovery journal {$path}.");
    }
}

function readJournal(string $path): array
{
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException("Incomplete merge checkpoint. Inspect the recovery files at " . dirname($path) . '.');
    }
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function pendingGroups(iterable $groups, string $upload, string $recovery): Generator
{
    foreach ($groups as [$row, $ids]) {
        $digest = $row['sha256'];
        $directory = $recovery . '/' . $digest;
        if (!file_exists($directory) && !is_link($directory)) {
            yield [$row, $ids];
            continue;
        }
        if (!is_dir($directory) || is_link($directory)) {
            throw new RuntimeException("Unexpected merge checkpoint at {$directory}.");
        }
        $before = readJournal($directory . '/before.json');
        $after = readJournal($directory . '/after.json');
        $keeper = number($row['keeper_id']);
        $original = $before['files'] ?? [];
        sort($ids, SORT_NUMERIC);
        $savedIds = array_keys($original);
        sort($savedIds, SORT_NUMERIC);
        if (($before['sha256'] ?? '') !== $digest || ($before['keeper'] ?? null) !== $keeper
            || ($before['fingerprint'] ?? $row['fingerprint']) !== $row['fingerprint'] || $savedIds !== $ids
            || ($after['keeper_intact'] ?? false) !== true
            || !array_key_exists('native_error', $after) || $after['native_error'] !== null
            || !array_key_exists('verification_error', $after) || $after['verification_error'] !== null) {
            throw new RuntimeException("Unverified merge checkpoint at {$directory}. Inspect before retrying.");
        }
        foreach ($ids as $id) {
            $file = $original[$id];
            $path = uploadPath($upload, [
                'SUBDIR' => base64_decode($file['subdir_base64'], true),
                'FILE_NAME' => base64_decode($file['name_base64'], true),
            ]);
            if (base64_encode($path) !== $file['path_base64']) {
                throw new RuntimeException("Merge checkpoint belongs to a different upload directory: {$directory}.");
            }
            if ($id === $keeper) {
                if (currentStat($path) !== $file['stat'] || hash_file('sha256', $path) !== $digest) {
                    throw new RuntimeException("Saved keeper changed: {$path}.");
                }
                continue;
            }
            $verification = $after['copies'][$id] ?? [];
            clearstatcache(true, $path);
            if (($verification['points_to_keeper'] ?? false) !== true
                || ($verification['tracked_by_bitrix'] ?? false) !== true
                || ($verification['old_path_removed'] ?? false) !== true
                || file_exists($path) || is_link($path)) {
                throw new RuntimeException("Incomplete merge checkpoint at {$directory}. Inspect before retrying.");
            }
        }
        printf("Already verified: %s keeper=%d copies=%d\n", $digest, $keeper, count($ids) - 1);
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

function approvedGroups(string $plan): Generator
{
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
        yield [$row, $ids];
    }
}

function testGroups(string $plan): array
{
    $groups = $seenIds = $seenDigests = [];
    $copies = 0;
    foreach (approvedGroups($plan) as [$row, $ids]) {
        $digest = $row['sha256'];
        if (isset($seenDigests[$digest])) {
            throw new RuntimeException("Duplicate group in the test plan: {$digest}.");
        }
        $seenDigests[$digest] = true;
        $copies += count($ids) - 1;
        if ($copies > TEST_COPY_LIMIT) {
            throw new RuntimeException('The test plan exceeds ' . TEST_COPY_LIMIT . ' extra copies.');
        }
        foreach ($ids as $id) {
            if (isset($seenIds[$id])) {
                throw new RuntimeException("Bitrix file ID {$id} is in more than one test group.");
            }
            $seenIds[$id] = true;
        }
        $groups[] = [$row, $ids];
    }
    if (!$groups) {
        throw new RuntimeException('The test plan has no APPROVE rows.');
    }
    return $groups;
}

function verifyApprovedGroup(array $row, array $ids, string $upload): array
{
    $digest = $row['sha256'];
    $data = metadata($ids, number($row['general_disk']));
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
    return $group;
}

function processPlan(iterable $groups, string $upload, ?string $backup): void
{
    $approved = 0;
    foreach ($groups as [$row, $ids]) {
        $digest = $row['sha256'];
        $group = verifyApprovedGroup($row, $ids, $upload);
        if ($backup !== null) {
            $directory = saveBackup($backup, $row, $group);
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
$lookupMode = in_array($mode, ['plan', 'hash-preview', 'hash-apply'], true);
if (!((in_array($mode, ['storages', 'settings'], true) && $argc === 3)
    || ($lookupMode && in_array($argc, [4, 5, 6], true))
    || ($mode === 'plan-resume' && $argc === 5)
    || (in_array($mode, ['check', 'check-test'], true) && $argc === 4)
    || (in_array($mode, ['apply', 'apply-test'], true) && $argc === 5))) {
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
    // This entry point is CLI-only. Use the same startup mode as Bitrix cron scripts.
    define('NOT_CHECK_PERMISSIONS', true);
    $startupFinished = false;
    register_shutdown_function(static function () use (&$startupFinished): void {
        if (!$startupFinished) {
            fwrite(STDERR, "Bitrix stopped during CLI startup before the command could run.\n");
            exit(1);
        }
    });
    // Buffer local hook output while Bitrix starts its session.
    $previousBufferLevel = ob_get_level();
    $startupRenderedPage = false;
    ob_start(static function (string $output) use (&$startupRenderedPage): string {
        if (preg_match('/<!doctype\s+html\b|<html[\s>]/i', $output)) {
            $startupRenderedPage = true;
        } elseif (trim(str_replace("\xEF\xBB\xBF", '', $output)) !== '') {
            fwrite(STDERR, $output);
        }
        return '';
    });
    try {
        require $documentRoot . '/bitrix/modules/main/include/prolog_before.php';
        $hasDisk = Loader::includeModule('disk');
    } finally {
        $startupFinished = true;
        while (ob_get_level() > $previousBufferLevel) {
            if (!ob_end_flush()) {
                break;
            }
        }
    }
    if ($startupRenderedPage) {
        throw new RuntimeException('Bitrix returned a browser page during CLI startup.');
    }
    if (!$hasDisk || !is_callable([CFile::class, 'DeleteDuplicates'])) {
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
    if ($mode === 'settings') {
        $connection = Application::getConnection();
        $database = (string) $connection->getDatabase();
        $host = (string) $connection->getHost();
        if ($database === '' || strpbrk($upload . $database . $host, "\t\r\n") !== false) {
            throw new RuntimeException('Use explicit preview arguments for this portal configuration.');
        }
        writeTsv([$upload, generalDiskId(), $database, $host !== '' ? $host : 'localhost']);
    } elseif ($mode === 'plan-resume') {
        resumeKeeperPlan($argv[3], $argv[4], generalDiskId(), $upload);
    } elseif ($lookupMode) {
        if ($mode !== 'plan') {
            require_once __DIR__ . '/bitrix_backfill_file_hashes.php';
        }
        makePlan(lookupGroups($argv[3]), generalDiskId($argv[4] ?? null), $upload,
            isset($argv[5]) ? number($argv[5]) : PHP_INT_MAX, $mode);
    } elseif ($mode === 'check' || $mode === 'check-test') {
        $groups = $mode === 'check-test' ? testGroups($argv[3]) : approvedGroups($argv[3]);
        processPlan($groups, $upload, null);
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
            $groups = $mode === 'apply-test' ? testGroups($argv[3]) : approvedGroups($argv[3]);
            $groups = pendingGroups($groups, $upload, $backup);
            if ($mode === 'apply-test') {
                $groups = iterator_to_array($groups, false);
                processPlan($groups, $upload, null);
            }
            processPlan($groups, $upload, $backup);
        } finally {
            $connection->unlock($lock);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

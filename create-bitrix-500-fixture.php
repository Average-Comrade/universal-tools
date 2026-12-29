<?php

declare(strict_types=1);

use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Internals\TaskTable;

const DUPLICATE_SETS = [
    'A' => ['folder' => 'Set A - 350 identical', 'shares' => [88, 88, 87, 87], 'group' => 'group-001'],
    'B' => ['folder' => 'Set B - 50 identical', 'shares' => [12, 12, 13, 13], 'group' => 'group-002'],
    'U' => ['folder' => '100 unique files', 'shares' => [25, 25, 25, 25], 'group' => null],
];
const FIXTURE_TOPICS = ['Showroom Setup', 'Warehouse Move', 'Supplier Review', 'Customer Onboarding', 'Product Launch'];
const FIXTURE_DOCUMENTS = ['Project Brief', 'Meeting Notes', 'Delivery Schedule', 'Budget Draft', 'Equipment Checklist'];

function diskErrors(Folder $folder): string
{
    return implode(' ', array_map(static function ($error): string {
        return $error->getMessage();
    }, $folder->getErrors()));
}

function activeChildren(Folder $folder): array
{
    $children = [];
    $result = ObjectTable::getList([
        'select' => ['ID', 'NAME', 'FILE_ID', 'TYPE'],
        'filter' => [
            '=PARENT_ID' => (int) $folder->getId(),
            '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
        ],
    ]);
    while ($row = $result->fetch()) {
        $children[$row['NAME']] = $row;
    }
    return $children;
}

function fixtureFolder(Folder $parent, string $name, int $userId): Folder
{
    $existing = activeChildren($parent)[$name] ?? null;
    if ($existing && (int) $existing['TYPE'] !== ObjectTable::TYPE_FOLDER) {
        throw new RuntimeException("A file already uses the folder name {$name}.");
    }
    $folder = $existing ? Folder::loadById((int) $existing['ID'])
        : $parent->addSubFolder(['NAME' => $name, 'CREATED_BY' => $userId]);
    if (!$folder) {
        throw new RuntimeException("Could not open or create {$name}. " . diskErrors($parent));
    }
    requireWriteAccess($folder, $userId);
    return $folder;
}

function requireWriteAccess(Folder $folder, int $userId): void
{
    $context = $folder->getStorage()->getSecurityContext($userId);
    if (!$folder->canAdd($context)) {
        throw new RuntimeException("User {$userId} cannot add items to Disk folder {$folder->getId()}.");
    }
}

function fixtureFile(int $id, string $upload, string $content): array
{
    $row = FileTable::getById($id)->fetch();
    if (!$row || !in_array((string) $row['HANDLER_ID'], ['', '0'], true)) {
        throw new RuntimeException("Bitrix file {$id} is not stored under the local upload directory.");
    }
    $relative = ltrim(trim((string) $row['SUBDIR'], '/') . '/' . $row['FILE_NAME'], '/');
    $path = $upload . '/' . $relative;
    clearstatcache(true, $path);
    if (realpath($path) !== $path || !is_file($path) || (int) $row['FILE_SIZE'] !== strlen($content)
        || file_get_contents($path) !== $content) {
        throw new RuntimeException("Bitrix file {$id} does not match the fixture content.");
    }
    $stat = stat($path);
    if ($stat === false || $stat['nlink'] !== 1) {
        throw new RuntimeException("Bitrix file {$id} does not have a separate physical copy.");
    }
    return ['path' => $relative, 'inode' => $stat['dev'] . ':' . $stat['ino']];
}

function uploadFixtureFile(Folder $folder, string $name, string $content, string $temp, int $userId): array
{
    if (file_put_contents($temp, $content) !== strlen($content)) {
        throw new RuntimeException("Could not write temporary content for {$name}.");
    }
    clearstatcache(true, $temp);
    $data = CFile::MakeFileArray($temp);
    $data['name'] = $name;
    $data['type'] = 'text/plain';
    $file = $folder->uploadFile($data, ['NAME' => $name, 'CREATED_BY' => $userId]);
    if (!$file) {
        throw new RuntimeException("Could not upload {$name}. " . diskErrors($folder));
    }
    return [(int) $file->getFileId(), (int) $file->getId()];
}

function copyFixtureFile(Folder $folder, string $name, string $content, int $seedId, int $userId,
    string $upload, int $batchFolderId, array $usedInodes): array
{
    // An explicit new path makes a physical copy even when upload deduplication is enabled.
    $destination = "disk/dedup-fixture-500-{$batchFolderId}/" . bin2hex(random_bytes(8)) . '-' . $name;
    $id = (int) CFile::CopyFile($seedId, true, $destination);
    if ($id < 1) {
        throw new RuntimeException("Could not make a physical copy for {$name}.");
    }
    $copy = fixtureFile($id, $upload, $content);
    if ($copy['path'] !== $destination || isset($usedInodes[$copy['inode']])) {
        throw new RuntimeException("Bitrix did not create an independent copy for {$name} (file ID {$id}).");
    }
    try {
        $file = $folder->addFile([
            'NAME' => $name, 'FILE_ID' => $id, 'SIZE' => strlen($content), 'CREATED_BY' => $userId,
        ]);
        if (!$file) {
            throw new RuntimeException("Could not create Disk item {$name}. " . diskErrors($folder));
        }
    } catch (Throwable $error) {
        $linked = ObjectTable::getList(['select' => ['ID'], 'filter' => ['=FILE_ID' => $id], 'limit' => 1])->fetch();
        if (!$linked) {
            CFile::Delete($id);
        }
        throw $error;
    }
    return [$id, (int) $file->getId()];
}

function fixtureName(string $prefix, int $index): string
{
    $topic = FIXTURE_TOPICS[($index - 1) % count(FIXTURE_TOPICS)];
    $document = FIXTURE_DOCUMENTS[intdiv($index - 1, count(FIXTURE_TOPICS)) % count(FIXTURE_DOCUMENTS)];
    $label = $prefix === 'U' ? 'Unique' : "Set {$prefix}";
    return sprintf('%s - %s - %s %03d.txt', $topic, $document, $label, $index);
}

function buildFixture(array $disks, int $userId, string $batch, string $upload, string $temp): array
{
    $manifest = ["group\tfile_id\tbytes\tupload_sha256"];
    $inodes = $seeds = $folderIds = [];
    $attachments = ['tasks' => [], 'crm' => []];
    $created = $reused = 0;
    foreach ($disks as $disk) {
        $folderIds[] = (int) $disk->getId();
    }
    $locations = [
        ['name' => 'general', 'folder' => $disks[0]],
        ['name' => 'personal', 'folder' => $disks[1]],
        ['name' => 'tasks', 'folder' => fixtureFolder($disks[1], 'Task attachment files', $userId)],
        ['name' => 'crm', 'folder' => fixtureFolder($disks[1], 'CRM attachment files', $userId)],
    ];
    foreach ($locations as $side => $location) {
        $generalBatchId = $folderIds[0];
        foreach (DUPLICATE_SETS as $prefix => $set) {
            $folder = fixtureFolder($location['folder'], $set['folder'], $userId);
            $existing = activeChildren($folder);
            $start = array_sum(array_slice($set['shares'], 0, $side)) + 1;
            $end = $start + $set['shares'][$side] - 1;
            for ($i = $start; $i <= $end; $i++) {
                $name = fixtureName($prefix, $i);
                $variant = $set['group'] === null ? sprintf('Unique file %03d', $i) : "Identical set {$prefix}";
                $content = "Bitrix deduplication test\nBatch: {$batch}\nDisk fixture: {$generalBatchId}\n{$variant}\n";

                if (isset($existing[$name])) {
                    if ((int) $existing[$name]['TYPE'] !== ObjectTable::TYPE_FILE) {
                        throw new RuntimeException("A folder already uses the filename {$name}.");
                    }
                    $id = (int) $existing[$name]['FILE_ID'];
                    $objectId = (int) $existing[$name]['ID'];
                    $reused++;
                } elseif (isset($seeds[$prefix])) {
                    [$id, $objectId] = copyFixtureFile($folder, $name, $content, $seeds[$prefix], $userId,
                        $upload, $generalBatchId, $inodes);
                    $created++;
                } else {
                    [$id, $objectId] = uploadFixtureFile($folder, $name, $content, $temp, $userId);
                    $created++;
                }

                $file = fixtureFile($id, $upload, $content);
                if (isset($inodes[$file['inode']])) {
                    throw new RuntimeException("{$name} shares its physical copy with {$inodes[$file['inode']]}. Use a new batch name to create another fixture.");
                }
                $inodes[$file['inode']] = $name;
                if ($set['group'] !== null) {
                    $seeds[$prefix] = $seeds[$prefix] ?? $id;
                }
                $group = $set['group'] ?? sprintf('control-%03d', $i);
                $manifest[] = implode("\t", [$group, $id, strlen($content), hash('sha256', $content)]);
                if (isset($attachments[$location['name']])) {
                    $attachments[$location['name']][] = $objectId;
                }
            }
        }
    }

    return [$manifest, $folderIds, $attachments, $created, $reused, count($inodes)];
}

function taskFileIds(array $attachmentIds): array
{
    $files = [];
    foreach ($attachmentIds as $attachmentId) {
        $attachment = AttachedObject::loadById((int) $attachmentId);
        $file = $attachment ? $attachment->getObject() : null;
        if ($file) {
            $files[] = (int) $file->getId();
        }
    }
    return $files;
}

function fixtureTask(string $title, int $userId, array $objectIds): int
{
    $matches = TaskTable::getList([
        'select' => ['ID'],
        'filter' => ['=TITLE' => $title, '=CREATED_BY' => $userId, '=RESPONSIBLE_ID' => $userId],
        'limit' => 2,
    ]);
    $row = $matches->fetch();
    if ($row && $matches->fetch()) {
        throw new RuntimeException("Multiple tasks match {$title}.");
    }

    if ($row) {
        $task = new CTaskItem((int) $row['ID'], $userId);
    } else {
        $task = CTaskItem::add([
            'TITLE' => $title,
            'DESCRIPTION' => 'Test task for checking duplicate-file attachments.',
            'CREATED_BY' => $userId,
            'RESPONSIBLE_ID' => $userId,
        ], $userId);
    }

    $taskId = (int) $task->getId();
    $attached = (array) ($task->getData(false)['UF_TASK_WEBDAV_FILES'] ?? []);
    $missing = array_diff($objectIds, taskFileIds($attached));
    if ($missing) {
        $newLinks = array_map(static function (int $id): string {
            return 'n' . $id;
        }, $missing);
        $task->update(['UF_TASK_WEBDAV_FILES' => array_merge($attached, $newLinks)]);
    }
    $task = new CTaskItem($taskId, $userId);
    $saved = (array) ($task->getData(false)['UF_TASK_WEBDAV_FILES'] ?? []);
    if (array_diff($objectIds, taskFileIds($saved))) {
        throw new RuntimeException("Bitrix did not save all the attachments on task #{$taskId}.");
    }
    return $taskId;
}

function fixtureDeal(Factory $factory, string $title, int $userId): int
{
    $matches = $factory->getItems([
        'select' => ['ID'],
        'filter' => ['=TITLE' => $title, '=ASSIGNED_BY_ID' => $userId],
        'limit' => 2,
    ]);
    if (count($matches) > 1) {
        throw new RuntimeException("Multiple deals match {$title}.");
    }
    if ($matches) {
        return (int) reset($matches)->getId();
    }

    $item = $factory->createItem();
    $item->setTitle($title);
    $item->setAssignedById($userId);
    $context = new Context();
    $context->setUserId($userId);
    $operation = $factory->getAddOperation($item, $context);
    $operation->disableAutomation();
    $operation->disableBizProc();
    $result = $operation->launch();
    if (!$result->isSuccess()) {
        throw new RuntimeException("Could not create {$title}. " . implode(' ', $result->getErrorMessages()));
    }
    return (int) $item->getId();
}

function crmFileIds(array $activity): array
{
    CCrmActivity::PrepareStorageElementIDs($activity);
    $ids = (array) $activity['STORAGE_ELEMENT_IDS'];
    if ($ids && (int) $activity['STORAGE_TYPE_ID'] !== StorageType::Disk) {
        throw new RuntimeException("CRM activity #{$activity['ID']} already has files in a different storage type.");
    }
    return array_map('intval', $ids);
}

function fixtureCrmActivity(int $dealId, string $batch, int $userId, array $objectIds): int
{
    $subject = "{$batch} - Document review";
    $binding = ['OWNER_TYPE_ID' => CCrmOwnerType::Deal, 'OWNER_ID' => $dealId];
    $matches = CCrmActivity::GetList(
        ['ID' => 'ASC'],
        [
            '=OWNER_TYPE_ID' => CCrmOwnerType::Deal,
            '=OWNER_ID' => $dealId,
            '=SUBJECT' => $subject,
            '=PROVIDER_ID' => 'CRM_TODO',
            'CHECK_PERMISSIONS' => 'N',
        ],
        false,
        ['nTopCount' => 2],
        ['ID', 'STORAGE_TYPE_ID', 'STORAGE_ELEMENT_IDS']
    );
    $row = $matches->Fetch();
    if ($row && $matches->Fetch()) {
        throw new RuntimeException("Multiple document reviews match deal #{$dealId}.");
    }

    $options = ['CURRENT_USER' => $userId, 'REGISTER_SONET_EVENT' => false, 'SKIP_CALENDAR_EVENT' => true];
    if ($row) {
        $activityId = (int) $row['ID'];
        $existing = crmFileIds($row);
        $missing = array_diff($objectIds, $existing);
        if ($missing && !CCrmActivity::Update($activityId, [
            'STORAGE_TYPE_ID' => StorageType::Disk,
            'STORAGE_ELEMENT_IDS' => array_merge($existing, $missing),
        ], false, true, $options)) {
            throw new RuntimeException("Could not update CRM activity #{$activityId}. " . CCrmActivity::GetLastErrorMessage());
        }
    } else {
        $now = ConvertTimeStamp(time(), 'FULL');
        $fields = $binding + [
            'BINDINGS' => [$binding],
            'TYPE_ID' => CCrmActivityType::Provider,
            'PROVIDER_ID' => 'CRM_TODO',
            'PROVIDER_TYPE_ID' => 'TODO',
            'SUBJECT' => $subject,
            'DESCRIPTION' => 'Test activity for checking duplicate-file attachments.',
            'DESCRIPTION_TYPE' => CCrmContentType::PlainText,
            'RESPONSIBLE_ID' => $userId,
            'AUTHOR_ID' => $userId,
            'START_TIME' => $now,
            'END_TIME' => $now,
            'COMPLETED' => 'Y',
            'STORAGE_TYPE_ID' => StorageType::Disk,
            'STORAGE_ELEMENT_IDS' => $objectIds,
        ];
        $activityId = (int) CCrmActivity::Add($fields, false, true, $options);
        if ($activityId <= 0) {
            throw new RuntimeException("Could not attach the files to deal #{$dealId}. " . CCrmActivity::GetLastErrorMessage());
        }
    }

    $saved = CCrmActivity::GetByID($activityId, false);
    if (!$saved || array_diff($objectIds, crmFileIds($saved))) {
        throw new RuntimeException("Bitrix did not save all the files on CRM activity #{$activityId}.");
    }
    return $activityId;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc < 2 || $argc > 5 || in_array($argv[1], ['-h', '--help'], true)) {
    fwrite(STDOUT, "Usage: php create-bitrix-500-fixture.php SITE_ROOT [USER_ID [BATCH_NAME [GENERAL_DISK_CODE]]]\n");
    exit(isset($argv[1]) && in_array($argv[1], ['-h', '--help'], true) ? 0 : 2);
}

try {
    $DOCUMENT_ROOT = realpath($argv[1]);
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if ($DOCUMENT_ROOT === false || !is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $userId = filter_var($argv[2] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $batch = $argv[3] ?? 'DEDUP-500-TEST';
    if ($userId === false || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $batch)) {
        throw new RuntimeException('Use a positive user ID and a batch name made of letters, numbers, dashes, or underscores.');
    }

    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    $startupFinished = false;
    register_shutdown_function(static function () use (&$startupFinished): void {
        if (!$startupFinished) {
            fwrite(STDERR, "Bitrix stopped before the fixture could start.\n");
            exit(1);
        }
    });
    $bufferLevel = ob_get_level();
    ob_start();
    try {
        require $prolog;
        foreach (['disk', 'tasks', 'crm'] as $module) {
            if (!Loader::includeModule($module)) {
                throw new RuntimeException("The Bitrix {$module} module is unavailable.");
            }
        }
    } finally {
        $startupFinished = true;
        while (ob_get_level() > $bufferLevel) {
            $output = trim(str_replace("\xEF\xBB\xBF", '', (string) ob_get_clean()));
            if ($output !== '') {
                fwrite(STDERR, $output . "\n");
            }
        }
    }
    $dealFactory = Container::getInstance()->getFactory(CCrmOwnerType::Deal);
    if (!$dealFactory) {
        throw new RuntimeException('The Bitrix CRM deal factory is unavailable.');
    }
    $upload = realpath($DOCUMENT_ROOT . '/' . Option::get('main', 'upload_dir', 'upload'));
    if ($upload === false || !is_dir($upload) || $upload === '/') {
        throw new RuntimeException('The Bitrix upload directory is unavailable.');
    }

    $driver = Driver::getInstance();
    $siteId = defined('SITE_ID') && SITE_ID !== '' ? SITE_ID : 's1';
    $diskCode = $argv[4] ?? 'shared_files_' . $siteId;
    $general = $driver->getStorageByCommonId($diskCode);
    $personal = $driver->getStorageByUserId($userId);
    $generalRoot = $general ? $general->getRootObject() : null;
    $personalRoot = $personal ? $personal->getRootObject() : null;
    if (!$generalRoot || !$personalRoot || (int) $general->getId() === (int) $personal->getId()) {
        throw new RuntimeException("Could not resolve separate General Disk ({$diskCode}) and personal Disk for user {$userId}.");
    }
    requireWriteAccess($generalRoot, $userId);
    requireWriteAccess($personalRoot, $userId);

    $connection = Application::getConnection();
    $lock = 'dedup_fixture_500_' . substr(hash('sha256', $batch), 0, 32);
    if (!$connection->lock($lock, 0)) {
        throw new RuntimeException('A run for this fixture batch is already active.');
    }
    try {
        $temp = tempnam(sys_get_temp_dir(), 'bitrix-fixture-');
        if ($temp === false) {
            throw new RuntimeException('Could not create a temporary upload file.');
        }
        try {
            $disks = [fixtureFolder($generalRoot, $batch, $userId), fixtureFolder($personalRoot, $batch, $userId)];
            [$manifest, $folderIds, $attachments, $created, $reused, $physical] =
                buildFixture($disks, $userId, $batch, $upload, $temp);
        } finally {
            unlink($temp);
        }

        $manifestPath = getcwd() . "/{$batch}-fixture.tsv";
        $manifestContent = implode("\n", $manifest) . "\n";
        $partial = tempnam(getcwd(), '.dedup-fixture-manifest-');
        if ($partial === false) {
            throw new RuntimeException('Could not open a temporary fixture manifest.');
        }
        try {
            if (file_put_contents($partial, $manifestContent) !== strlen($manifestContent)
                || !rename($partial, $manifestPath)) {
                throw new RuntimeException("Could not save {$manifestPath}.");
            }
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }

        foreach (array_chunk($attachments['tasks'], 25) as $index => $objectIds) {
            $title = sprintf('%s - Task %02d - %s', $batch, $index + 1, FIXTURE_TOPICS[$index]);
            $taskId = fixtureTask($title, $userId, $objectIds);
            printf("Task #%d | %s | %d attachments\n", $taskId, $title, count($objectIds));
        }
        foreach (array_chunk($attachments['crm'], 25) as $index => $objectIds) {
            $title = sprintf('%s - Deal %02d - %s', $batch, $index + 1, FIXTURE_TOPICS[$index]);
            $dealId = fixtureDeal($dealFactory, $title, $userId);
            $activityId = fixtureCrmActivity($dealId, $batch, $userId, $objectIds);
            printf("Deal #%d | %s | Activity #%d | %d attachments\n", $dealId, $title, $activityId, count($objectIds));
        }

        printf("Batch: %s\nGeneral Disk folder: %d | Personal Disk folder: %d\n", $batch, ...$folderIds);
        printf("Verified %d distinct physical files. Created %d, reused %d.\n", $physical, $created, $reused);
        printf("Set A: 350 files | Set B: 50 files | Unique controls: 100 files\n");
        printf("Extra copies contributed by this batch: 398\nManifest: %s\n", $manifestPath);
    } finally {
        $connection->unlock($lock);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

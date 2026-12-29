<?php

declare(strict_types=1);

namespace BitrixDedupFixture;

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
use Bitrix\Tasks\Integration\Disk as TaskDisk;
use Bitrix\Tasks\Internals\TaskTable;
use CCrmActivity;
use CCrmActivityType;
use CCrmContentType;
use CCrmOwnerType;
use CFile;
use CTaskItem;
use RuntimeException;
use Throwable;

const TOPICS = ['Showroom Setup', 'Warehouse Move', 'Supplier Review', 'Customer Onboarding', 'Product Launch'];
const DOCUMENTS = ['Project Brief', 'Meeting Notes', 'Delivery Schedule', 'Budget Draft', 'Equipment Checklist'];
const SHARES = ['A' => [88, 88, 87, 87], 'B' => [12, 12, 13, 13], 'U' => [25, 25, 25, 25]];

function fixtureFiles(string $batch): array
{
    $files = array_fill(0, 4, []);
    foreach (SHARES as $set => $shares) {
        $number = 0;
        foreach ($shares as $location => $count) {
            for ($offset = 0; $offset < $count; $offset++) {
                $number++;
                $topic = TOPICS[($number - 1) % count(TOPICS)];
                $document = DOCUMENTS[intdiv($number - 1, count(TOPICS)) % count(DOCUMENTS)];
                $label = $set === 'U' ? 'Unique' : "Set {$set}";
                $suffix = $location === 2 ? " ({$batch})" : '';
                $files[$location][] = [
                    'name' => sprintf('%s - %s - %s %03d%s.txt', $topic, $document, $label, $number, $suffix),
                    'group' => $set === 'U' ? sprintf('control-%03d', $number) : ($set === 'A' ? 'group-001' : 'group-002'),
                ];
            }
        }
    }
    return $files;
}

function diskFolder(Folder $root, string $name, int $userId): Folder
{
    $row = ObjectTable::getList([
        'select' => ['ID'],
        'filter' => [
            '=PARENT_ID' => $root->getId(), '=NAME' => $name, '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
        ],
        'limit' => 1,
    ])->fetch();
    $folder = $row ? Folder::loadById((int) $row['ID'])
        : $root->addSubFolder(['NAME' => $name, 'CREATED_BY' => $userId]);
    if (!$folder || !$folder->canAdd($folder->getStorage()->getSecurityContext($userId))) {
        throw new RuntimeException("Cannot write to Disk folder {$name} as user {$userId}.");
    }
    return $folder;
}

function verifyPhysicalFile(string $path, string $content): string
{
    clearstatcache(true, $path);
    if (realpath($path) !== $path || !is_file($path) || file_get_contents($path) !== $content) {
        throw new RuntimeException("Fixture file is missing or its content changed: {$path}");
    }
    $stat = stat($path);
    if ($stat === false || $stat['nlink'] !== 1) {
        throw new RuntimeException("Fixture file must have its own physical copy: {$path}");
    }
    return $stat['dev'] . ':' . $stat['ino'];
}

function savePhysicalFile(string $upload, string $subdir, string $name, string $content, string $module): array
{
    $directory = $upload . '/' . $subdir;
    if (!is_dir($directory) && !mkdir($directory, defined('BX_DIR_PERMISSIONS') ? BX_DIR_PERMISSIONS : 0755, true)) {
        throw new RuntimeException("Could not create {$directory}.");
    }
    if (realpath($directory) !== $directory) {
        throw new RuntimeException("Unexpected upload directory path: {$directory}");
    }
    $path = $directory . '/' . $name;
    $rows = FileTable::getList([
        'select' => ['ID', 'MODULE_ID', 'FILE_SIZE', 'ORIGINAL_NAME', 'HANDLER_ID'],
        'filter' => ['=SUBDIR' => $subdir, '=FILE_NAME' => $name],
        'limit' => 2,
    ]);
    $row = $rows->fetch();
    if ($row) {
        if ($rows->fetch() || $row['ORIGINAL_NAME'] !== $name || $row['MODULE_ID'] !== $module
            || (int) $row['FILE_SIZE'] !== strlen($content) || !in_array((string) $row['HANDLER_ID'], ['', '0'], true)) {
            throw new RuntimeException("Existing Bitrix file record conflicts with {$path}. Use a new batch name.");
        }
        return [(int) $row['ID'], verifyPhysicalFile($path, $content), false];
    }

    if (!file_exists($path) && !is_link($path)) {
        $temporary = tempnam($directory, '.fixture-');
        if ($temporary === false) {
            throw new RuntimeException("Could not stage {$path}.");
        }
        try {
            $permissions = defined('BX_FILE_PERMISSIONS') ? BX_FILE_PERMISSIONS : 0644;
            if (file_put_contents($temporary, $content) !== strlen($content)
                || !chmod($temporary, $permissions) || !rename($temporary, $path)) {
                throw new RuntimeException("Could not write {$path}.");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
    $inode = verifyPhysicalFile($path, $content);

    // Register the exact physical copy. The ordinary upload path can collapse identical payloads.
    $id = (int) CFile::DoInsert([
        'MODULE_ID' => $module,
        'WIDTH' => 0,
        'HEIGHT' => 0,
        'FILE_SIZE' => strlen($content),
        'CONTENT_TYPE' => 'text/plain',
        'SUBDIR' => $subdir,
        'FILE_NAME' => $name,
        'ORIGINAL_NAME' => $name,
        'DESCRIPTION' => '',
        'HANDLER_ID' => '',
        'EXTERNAL_ID' => bin2hex(random_bytes(16)),
        'FILE_HASH' => '',
    ]);
    if ($id < 1) {
        throw new RuntimeException("Could not register {$path} in Bitrix.");
    }
    return [$id, $inode, true];
}

function diskObject(Folder $folder, int $fileId, string $name, int $bytes, int $userId, bool $isTask): int
{
    $row = ObjectTable::getList([
        'select' => ['ID'],
        'filter' => [
            '=PARENT_ID' => $folder->getId(), '=FILE_ID' => $fileId, '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
        ],
        'limit' => 1,
    ])->fetch();
    if ($row) {
        return (int) $row['ID'];
    }
    if ($isTask) {
        $result = TaskDisk::addFile(['ID' => $fileId, 'FILE_NAME' => $name, 'FILE_SIZE' => $bytes], $userId);
        $file = $result->getData()['FILE'] ?? null;
    } else {
        $file = $folder->addFile([
            'NAME' => $name, 'FILE_ID' => $fileId, 'SIZE' => $bytes, 'CREATED_BY' => $userId,
        ]);
    }
    if (!$file || (int) $file->getFileId() !== $fileId) {
        throw new RuntimeException("Bitrix could not upload {$name} to the requested location.");
    }
    return (int) $file->getId();
}

function taskFixture(string $title, int $userId): CTaskItem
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
    return $row ? new CTaskItem((int) $row['ID'], $userId) : CTaskItem::add([
        'TITLE' => $title, 'DESCRIPTION' => 'Test task for checking duplicate-file attachments.',
        'CREATED_BY' => $userId, 'RESPONSIBLE_ID' => $userId,
    ], $userId);
}

function taskObjectIds(array $attachedIds): array
{
    $objects = [];
    foreach ($attachedIds as $id) {
        $attached = AttachedObject::loadById((int) $id);
        if ($attached && ($object = $attached->getObject())) {
            $objects[] = (int) $object->getId();
        }
    }
    return $objects;
}

function attachTaskFiles(CTaskItem $task, int $userId, array $objectIds): void
{
    $attached = (array) ($task->getData(false)['UF_TASK_WEBDAV_FILES'] ?? []);
    $missing = array_diff($objectIds, taskObjectIds($attached));
    if ($missing) {
        $links = array_map(static function (int $id): string { return 'n' . $id; }, $missing);
        $task->update(['UF_TASK_WEBDAV_FILES' => array_merge($attached, $links)]);
    }
    $taskId = (int) $task->getId();
    $saved = (new CTaskItem($taskId, $userId))->getData(false);
    if (array_diff($objectIds, taskObjectIds((array) ($saved['UF_TASK_WEBDAV_FILES'] ?? [])))) {
        throw new RuntimeException("Task #{$taskId} did not retain all its attachments.");
    }
}

function dealFixture(Factory $factory, string $title, int $userId): int
{
    $matches = $factory->getItems([
        'select' => ['ID'], 'filter' => ['=TITLE' => $title, '=ASSIGNED_BY_ID' => $userId], 'limit' => 2,
    ]);
    if (count($matches) > 1) {
        throw new RuntimeException("Multiple deals match {$title}.");
    }
    if ($matches) {
        return (int) reset($matches)->getId();
    }
    $deal = $factory->createItem();
    $deal->setTitle($title);
    $deal->setAssignedById($userId);
    $context = new Context();
    $context->setUserId($userId);
    $operation = $factory->getAddOperation($deal, $context);
    $operation->disableAutomation();
    $operation->disableBizProc();
    $result = $operation->launch();
    if (!$result->isSuccess() || (int) $deal->getId() <= 0) {
        throw new RuntimeException("Could not create {$title}. " . implode(' ', $result->getErrorMessages()));
    }
    return (int) $deal->getId();
}

function crmFileIds(array $activity): array
{
    CCrmActivity::PrepareStorageElementIDs($activity);
    $ids = (array) $activity['STORAGE_ELEMENT_IDS'];
    if ($ids && (int) $activity['STORAGE_TYPE_ID'] !== StorageType::File) {
        throw new RuntimeException("Activity #{$activity['ID']} already uses a different attachment storage type.");
    }
    return array_map('intval', $ids);
}

function attachDealFiles(int $dealId, string $batch, int $userId, array $ids): int
{
    $subject = "{$batch} - Document review";
    $binding = ['OWNER_TYPE_ID' => CCrmOwnerType::Deal, 'OWNER_ID' => $dealId];
    $matches = CCrmActivity::GetList(['ID' => 'ASC'], [
        '=OWNER_TYPE_ID' => CCrmOwnerType::Deal, '=OWNER_ID' => $dealId, '=SUBJECT' => $subject,
        '=PROVIDER_ID' => 'CRM_TODO', 'CHECK_PERMISSIONS' => 'N',
    ], false, ['nTopCount' => 2], ['ID', 'STORAGE_TYPE_ID', 'STORAGE_ELEMENT_IDS']);
    $row = $matches->Fetch();
    if ($row && $matches->Fetch()) {
        throw new RuntimeException("Multiple test activities match deal #{$dealId}.");
    }
    $options = ['CURRENT_USER' => $userId, 'REGISTER_SONET_EVENT' => false, 'SKIP_CALENDAR_EVENT' => true];
    if ($row) {
        $id = (int) $row['ID'];
        $existing = crmFileIds($row);
        $missing = array_diff($ids, $existing);
        if ($missing && !CCrmActivity::Update($id, [
            'STORAGE_TYPE_ID' => StorageType::File,
            'STORAGE_ELEMENT_IDS' => array_merge($existing, $missing),
        ], false, true, $options)) {
            throw new RuntimeException("Could not update CRM activity #{$id}. " . CCrmActivity::GetLastErrorMessage());
        }
    } else {
        $now = ConvertTimeStamp(time(), 'FULL');
        $fields = $binding + [
            'BINDINGS' => [$binding],
            'TYPE_ID' => CCrmActivityType::Provider,
            'PROVIDER_ID' => 'CRM_TODO', 'PROVIDER_TYPE_ID' => 'TODO',
            'SUBJECT' => $subject, 'DESCRIPTION' => 'Test activity for checking duplicate-file attachments.',
            'DESCRIPTION_TYPE' => CCrmContentType::PlainText,
            'RESPONSIBLE_ID' => $userId, 'AUTHOR_ID' => $userId,
            'START_TIME' => $now, 'END_TIME' => $now, 'COMPLETED' => 'Y',
            'STORAGE_TYPE_ID' => StorageType::File, 'STORAGE_ELEMENT_IDS' => $ids,
        ];
        $id = (int) CCrmActivity::Add($fields, false, true, $options);
        if ($id <= 0) {
            throw new RuntimeException("Could not create attachment activity for deal #{$dealId}. " . CCrmActivity::GetLastErrorMessage());
        }
    }
    $saved = CCrmActivity::GetByID($id, false);
    if (!$saved || array_diff($ids, crmFileIds($saved))) {
        throw new RuntimeException("CRM activity #{$id} did not retain all its attachments.");
    }
    CCrmActivity::PrepareStorageElementIDs($saved);
    CCrmActivity::PrepareStorageElementInfo($saved);
    if (array_diff($ids, array_map('intval', array_column($saved['FILES'] ?? [], 'fileID')))) {
        throw new RuntimeException("CRM activity #{$id} could not resolve all its file attachments.");
    }
    return $id;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc < 2 || $argc > 5 || in_array($argv[1], ['-h', '--help'], true)) {
    fwrite(STDOUT, "Usage: php create-bitrix-500-attachments.php SITE_ROOT [USER_ID [BATCH_NAME [GENERAL_DISK_CODE]]]\n");
    exit(isset($argv[1]) && in_array($argv[1], ['--help', '-h'], true) ? 0 : 2);
}

try {
    $DOCUMENT_ROOT = realpath($argv[1]);
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if ($DOCUMENT_ROOT === false || !is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $userId = filter_var($argv[2] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $batch = $argv[3] ?? 'DEDUP-500-ATTACHMENTS';
    if ($userId === false || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $batch)) {
        throw new RuntimeException('Use a positive user ID and a batch name made of letters, numbers, dashes, or underscores.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    $started = false;
    register_shutdown_function(static function () use (&$started): void {
        if (!$started) {
            fwrite(STDERR, "Bitrix stopped before the fixture could start.\n");
            exit(1);
        }
    });
    $level = ob_get_level();
    ob_start();
    try {
        require $prolog;
        foreach (['disk', 'tasks', 'crm'] as $module) {
            if (!Loader::includeModule($module)) {
                throw new RuntimeException("The Bitrix {$module} module is unavailable.");
            }
        }
    } finally {
        $started = true;
        while (ob_get_level() > $level) {
            $output = trim(str_replace("\xEF\xBB\xBF", '', (string) ob_get_clean()));
            if ($output !== '') {
                fwrite(STDERR, $output . "\n");
            }
        }
    }

    $factory = Container::getInstance()->getFactory(CCrmOwnerType::Deal);
    $upload = realpath($DOCUMENT_ROOT . '/' . Option::get('main', 'upload_dir', 'upload'));
    if (!$factory || $upload === false || !is_dir($upload) || $upload === '/') {
        throw new RuntimeException('The CRM deal factory and local upload directory are required.');
    }
    $driver = Driver::getInstance();
    $siteId = defined('SITE_ID') && SITE_ID !== '' ? SITE_ID : 's1';
    $general = $driver->getStorageByCommonId($argv[4] ?? 'shared_files_' . $siteId);
    $personal = $driver->getStorageByUserId($userId);
    $generalRoot = $general ? $general->getRootObject() : null;
    $personalRoot = $personal ? $personal->getRootObject() : null;
    if (!$generalRoot || !$personalRoot || (int) $general->getId() === (int) $personal->getId()) {
        throw new RuntimeException("Could not find General Disk and a separate My Drive for user {$userId}.");
    }
    $connection = Application::getConnection();
    $key = substr(hash('sha256', $batch . ':' . $userId . ':' . $general->getId()), 0, 24);
    $lock = 'dedup_fixture_attachments_' . $key;
    if (!$connection->lock($lock, 0)) {
        throw new RuntimeException("Batch {$batch} is already running.");
    }
    try {
        $taskUploads = $personal->getFolderForUploadedFiles();
        if (!$taskUploads || !$taskUploads->canAdd($personal->getSecurityContext($userId))) {
            throw new RuntimeException("Cannot use the standard Tasks upload folder for user {$userId}.");
        }
        $diskFolders = [diskFolder($generalRoot, $batch, $userId), diskFolder($personalRoot, $batch, $userId)];
        $manifest = ["group\tfile_id\tbytes\tupload_sha256"];
        $inodes = [];
        $created = 0;
        $files = fixtureFiles($batch);
        foreach ($files as $location => $entries) {
            $chunks = $location < 2 ? [$entries] : array_chunk($entries, 25);
            foreach ($chunks as $index => $chunk) {
                $task = null;
                $dealId = 0;
                $module = 'disk';
                $folder = $diskFolders[$location] ?? null;
                if ($location === 2) {
                    $title = sprintf('%s - Task %02d - %s', $batch, $index + 1, TOPICS[$index]);
                    $task = taskFixture($title, $userId);
                    $folder = $taskUploads;
                } elseif ($location === 3) {
                    $title = sprintf('%s - Deal %02d - %s', $batch, $index + 1, TOPICS[$index]);
                    $dealId = dealFixture($factory, $title, $userId);
                    $module = 'crm';
                }
                $subdir = "{$module}/dedup-fixture-{$key}/{$location}-{$index}";
                $attachments = [];
                foreach ($chunk as $entry) {
                    $name = $entry['name'];
                    $content = "Bitrix deduplication test\nBatch: {$batch}\nFixture: {$key}\nGroup: {$entry['group']}\n";
                    [$fileId, $inode, $new] = savePhysicalFile($upload, $subdir, $name, $content, $module);
                    if (isset($inodes[$inode])) {
                        throw new RuntimeException("File ID {$fileId} shares its physical copy with file ID {$inodes[$inode]}.");
                    }
                    $inodes[$inode] = $fileId;
                    $created += (int) $new;
                    $manifest[] = implode("\t", [$entry['group'], $fileId, strlen($content), hash('sha256', $content)]);
                    $objectId = $folder ? diskObject($folder, $fileId, $name, strlen($content), $userId, $task !== null) : null;
                    $attachments[] = $objectId ?? $fileId;
                }
                if ($task) {
                    attachTaskFiles($task, $userId, $attachments);
                    printf("Task #%d | %s | %d attached files\n", $task->getId(), $title, count($attachments));
                } elseif ($dealId) {
                    $activityId = attachDealFiles($dealId, $batch, $userId, $attachments);
                    printf("Deal #%d | %s | Activity #%d | %d attached files\n", $dealId, $title, $activityId, count($attachments));
                }
            }
        }
        $path = getcwd() . "/{$batch}-fixture.tsv";
        $partial = tempnam(getcwd(), '.dedup-fixture-');
        if ($partial === false) {
            throw new RuntimeException('Could not open a temporary fixture manifest.');
        }
        try {
            $text = implode("\n", $manifest) . "\n";
            if (file_put_contents($partial, $text) !== strlen($text) || !rename($partial, $path)) {
                throw new RuntimeException("Could not save {$path}.");
            }
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }
        printf("General Disk folder #%d | My Drive folder #%d\n", $diskFolders[0]->getId(), $diskFolders[1]->getId());
        printf("Verified %d distinct physical files. Created %d, reused %d.\n", count($inodes), $created, count($inodes) - $created);
        printf("Set A: 350 files | Set B: 50 files | Unique: 100 files | Expected extra copies: 398\n");
        printf("Manifest: %s\n", $path);
    } finally {
        $connection->unlock($lock);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

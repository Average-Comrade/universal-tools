<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\File\Internal\FileDuplicateTable;
use Bitrix\Main\File\Internal\FileHashTable;
use Bitrix\Main\FileTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function findFiles(array $filter, int $limit)
{
    return FileTable::getList([
        'select' => [
            'ID', 'SUBDIR', 'FILE_NAME', 'FILE_SIZE', 'HANDLER_ID',
            'HASH_ID' => 'EXISTING_HASH.FILE_ID',
            'DUPLICATE_ID' => 'EXISTING_DUPLICATE.DUPLICATE_ID',
        ],
        'runtime' => [
            new Reference('EXISTING_HASH', FileHashTable::class, Join::on('this.ID', 'ref.FILE_ID')),
            new Reference('EXISTING_DUPLICATE', FileDuplicateTable::class, Join::on('this.ID', 'ref.DUPLICATE_ID')),
        ],
        'filter' => $filter,
        'order' => ['ID' => 'ASC'],
        'limit' => $limit,
    ]);
}

function hashUploadPath(string $uploadRoot, array $file): ?string
{
    $name = (string) $file['FILE_NAME'];
    $subdir = (string) $file['SUBDIR'];
    if ($name === '' || $name === '.' || $name === '..' || strpbrk($name, "/\\\0") !== false
        || strpbrk($subdir, "\\\0") !== false
        || ($subdir !== '' && preg_match('~(?:^|/)\.{1,2}(?:/|$)|^/|/$|//~', $subdir))) {
        return null;
    }

    $relative = ($subdir === '' ? '' : $subdir . '/') . $name;
    return $uploadRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
}

function fileSnapshot(string $path): ?array
{
    clearstatcache(true);
    if (realpath($path) !== $path || !is_file($path)) {
        return null;
    }

    $stat = @stat($path);
    if ($stat === false) {
        return null;
    }
    return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
}

function indexFile(array $file, string $uploadRoot, bool $apply, ?string $expectedSha256 = null): array
{
    $id = (int) $file['ID'];
    $size = (int) $file['FILE_SIZE'];
    if (!in_array((string) $file['HANDLER_ID'], ['', '0'], true)) {
        return ['non-local', ''];
    }
    if ((int) $file['HASH_ID'] > 0) {
        return ['already-indexed', ''];
    }
    if ((int) $file['DUPLICATE_ID'] > 0) {
        return ['already-shared', ''];
    }
    if ($size <= 0) {
        return ['empty', ''];
    }

    $path = hashUploadPath($uploadRoot, $file);
    $snapshot = $path === null ? null : fileSnapshot($path);
    if ($snapshot === null) {
        return ['unavailable-path', ''];
    }
    if ($snapshot['size'] !== $size) {
        return ['size-mismatch', ''];
    }
    if ($expectedSha256 !== null && @hash_file('sha256', $path) !== $expectedSha256) {
        return ['sha256-mismatch', ''];
    }

    // Bitrix hashes local file contents with MD5.
    $hash = @hash_file('md5', $path);
    if ($hash === false) {
        return ['unreadable', ''];
    }
    if (fileSnapshot($path) !== $snapshot) {
        return ['changed', ''];
    }
    if (!$apply) {
        return ['would-add', $hash];
    }

    // Hash outside the lock. Recheck the file under the lock used by CFile before inserting.
    $connection = Application::getConnection();
    if (!$connection->lock('b_file', 10)) {
        throw new RuntimeException("Timed out waiting for the Bitrix file lock at file ID {$id}.");
    }
    try {
        $current = findFiles(['=ID' => $id], 1)->fetch();
        if ($current !== $file || fileSnapshot($path) !== $snapshot) {
            return ['changed', ''];
        }
        $result = FileHashTable::add([
            'FILE_ID' => $id,
            'FILE_SIZE' => $size,
            'FILE_HASH' => $hash,
        ]);
        if (!$result->isSuccess()) {
            throw new RuntimeException("Could not index file ID {$id}. " . implode(' ', $result->getErrorMessages()));
        }
    } finally {
        $connection->unlock('b_file');
    }
    return ['added', $hash];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$mode = $argv[1] ?? '--help';
$siteRoot = $argv[2] ?? '';
if (!in_array($mode, ['preview', 'apply'], true) || $siteRoot === '') {
    $usage = "Usage: php bitrix_backfill_file_hashes.php preview|apply SITE_ROOT [FILE_ID ...]\n"
        . "Omit FILE_ID to scan all registered local files. Preview calculates hashes without saving them.\n";
    $help = in_array($mode, ['--help', '-h'], true);
    fwrite($help ? STDOUT : STDERR, $usage);
    exit($help ? 0 : 2);
}

try {
    $ids = [];
    foreach (array_slice($argv, 3) as $argument) {
        $id = filter_var($argument, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new RuntimeException("Invalid Bitrix file ID: {$argument}");
        }
        $ids[$id] = $id;
    }

    $DOCUMENT_ROOT = realpath($siteRoot);
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if ($DOCUMENT_ROOT === false || !is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    $startupFinished = false;
    register_shutdown_function(static function () use (&$startupFinished): void {
        if (!$startupFinished) {
            fwrite(STDERR, "Bitrix stopped before the hash backfill could start.\n");
            exit(1);
        }
    });
    try {
        require $prolog;
    } finally {
        $startupFinished = true;
    }

    $uploadRoot = realpath($DOCUMENT_ROOT . '/' . Option::get('main', 'upload_dir', 'upload'));
    if ($uploadRoot === false || !is_dir($uploadRoot)) {
        throw new RuntimeException('The configured Bitrix upload directory is unavailable.');
    }
    if (!class_exists(FileHashTable::class) || !class_exists(FileDuplicateTable::class)) {
        throw new RuntimeException('The installed Bitrix main module does not expose the file deduplication tables.');
    }

    $onlySelected = $ids !== [];
    $filter = $onlySelected ? ['@ID' => array_values($ids)] : [
        ['LOGIC' => 'OR', '@HANDLER_ID' => ['', '0'], '=HANDLER_ID' => null],
    ];
    $lastFile = FileTable::getList(['select' => ['ID'], 'order' => ['ID' => 'DESC'], 'limit' => 1])->fetch();
    $filter['<=ID'] = (int) ($lastFile['ID'] ?? 0);
    $counts = [];
    $lastId = 0;
    fwrite(STDOUT, "file_id\tstatus\tmd5\n");

    do {
        $filter['>ID'] = $lastId;
        $previousId = $lastId;
        $files = findFiles($filter, 500);
        while ($file = $files->fetch()) {
            $lastId = (int) $file['ID'];
            unset($ids[$lastId]);
            [$status, $hash] = indexFile($file, $uploadRoot, $mode === 'apply');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($onlySelected || !in_array($status, ['already-indexed', 'already-shared', 'empty'], true)) {
                printf("%d\t%s\t%s\n", $lastId, $status, $hash);
            }
        }
    } while ($lastId > $previousId);

    foreach ($ids as $id) {
        printf("%d\tmissing-id\t\n", $id);
        $counts['missing-id'] = ($counts['missing-id'] ?? 0) + 1;
    }
    fwrite(STDERR, $mode . ' ' . json_encode($counts ?: (object) []) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

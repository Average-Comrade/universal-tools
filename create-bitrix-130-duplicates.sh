#!/usr/bin/env bash
# Paste this whole script into the Bitrix server terminal, or run it with Bash.
(
    set -e
    cd /home/kyasin
    php /dev/stdin /home/bitrix/www 192 <<'BITRIX_PHP'
<?php

declare(strict_types=1);

use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;

const BATCH_NAME = 'DEDUP TEST - 130 Same Content Files';

function diskError(Folder $folder): string
{
    return implode(' ', array_map(static function ($error): string {
        return $error->getMessage();
    }, $folder->getErrors()));
}

function localFileInode(int $id, string $upload, string $digest): string
{
    $row = FileTable::getById($id)->fetch();
    if (!$row || !in_array((string) $row['HANDLER_ID'], ['', '0'], true)) {
        throw new RuntimeException("Bitrix file {$id} is not stored locally.");
    }

    $path = realpath($upload . '/' . $row['SUBDIR'] . '/' . $row['FILE_NAME']);
    if ($path === false || strpos($path, $upload . '/') !== 0 || !is_file($path)
        || hash_file('sha256', $path) !== $digest) {
        throw new RuntimeException("Bitrix file {$id} does not match the test content.");
    }
    $stat = stat($path);
    if ($stat === false) {
        throw new RuntimeException("Could not identify the physical file for Bitrix file {$id}.");
    }
    return $stat['dev'] . ':' . $stat['ino'];
}

try {
    $DOCUMENT_ROOT = realpath($argv[1]);
    $prolog = $DOCUMENT_ROOT . '/bitrix/modules/main/include/prolog_before.php';
    if ($DOCUMENT_ROOT === false || !is_file($prolog)) {
        throw new RuntimeException('Bitrix site root is unavailable.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    $bufferLevel = ob_get_level();
    ob_start();
    try {
        require $prolog;
        $diskLoaded = Loader::includeModule('disk');
    } finally {
        while (ob_get_level() > $bufferLevel) {
            $output = trim(str_replace("\xEF\xBB\xBF", '', (string) ob_get_clean()));
            if ($output !== '') {
                fwrite(STDERR, $output . "\n");
            }
        }
    }

    if (!$diskLoaded) {
        throw new RuntimeException('The Bitrix Disk module is unavailable.');
    }
    $upload = realpath($DOCUMENT_ROOT . '/' . Option::get('main', 'upload_dir', 'upload'));
    if ($upload === false || !is_dir($upload) || $upload === '/') {
        throw new RuntimeException('Bitrix upload directory is unavailable.');
    }
    $parentId = (int) $argv[2];
    $parent = Folder::loadById($parentId);
    if (!$parent || (int) $parent->getDeletedType() !== ObjectTable::DELETED_TYPE_NONE) {
        throw new RuntimeException("Bitrix Disk folder {$parentId} is unavailable.");
    }
    $ownerId = (int) $parent->getCreatedBy();
    if ($ownerId <= 0 || !$parent->canAdd($parent->getStorage()->getSecurityContext($ownerId))) {
        throw new RuntimeException("The owner cannot add files to folder {$parentId}.");
    }

    $connection = Application::getConnection();
    $lock = 'dedup_test_fixture_130_' . $parentId;
    if (!$connection->lock($lock, 0)) {
        throw new RuntimeException('A fixture run is already active for this folder.');
    }
    try {
        $existingFolder = ObjectTable::getList([
            'select' => ['ID', 'TYPE'],
            'filter' => [
                '=PARENT_ID' => $parentId,
                '=NAME' => BATCH_NAME,
                '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
            ],
            'limit' => 1,
        ])->fetch();
        if ($existingFolder && (int) $existingFolder['TYPE'] !== ObjectTable::TYPE_FOLDER) {
            throw new RuntimeException('A file already uses the test folder name.');
        }
        $folder = $existingFolder ? Folder::loadById((int) $existingFolder['ID'])
            : $parent->addSubFolder(['NAME' => BATCH_NAME, 'CREATED_BY' => $ownerId]);
        if (!$folder) {
            throw new RuntimeException('Could not create or open the test folder. ' . diskError($parent));
        }

        $folderId = (int) $folder->getId();
        printf("Bitrix test folder: %s (#%d)\n", BATCH_NAME, $folderId);
        $content = "Disposable Bitrix deduplication test.\nFolder: {$folderId}\nAll 130 files contain these exact bytes.\n";
        $digest = hash('sha256', $content);
        $tempPath = tempnam(sys_get_temp_dir(), 'bitrix-dedup-');
        if ($tempPath === false) {
            throw new RuntimeException('Could not create a temporary upload file.');
        }
        try {
            if (file_put_contents($tempPath, $content) !== strlen($content)) {
                throw new RuntimeException('Could not write the test content.');
            }
            $existing = [];
            $children = ObjectTable::getList([
                'select' => ['NAME', 'FILE_ID', 'TYPE'],
                'filter' => ['=PARENT_ID' => $folderId, '=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE],
            ]);
            while ($child = $children->fetch()) {
                $existing[$child['NAME']] = $child;
            }

            $colors = ['Red', 'Blue', 'Green', 'Yellow', 'Orange', 'Silver', 'Gold', 'Purple', 'White', 'Black'];
            $items = ['Apple', 'Book', 'Cup', 'Desk', 'Envelope', 'Folder', 'Glove', 'Hat', 'Lamp', 'Map', 'Notebook', 'Pencil', 'Watch'];
            $inodes = [];
            $manifest = ["group\tfile_id\tbytes\tupload_sha256"];
            $seedId = 0;
            $added = 0;
            for ($i = 0; $i < 130; $i++) {
                $name = sprintf('DEDUP-%03d-%s-%s.txt', $i + 1, $colors[intdiv($i, 13)], $items[$i % 13]);
                if (isset($existing[$name])) {
                    if ((int) $existing[$name]['TYPE'] !== ObjectTable::TYPE_FILE) {
                        throw new RuntimeException("A folder already uses the name {$name}.");
                    }
                    $fileId = (int) $existing[$name]['FILE_ID'];
                } elseif ($seedId === 0) {
                    $data = CFile::MakeFileArray($tempPath);
                    $data['name'] = $name;
                    $data['type'] = 'text/plain';
                    $file = $folder->uploadFile($data, ['NAME' => $name, 'CREATED_BY' => $ownerId]);
                    if (!$file) {
                        throw new RuntimeException("Could not upload {$name}. " . diskError($folder));
                    }
                    $fileId = (int) $file->getFileId();
                    $added++;
                } else {
                    // Copy to an explicit new path so the test has distinct physical files.
                    $destination = "disk/dedup-test-130-{$folderId}/" . bin2hex(random_bytes(6)) . '-' . $name;
                    $fileId = (int) CFile::CopyFile($seedId, true, $destination);
                    if ($fileId <= 0) {
                        throw new RuntimeException("Could not make a physical copy for {$name}.");
                    }
                    $inode = localFileInode($fileId, $upload, $digest);
                    if (isset($inodes[$inode])) {
                        throw new RuntimeException('This Bitrix version shared the physical file during copy.');
                    }
                    $file = $folder->addFile([
                        'NAME' => $name,
                        'FILE_ID' => $fileId,
                        'SIZE' => strlen($content),
                        'CREATED_BY' => $ownerId,
                    ]);
                    if (!$file) {
                        CFile::Delete($fileId);
                        throw new RuntimeException("Could not create the Disk item for {$name}. " . diskError($folder));
                    }
                    $added++;
                }

                $inode = localFileInode($fileId, $upload, $digest);
                if (isset($inodes[$inode])) {
                    throw new RuntimeException("Existing item {$name} shares its physical file with another fixture item.");
                }
                $inodes[$inode] = true;
                $seedId = $seedId ?: $fileId;
                $manifest[] = implode("\t", ['group-001', $fileId, strlen($content), $digest]);
            }

            $manifestPath = getcwd() . "/dedup-130-fixture-{$folderId}.tsv";
            $manifestContent = implode("\n", $manifest) . "\n";
            if (file_put_contents($manifestPath, $manifestContent, LOCK_EX) !== strlen($manifestContent)) {
                throw new RuntimeException('Could not save the test manifest.');
            }
            printf("Verified %d distinct physical files with identical bytes. Created %d, reused %d.\n",
                count($inodes), $added, 130 - $added);
            printf("Extra copies contributed by this batch: 129\nManifest: %s\n", $manifestPath);
        } finally {
            unlink($tempPath);
        }
    } finally {
        $connection->unlock($lock);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
BITRIX_PHP
)

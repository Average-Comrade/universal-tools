<?php

declare(strict_types=1);

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Driver;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;

const BYTES_PER_GIB = 1073741824;
const QUOTA_OPTION = 'disk_restriction_storage_size_enabled';
const QUOTA_SETTING = 'Disk quotas are disabled. Run this script with enable-quotas SITE_ROOT first.';

function usage($stream): void
{
    fwrite($stream, "Usage: php bitrix_set_user_disk_quota.php preview|apply|apply-missing SITE_ROOT LIMIT_GIB [USER_ID]\n");
    fwrite($stream, "       php bitrix_set_user_disk_quota.php enable-quotas SITE_ROOT\n");
    fwrite($stream, "LIMIT_GIB accepts decimals, for example 0.01.\n");
    fwrite($stream, "apply-missing sets a quota only for accounts with no quota.\n");
}

function enableDiskQuotas(): void
{
    $module = Driver::INTERNAL_MODULE_ID;
    if (Option::getRealValue($module, QUOTA_OPTION, '') !== 'Y') {
        Option::set($module, QUOTA_OPTION, 'Y', '');
        if (Option::getRealValue($module, QUOTA_OPTION, '') !== 'Y') {
            throw new RuntimeException('Bitrix did not save the Disk quota option.');
        }
    }
    // Bitrix caches the effective flag for the process. The next preview or apply checks it afresh.
    echo "Disk quota option saved as Y. Run preview or apply as a separate PHP command.\n";
}

function quotaUsers(?int $onlyUser): Generator
{
    $filter = ['=IS_REAL_USER' => true, '>ID' => 0];
    if ($onlyUser !== null) {
        $filter['=ID'] = $onlyUser;
    }
    do {
        $users = UserTable::getList([
            'select' => ['ID', 'ACTIVE'],
            'filter' => $filter,
            'order' => ['ID' => 'ASC'],
            'limit' => 250,
        ])->fetchAll();
        foreach ($users as $user) {
            $filter['>ID'] = (int) $user['ID'];
            yield $user;
        }
    } while (count($users) === 250);
}

function updateUserQuotas(string $mode, int $limit, ?int $onlyUser): int
{
    $apply = $mode !== 'preview';
    $missingOnly = $mode === 'apply-missing';
    $enabled = Configuration::isEnabledStorageSizeRestriction();
    if (!$enabled) {
        if ($apply) {
            throw new RuntimeException(QUOTA_SETTING);
        }
        fwrite(STDERR, QUOTA_SETTING . "\n");
    }

    $driver = Driver::getInstance();
    $counts = [];
    echo "user_id\tactive\tdisk_id\tused_bytes\tprevious_limit_bytes\trequested_limit_bytes\tat_or_over_limit\tstatus\n";
    foreach (quotaUsers($onlyUser) as $user) {
        $id = (int) $user['ID'];
        $diskId = $used = $oldLimit = null;
        try {
            $storage = $driver->getStorageByUserId($id);
            $needsStorage = !$storage;
            if ($apply && $needsStorage) {
                $storage = $driver->addUserStorage($id);
                if (!$storage) {
                    throw new RuntimeException('Bitrix could not create the personal Disk.');
                }
            }
            if ($storage) {
                $diskId = (int) $storage->getId();
                $savedLimit = $storage->getSizeLimit();
                $oldLimit = $savedLimit === null ? null : (int) $savedLimit;
                if ($missingOnly && $oldLimit !== null) {
                    $counts['already-set'] = ($counts['already-set'] ?? 0) + 1;
                    continue;
                }
                $root = $storage->getRootObject();
                if (!$root) {
                    throw new RuntimeException('The personal Disk has no root folder.');
                }
                $used = (int) $root->countSizeOfVersions();
            } else {
                $used = 0;
            }

            if ($oldLimit === $limit) {
                $status = 'unchanged';
            } elseif (!$apply) {
                $status = $needsStorage ? 'would-create-and-set' : 'would-set';
            } else {
                if (!$storage->setSizeLimit($limit) || (int) $storage->getSizeLimit() !== $limit) {
                    throw new RuntimeException('Bitrix did not confirm the requested quota.');
                }
                $status = $needsStorage ? 'created-and-set' : 'set';
            }
        } catch (Throwable $error) {
            fprintf(STDERR, "User %d: %s\n", $id, $error->getMessage());
            $status = 'error';
        }

        $counts[$status] = ($counts[$status] ?? 0) + 1;
        printf("%d\t%s\t%s\t%s\t%s\t%d\t%s\t%s\n", $id, $user['ACTIVE'], $diskId ?? '', $used ?? '',
            $oldLimit ?? ($enabled ? 'unlimited' : 'unavailable'), $limit,
            $used === null ? '' : ($used >= $limit ? 'yes' : 'no'), $status);
    }
    if (!$counts) {
        throw new RuntimeException('No matching Bitrix user accounts.');
    }
    foreach ($counts as $status => $count) {
        fprintf(STDERR, "%s: %d\n", $status, $count);
    }
    return isset($counts['error']) ? 1 : 0;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if (in_array($argv[1] ?? '', ['--help', '-h'], true)) {
    usage(STDOUT);
    exit(0);
}
$mode = $argv[1] ?? '';
$limitGiB = filter_var($argv[3] ?? '', FILTER_VALIDATE_FLOAT);
$limitBytes = $limitGiB === false ? 0.0 : floor($limitGiB * BYTES_PER_GIB);
$onlyUser = isset($argv[4]) ? filter_var($argv[4], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
$enable = $mode === 'enable-quotas' && $argc === 3;
$validQuotaCommand = in_array($mode, ['preview', 'apply', 'apply-missing'], true) && in_array($argc, [4, 5], true)
    && $limitBytes >= 1 && $limitBytes < (float) PHP_INT_MAX && $onlyUser !== false;
if (!$enable && !$validQuotaCommand) {
    usage(STDERR);
    exit(2);
}

try {
    $documentRoot = realpath($argv[2]);
    $prolog = $documentRoot . '/bitrix/modules/main/include/prolog_before.php';
    if ($documentRoot === false || !is_file($prolog)) {
        throw new RuntimeException('Expected the Bitrix site document root.');
    }
    $_SERVER['DOCUMENT_ROOT'] = $DOCUMENT_ROOT = $documentRoot;
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);

    $started = false;
    register_shutdown_function(static function () use (&$started): void {
        if (!$started) {
            fwrite(STDERR, "Bitrix stopped before the quota script could start.\n");
            exit(1);
        }
    });
    $bufferLevel = ob_get_level();
    $returnedPage = false;
    ob_start(static function (string $output) use (&$returnedPage): string {
        if (preg_match('/<!doctype\s+html\b|<html[\s>]/i', $output)) {
            $returnedPage = true;
        } elseif (trim(str_replace("\xEF\xBB\xBF", '', $output)) !== '') {
            fwrite(STDERR, $output);
        }
        return '';
    });
    try {
        require $prolog;
        $hasDisk = Loader::includeModule('disk');
        $started = true;
    } finally {
        while (ob_get_level() > $bufferLevel && ob_end_flush()) {
        }
    }
    if ($returnedPage || !$hasDisk) {
        throw new RuntimeException('Could not start the Bitrix Disk module from PHP CLI.');
    }

    $limit = (int) $limitBytes;
    if ($mode === 'preview') {
        exit(updateUserQuotas($mode, $limit, $onlyUser));
    }
    $connection = Application::getConnection();
    $lock = 'bitrix_user_disk_quota_' . substr(hash('sha256', (string) $connection->getDatabase()), 0, 32);
    if (!$connection->lock($lock, 0)) {
        throw new RuntimeException('Another user Disk quota update is running.');
    }
    try {
        if ($enable) {
            enableDiskQuotas();
            $status = 0;
        } else {
            $status = updateUserQuotas($mode, $limit, $onlyUser);
        }
    } finally {
        $connection->unlock($lock);
    }
    exit($status);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

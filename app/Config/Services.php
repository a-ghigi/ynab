<?php

namespace Config;

use App\Libraries\Import\ReconcileService;
use App\Libraries\Import\StatementParser;
use App\Libraries\Import\TransactionMatcher;
use App\Libraries\Splitwise\SplitwiseClient;
use App\Libraries\Splitwise\SplitwiseImportService;
use App\Libraries\Splitwise\SplitwiseMapper;
use App\Libraries\Ynab\YnabClient;
use App\Models\ImportRunModel;
use App\Models\SplitwiseSettingsModel;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    public static function ynab(bool $getShared = true): YnabClient
    {
        if ($getShared) {
            return static::getSharedInstance('ynab');
        }

        return new YnabClient(
            static::curlrequest([], null, null, false),
            config(Ynab::class),
            static::cache(),
        );
    }

    public static function reconcile(bool $getShared = true): ReconcileService
    {
        if ($getShared) {
            return static::getSharedInstance('reconcile');
        }

        return new ReconcileService(
            static::ynab(),
            new StatementParser(),
            new TransactionMatcher(),
            model(ImportRunModel::class),
            config(Ynab::class),
        );
    }

    public static function splitwise(bool $getShared = true): SplitwiseClient
    {
        if ($getShared) {
            return static::getSharedInstance('splitwise');
        }

        return new SplitwiseClient(
            static::curlrequest([], null, null, false),
            config(Splitwise::class),
            static::cache(),
        );
    }

    public static function splitwiseImport(bool $getShared = true): SplitwiseImportService
    {
        if ($getShared) {
            return static::getSharedInstance('splitwiseImport');
        }

        $config = config(Splitwise::class);

        return new SplitwiseImportService(
            static::splitwise(),
            static::ynab(),
            new SplitwiseMapper($config->timezone, $config->currency),
            model(ImportRunModel::class),
            model(SplitwiseSettingsModel::class),
            config(Ynab::class),
            $config,
        );
    }

    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */
}

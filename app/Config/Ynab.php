<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * YNAB API settings.
 *
 * Every property can be overridden from .env, e.g. `ynab.token = xxxxx`.
 */
class Ynab extends BaseConfig
{
    /** Personal Access Token (YNAB → Account Settings → Developer Settings). */
    public string $token = '';

    public string $baseUrl = 'https://api.ynab.com/v1';

    /** HTTP timeout in seconds. */
    public int $timeout = 30;

    /** Seconds plans/accounts lists are cached (0 = no cache). */
    public int $cacheTtl = 600;

    /** Default ± days tolerance when matching file rows with YNAB transactions. */
    public int $defaultToleranceDays = 3;

    /** `cleared` value for created transactions: cleared|uncleared|reconciled. */
    public string $defaultCleared = 'cleared';

    /** Whether created transactions are already approved: the statement confirms them, like the matched ones. */
    public bool $defaultApproved = true;

    /** Max transactions sent in a single bulk POST. */
    public int $bulkChunkSize = 200;

    /** Max upload size in KB. */
    public int $maxUploadKb = 10240;
}

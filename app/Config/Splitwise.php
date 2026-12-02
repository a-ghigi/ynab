<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Splitwise API settings.
 *
 * Every property can be overridden from .env, e.g. `splitwise.apiKey = xxxxx`.
 * Accounts and groups to import are chosen in the app (Splitwise → Impostazioni).
 */
class Splitwise extends BaseConfig
{
    /** Personal API key (secure.splitwise.com/apps → register your application → API key). */
    public string $apiKey = '';

    public string $baseUrl = 'https://secure.splitwise.com/api/v3.0';

    /** HTTP timeout in seconds. */
    public int $timeout = 30;

    /** Seconds the current user and the groups are cached (0 = no cache). */
    public int $cacheTtl = 600;

    /** Expense dates come in UTC: they are converted to this time zone. */
    public string $timezone = 'Europe/Rome';

    /** Only expenses in this currency are imported. */
    public string $currency = 'EUR';

    /** Default "since" of the import form, in days before today. */
    public int $defaultDaysBack = 30;

    /** Page size when reading expenses. */
    public int $pageSize = 100;
}

<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Enable Banking API settings (https://enablebanking.com/docs/api/reference/).
 *
 * Every property can be overridden from .env, e.g. `enablebanking.appId = xxxxx`.
 * Banks are linked in the app (Banche → Collega banca).
 */
class EnableBanking extends BaseConfig
{
    /** Application ID (Enable Banking Control Panel): also the `kid` of the JWT. */
    public string $appId = '';

    /** Private key (.pem) downloaded when registering the application. Empty = ROOTPATH/{appId}.pem */
    public string $keyFile = '';

    public string $baseUrl = 'https://api.enablebanking.com';

    /** Redirect URL registered on the application. Empty = site_url('banks/callback') */
    public string $redirectUrl = '';

    public string $country = 'IT';

    /** personal|business */
    public string $psuType = 'personal';

    /** Consent length requested to the bank, in days (capped by the bank's maximum). */
    public int $validDays = 90;

    /** Default "from" date of the import form, in days before today (banks allow 90 days, today included). */
    public int $defaultDaysBack = 89;

    /**
     * Same, for cards (cash_account_type CARD). Fineco answers card transactions one calendar month
     * at a time (cards are read month by month) and an empty list for months too far back:
     * September was no longer available on 2026-12-04.
     */
    public int $cardDaysBack = 60;

    /** Default "from" date of the import form for an account of this type (Y-m-d). */
    public function defaultDateFrom(?string $cashAccountType, ?int $now = null): string
    {
        $days = $cashAccountType === 'CARD' ? $this->cardDaysBack : $this->defaultDaysBack;

        return date('Y-m-d', strtotime("-{$days} days", $now ?? time()));
    }

    /** Only transactions in this currency are imported. */
    public string $currency = 'EUR';

    /**
     * Service answering the public IP address as plain text, used for the Psu-Ip-Address header
     * when the app is opened from a local address. Empty = never asked.
     */
    public string $publicIpUrl = 'https://api.ipify.org';

    /** HTTP timeout in seconds. */
    public int $timeout = 60;

    /** Seconds the list of banks is cached (0 = no cache). */
    public int $cacheTtl = 86400;

    public function keyPath(): string
    {
        return $this->keyFile !== '' ? $this->keyFile : ROOTPATH . $this->appId . '.pem';
    }

    public function redirect(): string
    {
        return $this->redirectUrl !== '' ? $this->redirectUrl : site_url('banks/callback');
    }
}

<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\EnableBanking;

/**
 * @internal
 */
final class EnableBankingConfigTest extends CIUnitTestCase
{
    public function testDefaultDateFromIsShorterForCards(): void
    {
        $config = new EnableBanking();
        $now    = strtotime('2026-12-04 12:00:00');

        $this->assertSame('2026-09-06', $config->defaultDateFrom(null, $now));     // 89 days
        $this->assertSame('2026-09-06', $config->defaultDateFrom('CACC', $now));
        $this->assertSame('2026-10-05', $config->defaultDateFrom('CARD', $now));   // 60 days
    }
}

<?php

namespace Tests\Unit;

use App\Validation\StatementFileRules;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class StatementFileRulesTest extends CIUnitTestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'stmt');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function testXlsxNeedsZipContentOnly(): void
    {
        // a ZIP header is enough, whatever MIME type fileinfo would guess
        file_put_contents($this->path, "PK\x03\x04rest");
        $this->assertTrue(StatementFileRules::isStatement($this->path, 'xlsx'));
        $this->assertTrue(StatementFileRules::isStatement($this->path, 'XLSX'));

        file_put_contents($this->path, "Data;Importo\n");
        $this->assertFalse(StatementFileRules::isStatement($this->path, 'xlsx'));
    }

    public function testCsvAndTxtAcceptedByExtension(): void
    {
        file_put_contents($this->path, "Data;Importo\n");
        $this->assertTrue(StatementFileRules::isStatement($this->path, 'csv'));
        $this->assertTrue(StatementFileRules::isStatement($this->path, 'txt'));
    }

    public function testOtherExtensionsRejected(): void
    {
        file_put_contents($this->path, "PK\x03\x04rest");
        $this->assertFalse(StatementFileRules::isStatement($this->path, 'xls'));
        $this->assertFalse(StatementFileRules::isStatement($this->path, 'zip'));
        $this->assertFalse(StatementFileRules::isStatement($this->path, ''));
    }
}

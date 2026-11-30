<?php

namespace Tests\Unit;

use App\Libraries\Import\StatementParser;
use App\Libraries\Import\StatementRow;
use App\Models\ImportProfileModel;
use CodeIgniter\Test\CIUnitTestCase;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * @internal
 */
final class StatementParserTest extends CIUnitTestCase
{
    private const FIXTURES = SUPPORTPATH . 'fixtures/';

    private StatementParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new StatementParser();
    }

    private function profile(array $overrides = []): array
    {
        return $overrides + ImportProfileModel::defaults();
    }

    public function testItalianSemicolonCsvWithPreamble(): void
    {
        $result = $this->parser->parse(self::FIXTURES . 'conto_semicolon.csv', 'csv', $this->profile([
            'skip_rows'  => 3,
            'col_date'   => 'Data contabile',
            'col_amount' => 'Importo',
            'col_payee'  => 'Descrizione',
        ]));

        $this->assertSame(['Data contabile', 'Data valuta', 'Descrizione', 'Importo'], $result->headers);
        $this->assertCount(5, $result->rows);
        $this->assertCount(2, $result->warnings); // "riga non valida" + "Saldo finale"

        $first = $result->rows[0];
        $this->assertSame('2026-11-03', $first->date);
        $this->assertSame(-45300, $first->amountMilli);
        $this->assertSame('PAGAMENTO POS ESSELUNGA; MILANO', $first->payee);
        $this->assertSame(5, $first->line);

        $this->assertSame(1250000, $result->rows[1]->amountMilli);
        $this->assertSame('2026-11-03', $result->dateFrom());
        $this->assertSame('2026-11-28', $result->dateTo());
    }

    public function testColumnsByLetterAndNumberAndMultipleMemo(): void
    {
        $result = $this->parser->parse(self::FIXTURES . 'conto_semicolon.csv', 'csv', $this->profile([
            'skip_rows'  => 3,
            'col_date'   => 'B',
            'col_amount' => '4',
            'col_payee'  => '',
            'col_memo'   => 'C, Data valuta',
        ]));

        $this->assertSame('PAGAMENTO POS ESSELUNGA; MILANO - 03/11/2026', $result->rows[0]->memo);
        $this->assertSame('', $result->rows[0]->payee);   // no payee column → empty, never taken from the memo
    }

    public function testDebitCreditWithDotDecimalsAndInvertedSign(): void
    {
        $profile = $this->profile([
            'delimiter'     => 'comma',
            'col_date'      => 'Data',
            'date_format'   => 'Y-m-d',
            'amount_mode'   => 'debit_credit',
            'col_debit'     => 'Dare',
            'col_credit'    => 'Avere',
            'decimal_sep'   => '.',
            'thousands_sep' => ',',
            'col_payee'     => 'Operazione',
        ]);

        $rows = $this->parser->parse(self::FIXTURES . 'carta_dare_avere.csv', 'csv', $profile)->rows;
        $this->assertSame([-12990, 8500, -1099000], array_map(static fn (StatementRow $r) => $r->amountMilli, $rows));

        $rows = $this->parser->parse(self::FIXTURES . 'carta_dare_avere.csv', 'csv', ['invert_sign' => true] + $profile)->rows;
        $this->assertSame(12990, $rows[0]->amountMilli);
    }

    public function testWindows1252Encoding(): void
    {
        $result = $this->parser->parse(self::FIXTURES . 'cp1252.csv', 'csv', $this->profile([
            'encoding'   => 'Windows-1252',
            'col_date'   => 'Data',
            'col_amount' => 'Importo',
            'col_payee'  => 'Descrizione',
        ]));

        $this->assertSame('CAFFÈ CITTÀ', $result->rows[0]->payee);
        $this->assertSame(-3500, $result->rows[0]->amountMilli);
    }

    public function testXlsxWithExcelSerialDatesAndNumericAmounts(): void
    {
        $sheet = (new Spreadsheet())->getActiveSheet();
        $sheet->fromArray([
            ['Data', 'Descrizione', 'Importo'],
            [ExcelDate::PHPToExcel(new \DateTime('2026-11-15')), 'SUPERMERCATO', -23.4],
            ['16/11/2026', 'STIPENDIO', 1500],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($sheet->getParent()))->save($path);

        try {
            $rows = $this->parser->parse($path, 'xlsx', $this->profile([
                'col_date'   => 'Data',
                'col_amount' => 'Importo',
                'col_payee'  => 'Descrizione',
            ]))->rows;
        } finally {
            unlink($path);
        }

        $this->assertCount(2, $rows);
        $this->assertSame('2026-11-15', $rows[0]->date);
        $this->assertSame(-23400, $rows[0]->amountMilli);
        $this->assertSame('2026-11-16', $rows[1]->date);
        $this->assertSame(1500000, $rows[1]->amountMilli);
    }

    public function testXlsxWithEmptyFirstColumnAndTitleRowsFindsHeaderByName(): void
    {
        $sheet = (new Spreadsheet())->getActiveSheet();
        $sheet->setCellValue('B1', 'Movimenti conto');           // title, then a blank row
        $sheet->fromArray([
            ['Data', 'Descrizione', 'Importo'],
            ['03/11/2026', 'ESSELUNGA', -45.3],
        ], null, 'B3');                                           // column A empty
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($sheet->getParent()))->save($path);

        try {
            $byName = $this->parser->parse($path, 'xlsx', $this->profile(['col_date' => 'Data', 'col_amount' => 'Importo', 'col_payee' => 'Descrizione']));
            $byLetter = $this->parser->parse($path, 'xlsx', $this->profile(['skip_rows' => 2, 'col_date' => 'B', 'col_amount' => 'D', 'col_payee' => 'C']));
        } finally {
            unlink($path);
        }

        foreach ([$byName, $byLetter] as $result) {
            $this->assertSame(['', 'Data', 'Descrizione', 'Importo'], $result->headers);
            $this->assertCount(1, $result->rows);
            $this->assertSame('2026-11-03', $result->rows[0]->date);
            $this->assertSame(-45300, $result->rows[0]->amountMilli);
            $this->assertSame('ESSELUNGA', $result->rows[0]->payee);
            $this->assertSame(4, $result->rows[0]->line);
        }
    }

    public function testLongMultilineHeaderMatchesIgnoringWhitespace(): void
    {
        $long  = "Data contabile dell'operazione\n(gg/mm/aaaa) come riportata nell'estratto conto ufficiale della banca emittente";
        $sheet = (new Spreadsheet())->getActiveSheet();
        $sheet->fromArray([[$long, 'Importo'], ['03/11/2026', -1]]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($sheet->getParent()))->save($path);

        try {
            $result = $this->parser->parse($path, 'xlsx', $this->profile([
                'col_date'   => str_replace("\n", ' ', strtoupper($long)),   // pasted on one line, different case
                'col_amount' => 'importo',
            ]));
        } finally {
            unlink($path);
        }

        $this->assertGreaterThan(100, mb_strlen($long));
        $this->assertSame(str_replace("\n", ' ', $long), $result->headers[0]);
        $this->assertSame('2026-11-03', $result->rows[0]->date);
    }

    public function testMissingColumnErrorDescribesHeaderRow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('intestazione letta alla riga 1: A: Data, B: Descrizione, C: Importo');

        $this->parser->parse(self::FIXTURES . 'cp1252.csv', 'csv', $this->profile(['encoding' => 'Windows-1252', 'col_date' => 'Datta', 'col_amount' => 'Importo']));
    }

    public function testWholeHeaderLineInSingleColumnFieldGivesClearError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Nel campo della colonna 'data' va indicata una sola colonna, non l'elenco delle intestazioni: scegli una tra 'Data', 'Descrizione', 'Importo'");

        $this->parser->parse(self::FIXTURES . 'cp1252.csv', 'csv', $this->profile([
            'encoding'   => 'Windows-1252',
            'col_date'   => 'Data,Descrizione,Importo',
            'col_amount' => 'Importo',
        ]));
    }

    public function testOptionalCheckDateColumn(): void
    {
        $profile = $this->profile([
            'delimiter'      => 'comma',
            'col_date'       => 'Data Val.',
            'col_check_date' => 'Data Op.',
            'col_amount'     => 'Importo',
            'col_memo'       => 'Causale,Descrizione',
        ]);

        $result = $this->parser->parse(self::FIXTURES . 'ca_two_dates.csv', 'csv', $profile);

        $this->assertSame('2026-08-27', $result->rows[0]->date);
        $this->assertSame('2026-08-31', $result->rows[0]->checkDate);
        $this->assertSame(-500000, $result->rows[0]->amountMilli);
        $this->assertSame('2026-08-27', $result->dateFrom());     // main date
        $this->assertSame('2026-08-31', $result->periodFrom());   // statement period on the check date
        $this->assertSame('2026-09-02', $result->periodTo());
        $this->assertSame('2026-08-27', min($result->allDates()));

        $withoutCheck = $this->parser->parse(self::FIXTURES . 'ca_two_dates.csv', 'csv', ['col_check_date' => ''] + $profile);
        $this->assertNull($withoutCheck->rows[0]->checkDate);
        $this->assertSame('2026-08-27', $withoutCheck->periodFrom());
    }

    public function testUnknownColumnThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parse(self::FIXTURES . 'cp1252.csv', 'csv', $this->profile(['col_date' => 'Inesistente', 'col_amount' => 'Importo']));
    }

    #[DataProvider('amounts')]
    public function testParseAmount(string $input, string $dec, string $tho, ?int $expected): void
    {
        $this->assertSame($expected, $this->parser->parseAmount($input, $dec, $tho));
    }

    public static function amounts(): iterable
    {
        yield ['1.234,56', ',', '.', 1234560];
        yield ['-1.234,56', ',', '.', -1234560];
        yield ['€ 12,5', ',', '.', 12500];
        yield ['(12,50)', ',', '.', -12500];
        yield ['12,50-', ',', '.', -12500];
        yield ['+0,01', ',', '.', 10];
        yield ['1,234.56', '.', ',', 1234560];
        yield ['1 234,56', ',', ' ', 1234560];
        yield ['0,0005', ',', '.', 1];
        yield ['', ',', '.', null];
        yield ["'-47,80", ',', '.', -47800];              // Excel text marker
        yield ["'2.025,00", ',', '.', 2025000];
        yield ["1'234.50", '.', "'", 1234500];          // apostrophe as thousands separator still works
    }

    public function testImportIdsAreDeterministicAndDistinguishDuplicates(): void
    {
        $make = static fn () => [
            new StatementRow(0, 1, '2026-11-05', -1200, 'CAFFE BAR', ''),
            new StatementRow(1, 2, '2026-11-05', -1200, 'CAFFE BAR', ''),
        ];

        $a = $make();
        $b = $make();
        StatementRow::assignImportIds($a, 'acc-1');
        StatementRow::assignImportIds($b, 'acc-1');

        $this->assertSame($a[0]->importId, $b[0]->importId);
        $this->assertNotSame($a[0]->importId, $a[1]->importId);
        $this->assertSame(36, strlen($a[0]->importId));
        $this->assertStringStartsWith('CI4:', $a[0]->importId);
    }
}

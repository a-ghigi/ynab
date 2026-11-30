<?php

namespace Tests\Unit;

use App\Models\ImportProfileModel;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionProperty;

/**
 * Runs the model validation rules (minus the DB-bound is_unique) on form-like input.
 *
 * @internal
 */
final class ProfileValidationTest extends CIUnitTestCase
{
    private function validate(array $input): array
    {
        $rules = (new ReflectionProperty(ImportProfileModel::class, 'validationRules'))->getDefaultValue();
        $rules['name'] = str_replace('|is_unique[import_profiles.name,id,{id}]', '', $rules['name']);

        $validation = service('validation', null, false);
        $validation->setRules($rules)->run(ImportProfileModel::fromInput($input));

        return $validation->getErrors();
    }

    private function valid(): array
    {
        return ['name' => 'Banca', 'col_date' => 'Data', 'col_amount' => 'Importo'] + ImportProfileModel::defaults();
    }

    public function testDefaultsAreValid(): void
    {
        $this->assertSame([], $this->validate($this->valid()));
    }

    public function testSeparatorsAndDelimiters(): void
    {
        foreach ([',', '.'] as $dec) {
            $this->assertSame([], $this->validate(['decimal_sep' => $dec] + $this->valid()), "decimal {$dec}");
        }
        foreach ([',', '.', ' ', "'", ''] as $tho) {
            $this->assertSame([], $this->validate(['thousands_sep' => $tho] + $this->valid()), "thousands '{$tho}'");
        }
        foreach (['auto', 'semicolon', 'comma', 'tab', 'pipe'] as $d) {
            $this->assertSame([], $this->validate(['delimiter' => $d] + $this->valid()), "delimiter {$d}");
        }

        $this->assertArrayHasKey('decimal_sep', $this->validate(['decimal_sep' => ';'] + $this->valid()));
        $this->assertArrayHasKey('delimiter', $this->validate(['delimiter' => ';'] + $this->valid()));
    }

    public function testRequiredFields(): void
    {
        $errors = $this->validate(['name' => '', 'col_date' => '', 'col_amount' => ''] + $this->valid());

        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('col_date', $errors);
        $this->assertArrayHasKey('col_amount', $errors);
    }

    public function testDebitCreditDoesNotNeedAmountColumn(): void
    {
        $errors = $this->validate(['amount_mode' => 'debit_credit', 'col_amount' => '', 'col_debit' => 'Dare', 'col_credit' => 'Avere'] + $this->valid());

        $this->assertSame([], $errors);
    }

    public function testCheckboxesDefaultToFalse(): void
    {
        $data = ImportProfileModel::fromInput(['name' => 'x']);

        $this->assertFalse($data['has_header']);
        $this->assertFalse($data['invert_sign']);
        $this->assertNull($data['default_plan_id']);
    }

    /**
     * Form input must survive the model casts used on insert/update (no DB query is made).
     */
    public function testFormInputPassesModelCasts(): void
    {
        // lazy connection: never opened because no query runs
        $db        = \Config\Database::connect(['DBDriver' => 'MySQLi', 'hostname' => 'localhost', 'database' => 'none', 'username' => '', 'password' => ''], false);
        $model     = new ImportProfileModel($db);
        $transform = new \ReflectionMethod($model, 'transformDataToArray');

        foreach (['insert', 'update'] as $type) {
            $row = $transform->invoke($model, ImportProfileModel::fromInput(['has_header' => '1', 'skip_rows' => '3'] + $this->valid()) + ['id' => 5], $type);

            $this->assertSame(1, $row['has_header']);
            $this->assertSame(0, $row['invert_sign']);
            $this->assertSame('3', $row['skip_rows']);
        }
    }
}

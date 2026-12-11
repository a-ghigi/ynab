<?php

namespace Tests\Unit;

use App\Models\BankAccountModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class BankAccountOrderTest extends CIUnitTestCase
{
    public function testMovesUpAndDown(): void
    {
        $this->assertSame([2, 1, 3], BankAccountModel::reorder([1, 2, 3], 2, -1));
        $this->assertSame([1, 3, 2], BankAccountModel::reorder([1, 2, 3], 2, 1));
    }

    public function testStaysAtTheEdges(): void
    {
        $this->assertSame([1, 2, 3], BankAccountModel::reorder([1, 2, 3], 1, -1));
        $this->assertSame([1, 2, 3], BankAccountModel::reorder([1, 2, 3], 3, 1));
    }

    public function testIgnoresUnknownAccount(): void
    {
        $this->assertSame([1, 2, 3], BankAccountModel::reorder([1, 2, 3], 9, 1));
    }
}

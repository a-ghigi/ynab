<?php

namespace Tests\Unit;

use App\Models\ImportProfileModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class UserOrderedTest extends CIUnitTestCase
{
    public function testMovesUpAndDown(): void
    {
        $this->assertSame([2, 1, 3], ImportProfileModel::reorder([1, 2, 3], 2, -1));
        $this->assertSame([1, 3, 2], ImportProfileModel::reorder([1, 2, 3], 2, 1));
    }

    public function testStaysAtTheEdges(): void
    {
        $this->assertSame([1, 2, 3], ImportProfileModel::reorder([1, 2, 3], 1, -1));
        $this->assertSame([1, 2, 3], ImportProfileModel::reorder([1, 2, 3], 3, 1));
    }

    public function testIgnoresUnknownRow(): void
    {
        $this->assertSame([1, 2, 3], ImportProfileModel::reorder([1, 2, 3], 9, 1));
    }
}

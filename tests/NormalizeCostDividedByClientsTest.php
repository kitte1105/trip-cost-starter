<?php

use PHPUnit\Framework\TestCase;

final class NormalizeCostDividedByClientsTest extends TestCase
{
    public function testEqualUnitsSplitCostEqually(): void
    {
        $result = normalize_cost_divided_by_clients(120, [
            1 => 5,
            2 => 5,
            3 => 5,
        ]);

        self::assertSame('40.00', $result[1]['amount']);
        self::assertSame('40.00', $result[2]['amount']);
        self::assertSame('40.00', $result[3]['amount']);
        self::assertSame(1 / 3, $result[1]['share']);
    }

    public function testDifferentUnitsReceiveProportionalShares(): void
    {
        $result = normalize_cost_divided_by_clients(100, [
            1 => 1,
            2 => 3,
        ]);

        self::assertSame('25.00', $result[1]['amount']);
        self::assertSame('75.00', $result[2]['amount']);
        self::assertSame(0.25, $result[1]['share']);
        self::assertSame(0.75, $result[2]['share']);
    }

    public function testAllocatedAmountsAlwaysSumToTripCostInMinorUnits(): void
    {
        $cost = 123.47;
        $result = normalize_cost_divided_by_clients($cost, [
            10 => 7,
            20 => 11,
            30 => 13,
        ]);

        $allocated_units = array_sum(array_column($result, 'amount_units'));

        self::assertSame(12347, $allocated_units);
        self::assertSame('123.47', number_format($allocated_units / 100, 2, '.', ''));
    }

    public function testRemainderGoesToLargestFractionalRemainders(): void
    {
        $result = normalize_cost_divided_by_clients(0.02, [
            1 => 1,
            2 => 2,
            3 => 3,
        ]);

        self::assertSame(0, $result[1]['amount_units']);
        self::assertSame(1, $result[2]['amount_units']);
        self::assertSame(1, $result[3]['amount_units']);
    }

    public function testTiedRemaindersPreferLowerClientId(): void
    {
        $result = normalize_cost_divided_by_clients(0.01, [
            20 => 1,
            10 => 1,
        ]);

        self::assertSame(1, $result[10]['amount_units']);
        self::assertSame(0, $result[20]['amount_units']);
    }
}

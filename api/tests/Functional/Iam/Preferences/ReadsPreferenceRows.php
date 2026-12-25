<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

/**
 * Narrows what a query over `iam_user_preferences` returned to the one row a test expects, so an assertion
 * compares columns that are known to be there.
 */
trait ReadsPreferenceRows
{
    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array{id: string, theme: ?string, language: ?string, created_at: string, updated_at: string}
     */
    private function onlyRow(array $rows): array
    {
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $shaped = [];

        foreach (['theme', 'language'] as $preference) {
            $this->assertArrayHasKey($preference, $row);
            $value = $row[$preference];
            $this->assertTrue(null === $value || \is_string($value));
            $shaped[$preference] = $value;
        }

        foreach (['id', 'created_at', 'updated_at'] as $column) {
            $this->assertArrayHasKey($column, $row);
            $this->assertIsString($row[$column]);
            $shaped[$column] = $row[$column];
        }

        return $shaped;
    }
}

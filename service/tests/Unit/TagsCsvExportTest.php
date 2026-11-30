<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\TagsPlugin;
use Tests\TestCase;

/**
 * CSV export must neutralise spreadsheet formulas (CSV injection). tags has no league/csv, so
 * its export was plain fputcsv() and escaped nothing.
 */
class TagsCsvExportTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTILE_NAME = '=HYPERLINK("http://evil.example","click")';

    private const HOSTILE_DESCRIPTION = "@SUM(1+1)*cmd|' /C calc'!A0";

    private const HOSTILE_CATEGORY = "-2+3+cmd|' /C calc'!A0";

    public function test_csv_export_escapes_formula_cells(): void
    {
        $partition = IdentityPartition::create([
            'record_id' => 'tags-csv-partition',
            'name' => 'CSV Partition',
            'description' => 'CSV injection test',
        ]);
        $user = IdentityUser::create([
            'record_id' => 'tags-csv-user',
            'username' => 'tagscsvuser',
            'email' => 'tagscsv@example.com',
            'password_hash' => 'password',
            'partition_id' => $partition->record_id,
            'is_active' => true,
        ]);
        $user->setSystemUser(true);

        Tag::create([
            'record_id' => (string) \Str::uuid(),
            'name' => self::HOSTILE_NAME,
            'description' => self::HOSTILE_DESCRIPTION,
            'category' => self::HOSTILE_CATEGORY,
            'partition_id' => $partition->record_id,
            'created_by' => $user->record_id,
            'is_public' => true,
        ]);

        $export = (new TagsPlugin)->exportTags($user, [], 'csv');

        $rows = self::parseCsv($export['data']);
        $this->assertCount(2, $rows, 'header + one tag');
        $row = array_combine($rows[0], $rows[1]);

        $this->assertSame("'".self::HOSTILE_NAME, $row['Name']);
        $this->assertSame("'".self::HOSTILE_DESCRIPTION, $row['Description']);
        $this->assertSame("'".self::HOSTILE_CATEGORY, $row['Category']);
        $this->assertSame('Yes', $row['Is Public']);
    }

    /**
     * @return list<list<string|null>>
     */
    private static function parseCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }
}

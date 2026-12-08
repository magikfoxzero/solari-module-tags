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
        $this->assertSame('Partition', $row['Kind']);
    }

    /**
     * The export names each tag's kind (TAGKIND-7, coverage/tags.md TAG-10): a "Kind" column,
     * System / Partition / Personal, in place of "Is Public" and "Is System" (whose Yes/No a reader
     * had to combine, and which said "public" for a tag seen in one partition).
     */
    public function test_csv_export_names_each_tags_kind(): void
    {
        IdentityPartition::create(['record_id' => 'tags-kind-partition', 'name' => 'Kind Partition']);
        $user = IdentityUser::create([
            'record_id' => 'tags-kind-user', 'username' => 'tagskinduser', 'email' => 'tagskind@example.com',
            'password_hash' => 'password', 'partition_id' => 'tags-kind-partition', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        foreach (['A system tag' => [true, true], 'A partition tag' => [true, false], 'A personal tag' => [false, false]] as $name => [$public, $system]) {
            Tag::forceCreate([
                'record_id' => (string) \Str::uuid(), 'name' => $name, 'partition_id' => 'tags-kind-partition',
                'created_by' => $user->record_id, 'is_public' => $public, 'is_system' => $system,
            ]);
        }

        $rows = self::parseCsv((new TagsPlugin)->exportTags($user, [], 'csv')['data']);
        $header = array_shift($rows);
        $kinds = [];
        foreach ($rows as $row) {
            $row = array_combine($header, $row);
            $kinds[$row['Name']] = $row['Kind'];
        }

        ksort($kinds);
        $this->assertSame(['A partition tag' => 'Partition', 'A personal tag' => 'Personal', 'A system tag' => 'System'], $kinds);
        $this->assertNotContains('Is Public', $header);
        $this->assertNotContains('Is System', $header);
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

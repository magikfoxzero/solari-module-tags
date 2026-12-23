<?php

namespace Tests\Property;

// test-backend bind-mounts the local core (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/Crud/CrudRandom.php';
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyIterationsRollBack.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Tests\Property\Support\Crud\CrudRandom;
use NewSolari\Core\Tests\Property\Support\PropertyIterationsRollBack;
use PHPUnit\Framework\Attributes\Test;
use Tests\Property\Support\SignedInWorld;
use Tests\TestCase;

/**
 * A tag's usage_count is its live uses, counted when read, on every route that answers it (the
 * owner's answer W4-13, 2026-12-05; TIER3-2; coverage/tags.md TAG-03).
 *
 * Generated tags of both partitions (every owner, public or not, some deleted) and links to them of
 * every kind: uses (a live `tagged_with` row aimed at the tag, target_type 'tag', in the tag's
 * partition, from records of several types) and the links that are not uses - a removed one, one
 * stored in the other partition, another relationship type, a target that is not a tag, the tag as
 * the source. Then rounds of reads by A's owner, member and partition admin, B's member and the
 * system user (in A or selecting B), with links added and removed between the rounds: list,
 * search, export (JSON and CSV), statistics and show answer exactly the readable tags of the working
 * partition, each with usage_count = the reference's count of its uses (never negative);
 * total_usage is their sum and most_used_tags the first ten by uses, ties in name order. Names are
 * drawn so that name order is not id order (the tie rule is visible).
 *
 * Every outcome the gate names is reached by construction: case 0 is directed (each link kind on
 * one tag, a tag of B and a deleted tag with uses, a tie); the rest are drawn.
 */
class TagsUsageCountPropertyTest extends TestCase
{
    use PropertyIterationsRollBack;
    use RefreshDatabase;
    use SignedInWorld;

    private const KINDS = ['use', 'removed', 'other partition', 'other relationship', 'not a tag target', 'tag as source'];

    private const SOURCE_TYPES = ['note', 'blocknote', 'reference_material', 'prompt', 'person'];

    private const WORDS = ['kilo', 'alpha', 'tango', 'delta', 'oscar', 'bravo', 'mike', 'echo', 'zulu', 'golf', 'india', 'lima'];

    /** @var array<string, int> */
    private array $reached = [];

    /** @var array<string, array{partition: string, owner: string, public: bool, deleted: bool, name: string}> */
    private array $tags = [];

    /** @var array<string, array{tag: string, kind: string, live: bool}> link record_id => what it is */
    private array $links = [];

    private int $serial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSignedInWorld('tags', 'Tag');
    }

    #[Test]
    public function test_usage_count_is_the_live_links_on_every_read_path(): void
    {
        $master = new CrudRandom(self::masterSeed());
        $count = self::iterationCount(20);
        for ($i = 0; $i < $count; $i++) {
            $caseSeed = $master->seed();
            self::rolledBack(fn () => $this->usageCase($caseSeed, $i));
        }
        foreach ([...array_map(fn (string $k) => "link: {$k}", self::KINDS), 'link removed between reads', 'link added between reads',
            'several uses', 'no uses', 'tie in most_used', 'unreadable tag left out', 'deleted tag left out', 'other partition read'] as $outcome) {
            $this->assertArrayHasKey($outcome, $this->reached, "never reached: {$outcome}; reached ".json_encode($this->reached));
        }
    }

    private function usageCase(int $caseSeed, int $index): void
    {
        $r = new CrudRandom($caseSeed);
        $this->tags = [];
        $this->links = [];
        $a = self::partitionA();
        $b = self::partitionB();

        if ($index === 0) {
            // directed: A's owner's public tag with one link of every kind (one use) and a second
            // use, A's member's private tag with two uses (a tie with the first), a tag of B with a
            // use, a deleted tag with a use, A's admin's tag with none
            $first = $this->tag($r, $a, 'a_owner', true, false);
            foreach (self::KINDS as $kind) {
                $this->link($r, $first, $kind);
            }
            $this->link($r, $first, 'use');
            $second = $this->tag($r, $a, 'a_member', false, false);
            $this->link($r, $second, 'use');
            $this->link($r, $second, 'use');
            $this->link($r, $this->tag($r, $b, 'b_member', false, false), 'use');
            $this->link($r, $this->tag($r, $a, 'a_owner', false, true), 'use');
            $this->tag($r, $a, 'a_admin', false, false);
        } else {
            $n = $r->int(1, 9);
            for ($k = 0; $k < $n; $k++) {
                $owner = $r->pick(['a_owner', 'a_member', 'a_admin', 'sys', 'b_member']);
                $partition = $owner === 'b_member' || ($owner === 'sys' && $r->chance(0.3)) ? $b : $a;
                $tag = $this->tag($r, $partition, $owner, $r->chance(0.4), $r->chance(0.1));
                $links = $r->pick([0, $r->int(1, 3), $r->int(1, 6)]);
                for ($l = 0; $l < $links; $l++) {
                    $this->link($r, $tag, $r->weighted(['use' => 6, 'removed' => 2, 'other partition' => 1, 'other relationship' => 1, 'not a tag target' => 1, 'tag as source' => 1]));
                }
            }
        }

        $where = "case {$index} (seed ".self::masterSeed().", case seed {$caseSeed})";
        $views = [['a_owner', null], ['a_member', null], ['a_admin', null], ['b_member', null], ['sys', null], ['sys', $b]];
        $rounds = $index === 0 ? 2 : $r->int(1, 3);
        for ($round = 0; $round < $rounds; $round++) {
            if ($round > 0) {
                $this->changeLinks($r, $index === 0);
            }
            $chosen = $index === 0 ? $views : array_map(fn () => $r->pick($views), range(1, 3));
            foreach ($chosen as [$actor, $header]) {
                $this->checkReads($actor, $header, "{$where}, round {$round}");
            }
        }
    }

    /** Between two rounds: a live link removed and a link added (case 0: a use of each). */
    private function changeLinks(CrudRandom $r, bool $directed): void
    {
        $live = array_keys(array_filter($this->links, fn (array $l) => $l['live'] && ($l['kind'] === 'use' || ! $directed)));
        if ($live !== []) {
            $id = $r->pick($live);
            // as a soft delete does (the model's lookup is scoped to the last request's partition)
            $this->assertSame(1, DB::table('entity_relationships')->where('record_id', $id)->update(['deleted' => true]));
            $this->links[$id]['live'] = false;
            $this->reached['link removed between reads'] = 1;
        }
        $tags = array_keys($this->tags);
        if ($tags !== []) {
            $this->link($r, $r->pick($tags), $directed ? 'use' : $r->weighted(['use' => 3, 'removed' => 1, 'other partition' => 1]));
            $this->reached['link added between reads'] = 1;
        }
    }

    private function checkReads(string $actor, ?string $header, string $where): void
    {
        $working = $this->workingPartition($actor, $header);
        $who = "{$where} as {$actor}".($header !== null ? " in {$header}" : '');
        if ($working === self::partitionB()) {
            $this->reached['other partition read'] = 1;
        }

        // the reference: the readable tags of the working partition and their uses
        $expected = [];
        foreach ($this->tags as $id => $tag) {
            if ($tag['partition'] !== $working) {
                continue;
            }
            if ($tag['deleted']) {
                $this->reached['deleted tag left out'] = 1;

                continue;
            }
            if (! $this->mayRead($actor, $working, $tag['partition'], $this->actors[$tag['owner']]['id'], $tag['public'])) {
                $this->reached['unreadable tag left out'] = 1;

                continue;
            }
            $expected[$id] = $this->uses($id);
            $this->reached[$expected[$id] === 0 ? 'no uses' : ($expected[$id] > 1 ? 'several uses' : 'one use')] = 1;
        }
        ksort($expected);

        foreach (['list' => 'api/tags?per_page=100', 'search' => 'api/tags/search?q=Tag&per_page=100', 'export' => 'api/tags/export?format=json'] as $route => $uri) {
            [$status, $json, $text] = $this->send($actor, $header, 'GET', $uri);
            $this->assertSame(200, $status, "{$who}: {$route}: {$text}");
            $items = $route === 'export' ? ($json['result']['export']['data'] ?? null) : ($json['result']['tags'] ?? null);
            $this->assertIsArray($items, "{$who}: {$route}: {$text}");
            $this->assertSame($expected, $this->countsOf($items), "{$who}: {$route}: id => usage_count");
        }

        [$status, $json, $text] = $this->send($actor, $header, 'GET', 'api/tags/export?format=csv');
        $this->assertSame(200, $status, "{$who}: export csv: {$text}");
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), array_values(array_filter(preg_split('/\r?\n/', (string) ($json['result']['export']['data'] ?? '')) ?: [], fn (string $l) => $l !== '')));
        $column = array_search('Usage Count', $rows[0] ?? [], true);
        $this->assertIsInt($column, "{$who}: export csv: no Usage Count column: {$text}");
        $csv = [];
        foreach (array_slice($rows, 1) as $row) {
            $csv[(string) $row[0]] = (int) $row[$column];
        }
        ksort($csv);
        $this->assertSame($expected, $csv, "{$who}: export csv: id => Usage Count");

        [$status, $json, $text] = $this->send($actor, $header, 'GET', 'api/tags/stats');
        $this->assertSame(200, $status, "{$who}: stats: {$text}");
        $stats = $json['result']['statistics'] ?? [];
        $this->assertSame(array_sum($expected), $stats['total_usage'] ?? null, "{$who}: stats: total_usage");
        // the most used first, equal uses in name order
        $ranked = array_keys($expected);
        usort($ranked, fn (string $x, string $y) => [$expected[$y], $this->tags[$x]['name']] <=> [$expected[$x], $this->tags[$y]['name']]);
        $ranked = array_slice($ranked, 0, 10);
        $counts = array_values(array_map(fn (string $id) => $expected[$id], $ranked));
        if (count($counts) !== count(array_unique($counts))) {
            $this->reached['tie in most_used'] = 1;
        }
        $mostUsed = $stats['most_used_tags'] ?? null;
        $this->assertIsArray($mostUsed, "{$who}: stats: {$text}");
        $this->assertSame([$ranked, $counts], [array_column($mostUsed, 'record_id'), array_column($mostUsed, 'usage_count')], "{$who}: stats: most_used_tags");

        foreach ($this->tags as $id => $tag) {
            [$status, $json, $text] = $this->send($actor, $header, 'GET', "api/tags/{$id}");
            if (array_key_exists($id, $expected)) {
                $this->assertSame(200, $status, "{$who}: show {$id}: {$text}");
                $this->assertSame($expected[$id], $json['result']['tag']['usage_count'] ?? 'missing', "{$who}: show {$id}: usage_count");
            } else {
                $this->assertContains($status, [403, 404], "{$who}: show {$id}, not readable: {$text}");
            }
        }
    }

    /** The reference: the live uses of $tagId. */
    private function uses(string $tagId): int
    {
        return count(array_filter($this->links, fn (array $l) => $l['tag'] === $tagId && $l['kind'] === 'use' && $l['live']));
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<string, mixed> record_id => usage_count, by id
     */
    private function countsOf(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $this->assertIsArray($item);
            $out[(string) ($item['record_id'] ?? '?')] = $item['usage_count'] ?? 'missing';
        }
        ksort($out);

        return $out;
    }

    private function tag(CrudRandom $r, string $partition, string $owner, bool $public, bool $deleted): string
    {
        $this->serial++;
        $id = sprintf('t32-tag-%05d', $this->serial);
        // a word first: name order is not id order (the tie rule of most_used_tags shows)
        $name = 'Tag '.$r->pick(self::WORDS).' '.$this->serial;
        DB::table('tags')->insert([
            'record_id' => $id, 'name' => $name, 'partition_id' => $partition, 'created_by' => $this->actors[$owner]['id'],
            'is_public' => $public, 'is_system' => false, 'deleted' => $deleted, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->tags[$id] = ['partition' => $partition, 'owner' => $owner, 'public' => $public, 'deleted' => $deleted, 'name' => $name];

        return $id;
    }

    /** A link of $kind about $tagId (only 'use' is a use). */
    private function link(CrudRandom $r, string $tagId, string $kind): void
    {
        $this->serial++;
        $partition = $this->tags[$tagId]['partition'];
        $source = $r->pick(self::SOURCE_TYPES);
        $row = [
            'source_type' => $source, 'source_id' => sprintf('t32-src-%05d', $this->serial), 'target_type' => 'tag', 'target_id' => $tagId,
            'relationship_type' => 'tagged_with', 'partition_id' => $partition, 'created_by' => $this->actors['sys']['id'],
        ];
        $row = match ($kind) {
            'other partition' => ['partition_id' => $partition === self::partitionA() ? self::partitionB() : self::partitionA()] + $row,
            'other relationship' => ['relationship_type' => $r->pick(['related_to', 'references', 'mentions'])] + $row,
            // (not 'Tag': MySQL's collation compares it equal to 'tag', SQLite's does not)
            'not a tag target' => ['target_type' => $r->pick(['tags', 'note', 'tag_group'])] + $row,
            'tag as source' => ['source_type' => 'tag', 'source_id' => $tagId, 'target_type' => $source, 'target_id' => $row['source_id']] + $row,
            default => $row,
        };
        $link = EntityRelationship::create($row);
        if ($kind === 'removed') {
            $link->delete();
        }
        $this->links[(string) $link->record_id] = ['tag' => $tagId, 'kind' => $kind, 'live' => $kind !== 'removed'];
        $this->reached["link: {$kind}"] = 1;
    }
}

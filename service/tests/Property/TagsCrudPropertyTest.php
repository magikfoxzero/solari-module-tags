<?php

namespace Tests\Property;

// the generic CRUD harness: test-backend bind-mounts the local core (webos/packages/core, tests
// included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/Crud/CrudPropertyTestCase.php';

use NewSolari\Core\Tests\Property\Support\Crud\CrudField;
use NewSolari\Core\Tests\Property\Support\Crud\CrudPropertyTestCase;
use NewSolari\Core\Tests\Property\Support\Crud\CrudSpec;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tags through the generic CRUD harness (core tests/Property/Support/Crud): generated
 * create / read / update / delete / restore / list / search / export sequences by five actors over
 * two partitions, compared after every step with the reference model.
 *
 * The field spec is written from StoreTagRequest / UpdateTagRequest (they validate first), the
 * plugin's getValidationRules() (validateData runs after them: description max:255 there, the
 * column's size, though the requests allow 500), the tags migrations (a name is unique per
 * partition and kind, deleted tags included: $uniqueScope) and createTagWithRelations (never is_system). usage_count is
 * counted when read (W4-13: the tag's live tagged_with links), no column since migration
 * 2026_12_06_000900, so no field of the spec (a field is a column): a body's usage_count is
 * ignored (extraInjections) and every answer's tag carries 0 ($itemCheck), as the harness links
 * nothing to a tag (the counting itself: TagsUsageCountPropertyTest).
 */
class TagsCrudPropertyTest extends CrudPropertyTestCase
{
    protected function crudSpec(): CrudSpec
    {
        $spec = new CrudSpec(
            module: 'tags',
            basePath: 'api/tags',
            table: 'tags',
            modelClass: Tag::class,
            permissionPrefix: 'tags',
            itemKey: 'tag',
            listKey: 'tags',
            fields: [
                CrudField::string('name', 100)->required()->uniqueInPartition()->searchable(),
                CrudField::string('description', 255)->searchable(),
                CrudField::color('color')->searchable(),
                CrudField::string('icon', 50)->searchable(),
                CrudField::string('category', 100)->searchable(),
                CrudField::bool('is_public'),
                CrudField::bool('is_system')->readOnly(),
                CrudField::string('source_plugin', 64)->createOnly(),
                CrudField::string('source_record_id', 36)->createOnly(),
            ],
            seedBody: ['name' => 'seed tag', 'description' => 'seeded text', 'color' => '#abc'],
        );
        $spec->sourceTracking = true;
        // a name is unique by kind (TAGKIND-7, coverage/tags.md TAG-08): system and partition tags
        // share the partition's name space, each member's personal tags are their own (the
        // migration 2026_12_08_000600's name_scope; Tag::nameScopeFor())
        $spec->uniqueScope = fn (array $fields, string $owner): string => ($fields['is_system'] ?? false) === true || ($fields['is_public'] ?? false) === true
            ? '' : $owner;
        $spec->extraInjections = [['is_system', true], ['usage_count', 999]];
        // counted, never stored or taken from a body: no links here, so 0 in every answer
        $spec->itemCheck = fn ($m, string $userId, array $rec, array $item, string $op): ?string => ($item['usage_count'] ?? null) === 0
            ? null : 'usage_count '.json_encode($item['usage_count'] ?? 'missing').' (expected 0: no record is tagged with it)';
        $spec->excluded = 'system tags (none can be made through the API; their guard has its own tests), links to tags (usage_count: TagsUsageCountPropertyTest), statistics, shares';

        $spec->coreColumnFilters = true; // core's column rule on every filterable column (FILT-6)
        return $spec;
    }

    #[Test]
    public function test_crud_sequences_match_the_reference_model(): void
    {
        $this->runCrudProperty(30);
    }
}

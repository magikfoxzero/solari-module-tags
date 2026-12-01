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
 * column's size, though the requests allow 500), the create_tags migration (a name is unique per
 * partition, deleted tags included) and createTagWithRelations (usage_count 0, never is_system).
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
                CrudField::int('usage_count', 0, 4294967295)->default(0)->readOnly(),
                CrudField::string('source_plugin', 64)->createOnly(),
                CrudField::string('source_record_id', 36)->createOnly(),
            ],
            seedBody: ['name' => 'seed tag', 'description' => 'seeded text', 'color' => '#abc'],
        );
        $spec->sourceTracking = true;
        $spec->extraInjections = [['is_system', true], ['usage_count', 999]];
        $spec->excluded = 'system tags (none can be made through the API; their guard has its own tests), usage counting by other apps, statistics, shares';

        return $spec;
    }

    #[Test]
    public function test_crud_sequences_match_the_reference_model(): void
    {
        $this->runCrudProperty(30);
    }
}

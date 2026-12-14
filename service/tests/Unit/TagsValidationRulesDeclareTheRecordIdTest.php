<?php

namespace Tests\Unit;

use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TagsPlugin::getValidationRules() is public: the rules it gives declare record_id, an optional string of at most
 * 36 characters (a uuid), beside the fields a caller sends. MiniAppBase::validateData() takes record_id out of the
 * data before it validates, so the rule is seen only by a reader of the rules themselves, as this test is.
 * (MUT8-KNOW, 2026-12-12: the equivalence of the rule's removal rested on validateData() being its only reader;
 * MUT-8 "Who can reach a method": a public method's readers are not only its callers in src.)
 */
class TagsValidationRulesDeclareTheRecordIdTest extends TestCase
{
    #[Test]
    public function test_the_rules_declare_record_id_as_an_optional_uuid_string(): void
    {
        $rules = (new TagsPlugin)->getValidationRules();

        $this->assertArrayHasKey('record_id', $rules);
        $this->assertSame('sometimes|string|max:36', $rules['record_id']);
    }
}

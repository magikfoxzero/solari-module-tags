<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tag's public methods - its static name-scope rule, its accessors and its local scope - are part of
 * its interface: each is called here directly, from outside the model and with instance syntax, and
 * its result checked. A method that became protected would route the call through Model::__call to
 * the query builder, which has no such method (BadMethodCallException). Eloquent's own calls
 * (an accessor read as a property, a scope as $query->withUsageCount()) run in the model's scope and
 * do not show that (MUT8-KNOW2, wave 8: the coordinator's rulings of 15:52 and 15:55).
 */
class PublicMethodsCallableDirectlyTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function methods(): array
    {
        $names = ['Tag::nameScopeFor', 'Tag::getUsageCountAttribute', 'Tag::scopeWithUsageCount', 'Tag::getTagTypeAttribute'];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[Test]
    #[DataProvider('methods')]
    public function test_the_method_is_callable_directly_and_returns_its_value(string $name): void
    {
        [$class, $method] = explode('::', $name);
        $this->{'check'.$class.ucfirst($method)}();
    }

    private function checkTagNameScopeFor(): void
    {
        $tag = new Tag;
        $this->assertSame('user-1', $tag->nameScopeFor(false, false, 'user-1'), 'a personal tag: its creator\'s');
        $this->assertSame('', $tag->nameScopeFor(false, true, 'user-1'), 'a partition tag: the partition\'s');
        $this->assertSame('', $tag->nameScopeFor(true, false, 'user-1'), 'a system tag: the partition\'s');
    }

    private function checkTagGetUsageCountAttribute(): void
    {
        $tag = new Tag;
        $tag->setRawAttributes(['record_id' => 'tag-1', 'partition_id' => 'p-1', 'name' => 'Loaded', 'usage_count' => 7]);

        $this->assertSame(7, $tag->getUsageCountAttribute());
    }

    private function checkTagScopeWithUsageCount(): void
    {
        $query = Tag::query();

        (new Tag)->scopeWithUsageCount($query);

        $this->assertInstanceOf(Builder::class, $query);
        $sql = $query->toSql();
        $this->assertStringContainsString('count(*)', $sql);
        $this->assertStringContainsString('"usage_count"', str_replace('`', '"', $sql));
    }

    private function checkTagGetTagTypeAttribute(): void
    {
        $this->assertSame('system', (new Tag)->forceFill(['is_system' => true, 'is_public' => false])->getTagTypeAttribute());
        $this->assertSame('partition', (new Tag)->forceFill(['is_system' => false, 'is_public' => true])->getTagTypeAttribute());
        $this->assertSame('personal', (new Tag)->forceFill(['is_system' => false, 'is_public' => false])->getTagTypeAttribute());
    }
}

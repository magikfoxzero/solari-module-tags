<?php

namespace NewSolari\Tags\Models;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Traits\HasUnifiedRelationships;
use NewSolari\Core\Entity\Traits\HasSourcePlugin;
use NewSolari\Core\Entity\Traits\Shareable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class Tag extends BaseEntity
{
    use HasUnifiedRelationships;
    use HasSourcePlugin;
    use Shareable;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tags';

    /**
     * Defaults of a new tag. is_system is false unless code sets it explicitly (forceFill); set
     * here so a new tag's response carries it like a stored one's.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_system' => false,
    ];

    /**
     * usage_count is computed when read (getUsageCountAttribute()), never stored: every answer
     * that carries a tag carries it.
     *
     * @var list<string>
     */
    protected $appends = [
        'usage_count',
    ];

    /**
     * name_scope is the database's, generated from the row (migration 2026_12_08_000600): the name
     * space of the unique name index, which no answer needs (is_system and is_public say the kind).
     *
     * @var list<string>
     */
    protected $hidden = [
        'name_scope',
    ];

    /**
     * The name space of a tag (TAGKIND-7, coverage/tags.md TAG-08): system and partition tags share
     * the partition's ('' - as the generated column tags.name_scope says), each member's personal
     * tags are their own (the creator's id). A name is unique within its partition and name space.
     */
    public static function nameScopeFor(bool $system, bool $public, string $createdBy): string
    {
        return $system || $public ? '' : $createdBy;
    }

    /** The refusal of a name taken in its name space: the unique rule's own text, wherever it is refused. */
    public const NAME_TAKEN = 'The name has already been taken.';

    /** The kind as a reader reads it (the CSV export's Kind column): System, Partition or Personal. */
    public function kindLabel(): string
    {
        return ucfirst($this->tag_type);
    }

    /**
     * A system tag is seen by everyone in its partition (TAGKIND-7's kinds), and the read rule
     * (RecordAccess) keys on is_public: so a system tag is stored shared, whatever the code making
     * it passed (is_system is set by code only: see $fillable).
     */
    protected static function booted(): void
    {
        static::saving(function (Tag $tag): void {
            if ($tag->is_system && ! $tag->is_public) {
                $tag->is_public = true;
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * Not is_system: it marks a tag the platform provides (the SPA shows a System badge and
     * offers Edit and Delete to system users only; only a system user may change or delete it:
     * TagsPlugin::systemTagRefusal()), so no input may set or clear it, whatever path it takes
     * (as Folder).
     *
     * @var list<string>
     */
    protected $fillable = [
        'record_id',
        'partition_id',
        'name',
        'description',
        'color',
        'icon',
        'category',
        'is_public',
        'created_by',
        'updated_by',
        'source_plugin',
        'source_record_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'record_id' => 'string',
        'name' => 'string',
        'description' => 'string',
        'color' => 'string',
        'icon' => 'string',
        'category' => 'string',
        'is_public' => 'boolean',
        'is_system' => 'boolean',
        'partition_id' => 'string',
        'created_by' => 'string',
        'updated_by' => 'string',
    ];

    /** @var array<string, string> */
    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'name' => 'required|string|max:100',
        'description' => 'nullable|string|max:255', // its column, in every layer (CRUD's R4: 500 here and in the requests)
        'color' => 'nullable|string|max:20',
        'icon' => 'nullable|string|max:50',
        'category' => 'nullable|string|max:100',
        'is_public' => 'boolean',
        'created_by' => 'sometimes|string|max:36|exists:identity_users,record_id',
        'updated_by' => 'nullable|string|max:36|exists:identity_users,record_id',
        'source_plugin' => 'nullable|string|max:64',
        'source_record_id' => 'nullable|string|max:36',
    ];

    /** A use of a tag: the link HasTags::attachTag() writes (HasTags::tags() reads), a record => this tag. */
    public const USE_RELATIONSHIP = 'tagged_with';

    public const USE_TARGET_TYPE = 'tag';

    /**
     * How many records are tagged with this tag, counted when read (the owner's answer W4-13,
     * 2026-12-05): its live uses. A use is an entity_relationships row of type 'tagged_with' whose
     * target is this tag (target_type 'tag', as HasTags::attachTag() writes it), not deleted, and
     * stored in the tag's partition: a link stored in another partition is not counted (the count
     * would tell this partition's readers about another tenant's records; core refuses such a link
     * between two models). Nothing stores the count: the usage_count column, which nothing kept up
     * to date (every tag showed 0 uses: TAG-03), is gone (migration 2026_12_06_000900).
     *
     * A query with withUsageCount() loads it with the row (the list, search, export and
     * statistics: one query); for a tag read without it (show, create, update) it is counted here.
     */
    public function getUsageCountAttribute(): int
    {
        $loaded = $this->attributes['usage_count'] ?? null;
        if (is_int($loaded)) {
            return $loaded;
        }
        if (is_numeric($loaded)) {
            return (int) $loaded;
        }

        return self::uses()
            ->where('entity_relationships.target_id', $this->record_id)
            ->where('entity_relationships.partition_id', $this->partition_id)
            ->count();
    }

    /**
     * Load usage_count with each row (getUsageCountAttribute()): the table's columns plus the
     * count of the tag's uses, as a correlated subquery.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithUsageCount(Builder $query): void
    {
        $query->addSelect(['usage_count' => self::uses()
            ->selectRaw('count(*)')
            ->whereColumn('entity_relationships.target_id', $this->qualifyColumn('record_id'))
            ->whereColumn('entity_relationships.partition_id', $this->qualifyColumn('partition_id'))]);
    }

    /** The live uses of any tag: entity_relationships' live 'tagged_with' rows aimed at a tag. */
    private static function uses(): \Illuminate\Database\Query\Builder
    {
        return DB::table('entity_relationships')
            ->where('entity_relationships.relationship_type', self::USE_RELATIONSHIP)
            ->where('entity_relationships.target_type', self::USE_TARGET_TYPE)
            ->where('entity_relationships.deleted', false);
    }

    /**
     * Get the tag with styling information.
     *
     * @return array{name: string, description: string|null, color: string, icon: string, category: string|null, usage_count: int, style: string, is_public: bool, is_system: bool}
     */
    public function getStyledTagAttribute(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'color' => $this->color ?? '#6b7280',
            'icon' => $this->icon ?? 'tag',
            'category' => $this->category,
            'usage_count' => $this->usage_count,
            'style' => 'background-color: '.($this->color ?? '#6b7280').'; color: white; padding: 4px 12px; border-radius: 6px; display: inline-flex; align-items: center; gap: 6px;',
            'is_public' => $this->is_public,
            'is_system' => $this->is_system,
        ];
    }

    /**
     * Get the tag's popularity level.
     */
    public function getPopularityLevelAttribute(): string
    {
        if ($this->usage_count >= 100) {
            return 'very_popular';
        } elseif ($this->usage_count >= 50) {
            return 'popular';
        } elseif ($this->usage_count >= 10) {
            return 'moderate';
        } elseif ($this->usage_count > 0) {
            return 'used';
        } else {
            return 'new';
        }
    }

    /**
     * The tag's kind (TAGKIND-7, coverage/tags.md TAG-10): 'system' (is_system: the platform's, seen
     * by everyone in the partition), 'partition' (is_public: shared in its partition) or 'personal'
     * (neither: its owner's, and whoever it is shared with). It said 'public' and 'private'.
     */
    public function getTagTypeAttribute(): string
    {
        if ($this->is_system) {
            return 'system';
        } elseif ($this->is_public) {
            return 'partition';
        } else {
            return 'personal';
        }
    }

    /**
     * Get the tag's display name with category.
     */
    public function getDisplayNameAttribute(): string
    {
        if ($this->category) {
            return $this->name.' ('.$this->category.')';
        }

        return $this->name;
    }
}

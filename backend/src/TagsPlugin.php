<?php

namespace NewSolari\Tags;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Tags\Models\Tag;
use Illuminate\Support\Facades\Log;

/**
 * @extends MiniAppBase<\NewSolari\Tags\Models\Tag>
 */
class TagsPlugin extends MiniAppBase
{
    /**
     * TagsPlugin constructor
     */
    public function __construct()
    {
        parent::__construct();

        $this->pluginId = 'tags-mini-app';
        $this->pluginName = 'Tags';
        $this->description = 'Manages tags for categorization and organization';
        $this->version = '1.0.0';

        $this->permissions = [
            'tags.create',
            'tags.read',
            'tags.update',
            'tags.delete',
            'tags.manage',
            'tags.export',
        ];

        $this->routes = [
            '/api/tags',
            '/api/tags/{id}',
            '/api/tags/search',
            '/api/tags/export',
        ];

        $this->database = [
            'migrations' => [
                'create_tags_table',
            ],
            'models' => [
                'Tag',
            ],
        ];
    }

    /**
     * Get the data model class
     */
    public function getDataModel(): string
    {
        return \NewSolari\Tags\Models\Tag::class;
    }

    /**
     * Get data validation rules
     *
     * No is_system: createDataItem()/updateDataItem() keep only validated fields, so data that
     * reaches them cannot set or clear it (as FoldersPlugin). A system tag is the platform's
     * (systemTagRefusal()); nothing creates one today, so there is no createSystemTag() — one
     * would set it explicitly (forceFill), never from input.
     *
     * @return array<string, string>
     */
    public function getValidationRules(): array
    {
        return [
            'record_id' => 'sometimes|string|max:36',
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:255',
            'color' => 'nullable|string|max:20',
            'icon' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'is_public' => 'boolean',
            // no usage_count: counted when read (Tag::getUsageCountAttribute()), never input
            'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
            'created_by' => 'sometimes|string|max:36|exists:identity_users,record_id',
            'updated_by' => 'nullable|string|max:36|exists:identity_users,record_id',
            'source_plugin' => 'nullable|string|max:64', // its column (it said 100; the model and the request 64)
            'source_record_id' => 'nullable|string|max:36',
        ];
    }

    /**
     * Apply search filter to query
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Tag>  $query
     */
    public function applySearchFilter($query, string $searchTerm): void
    {
        $escaped = $this->escapeLikePattern($searchTerm);
        $query->where(function ($q) use ($escaped) {
            $q->where('name', 'LIKE', '%'.$escaped.'%')
                ->orWhere('description', 'LIKE', '%'.$escaped.'%')
                ->orWhere('category', 'LIKE', '%'.$escaped.'%')
                ->orWhere('color', 'LIKE', '%'.$escaped.'%')
                ->orWhere('icon', 'LIKE', '%'.$escaped.'%');
        });
    }

    /**
     * Get tags with additional related data
     *
     * @param  array<string, mixed>  $filters  request filters (MiniAppBase::getDataQuery())
     * @return \Illuminate\Database\Eloquent\Builder<Tag>
     */
    public function getTagsQuery(IdentityUserContract $user, array $filters = [], bool $withRelations = false)
    {
        $query = $this->getDataQuery($user, $filters);

        // each tag's uses counted with the row (Tag::getUsageCountAttribute()): list, search, export
        $query->withUsageCount();

        // Default sorting
        $query->orderBy('name');

        return $query;
    }

    /**
     * Create a tag
     *
     * @param  array<string, mixed>  $data  request input
     *
     * @throws \Exception
     */
    public function createTagWithRelations(array $data, IdentityUserContract $user): \NewSolari\Tags\Models\Tag
    {
        try {
            // Create the tag
            $tagData = [
                'record_id' => (string) \Illuminate\Support\Str::uuid(),
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'color' => $data['color'] ?? null,
                'icon' => $data['icon'] ?? null,
                'category' => $data['category'] ?? null,
                'is_public' => $data['is_public'] ?? false,
                // no is_system: input never makes a system tag (see getValidationRules()); no
                // usage_count: counted when read (Tag::getUsageCountAttribute())
                'partition_id' => $user->getPartitionId(),
                'created_by' => $user->getRecordId(),
                'source_plugin' => $data['source_plugin'] ?? null,
                'source_record_id' => $data['source_record_id'] ?? null,
            ];

            try {
                $tag = $this->createDataItem($tagData, $user); // a Tag: MiniAppBase<Tag>
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                throw self::nameTakenOr($e);
            }

            return $tag;

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // a refusal, not a failure: the controller answers it 422
        } catch (\Exception $e) {
            Log::error('Failed to create tag', [
                'error' => $e->getMessage(),
                'user_id' => $user->getRecordId(),
            ]);
            throw $e;
        }
    }

    /**
     * Why $user may not change or delete $tag, or null when nothing here stands in the way (the
     * caller still checks checkDataAccess()). A system tag (is_system) is the platform's: only a
     * system user may change or delete it, not its owner nor a partition admin. The SPA shows it
     * with a System badge and offers Edit and Delete for it to system users only (TagDetailPage),
     * and shows this refusal's text when the API answers 403 (TagsController); the API is what
     * enforces it: PUT and DELETE /api/tags/{id} took both from anyone with update or delete
     * access to the tag.
     *
     * Not in checkDataAccess(), whose 'update' RecordAccessPropertyTest holds equal to
     * RecordAccess::canUpdate (for code that holds a tag but not this plugin). Tagging records
     * with a system tag stays open: that needs read access to the tag, not this.
     */
    public function systemTagRefusal(Tag $tag, IdentityUserContract $user): ?string
    {
        if ($tag->is_system && ! $user->isSystemUser()) {
            return 'Permission denied: only a system administrator can change or delete a system tag';
        }

        return null;
    }

    /**
     * Refused (AuthorizationException) when systemTagRefusal() refuses $user: a system tag.
     * TagsController::update() answers that 403 before it gets here.
     *
     * @param  array<string, mixed>  $data  request input
     */
    public function updateDataItem(\NewSolari\Core\Entity\BaseEntity $entity, array $data, IdentityUserContract $user): bool
    {
        $refusal = $entity instanceof Tag ? $this->systemTagRefusal($entity, $user) : null;
        if ($refusal !== null) {
            throw new \Illuminate\Auth\Access\AuthorizationException($refusal);
        }

        try {
            return parent::updateDataItem($entity, $data, $user);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            throw self::nameTakenOr($e);
        }
    }

    /**
     * A write that met the tags' unique name index (TAG-08: unique(partition_id, name,
     * name_scope)) - one racing another past the request's rule, or a caller without the request -
     * as the request's own refusal: a validation error on name, which the controller answers 422
     * (MiniAppControllerTrait). It was the 500 "Failed to create item" / "Failed to update item".
     * Any other unique violation (the primary key) is returned as it was.
     */
    private static function nameTakenOr(\Illuminate\Database\UniqueConstraintViolationException $e): \Exception
    {
        $message = $e->getMessage();
        foreach (['name_scope', 'tags_name_partition_id_unique', 'tags.name,'] as $nameIndex) {
            if (str_contains($message, $nameIndex)) {
                return \Illuminate\Validation\ValidationException::withMessages(['name' => [Tag::NAME_TAKEN]]);
            }
        }

        return $e;
    }

    /**
     * Refused (AuthorizationException) when systemTagRefusal() refuses $user: a system tag.
     * TagsController::destroy() answers that 403 before it gets here.
     */
    public function deleteDataItem(\NewSolari\Core\Entity\BaseEntity $entity, IdentityUserContract $user): bool
    {
        $refusal = $entity instanceof Tag ? $this->systemTagRefusal($entity, $user) : null;
        if ($refusal !== null) {
            throw new \Illuminate\Auth\Access\AuthorizationException($refusal);
        }

        return parent::deleteDataItem($entity, $user);
    }

    /**
     * Export tags data
     *
     * @param  array<string, mixed>  $filters
     * @return array{format: 'json', data: array<int, mixed>}|array{format: 'csv', data: string}
     */
    public function exportTags(IdentityUserContract $user, array $filters = [], string $format = 'json'): array
    {
        // Check export permission
        if (! $this->checkUserPermission($user, 'tags.export')) {
            throw new \Exception('Permission denied: cannot export tags data');
        }

        $query = $this->getTagsQuery($user, $filters);
        $tags = $query->get();

        switch ($format) {
            case 'json':
                return [
                    'format' => 'json',
                    'data' => $tags->toArray(),
                ];

            case 'csv':
                $csvData = $this->convertToCsv($tags);

                return [
                    'format' => 'csv',
                    'data' => $csvData,
                ];

            default:
                throw new \Exception('Unsupported export format: '.$format);
        }
    }

    /**
     * Convert tags data to CSV format
     *
     * Built by core's CsvExport, which neutralises cells a spreadsheet would run as formulas
     * (CSV injection); plain fputcsv() escaped nothing.
     *
     * @param  \Illuminate\Support\Collection<int, Tag>  $tags
     */
    protected function convertToCsv($tags): string
    {
        $rows = [];
        foreach ($tags as $tag) {
            $rows[] = [
                $tag->record_id ?? '',
                $tag->name ?? '',
                $tag->description ?? '',
                $tag->color ?? '',
                $tag->icon ?? '',
                $tag->category ?? '',
                $tag->kindLabel(), // System / Partition / Personal (TAG-10: it was "Is Public" and "Is System")
                $tag->usage_count, // its uses, counted (getTagsQuery(): withUsageCount())
                $tag->created_at ?? '',
                $tag->updated_at ?? '',
            ];
        }

        return \NewSolari\Core\Support\CsvExport::fromRows([
            'ID', 'Name', 'Description', 'Color', 'Icon', 'Category',
            'Kind', 'Usage Count', 'Created At', 'Updated At',
        ], $rows);
    }

    /**
     * Get tags statistics
     *
     * Counted by kind (TAGKIND-7, coverage/tags.md TAG-10): system_tags, partition_tags (shared in
     * the partition, not system), personal_tags; they were public_tags / private_tags, which
     * counted a system tag by its stored is_public too. user_tags: every tag that is not a system one.
     *
     * @return array{total_tags: int, system_tags: int, partition_tags: int, personal_tags: int, user_tags: int, by_category: array<int|string, int>, total_usage: int, most_used_tags: list<array<string, mixed>>}
     */
    public function getStatistics(IdentityUserContract $user): array
    {
        // the readable tags with their uses counted (Tag::getUsageCountAttribute()), by name: the
        // most used first, tags used alike in name order (sortByDesc() keeps the order of equals)
        $tags = $this->getDataQuery($user)->withUsageCount()->orderBy('name')->get();
        $kinds = $tags->countBy(fn (Tag $tag): string => $tag->tag_type);

        return [
            'total_tags' => $tags->count(),
            'system_tags' => $kinds->get('system', 0),
            'partition_tags' => $kinds->get('partition', 0),
            'personal_tags' => $kinds->get('personal', 0),
            'user_tags' => $tags->where('is_system', false)->count(),
            'by_category' => $tags->groupBy('category')->map(fn ($group) => $group->count())->all(),
            'total_usage' => array_sum(array_map(fn (Tag $tag): int => $tag->usage_count, $tags->all())),
            'most_used_tags' => array_values($tags->sortByDesc(fn (Tag $tag): int => $tag->usage_count)->take(10)->map(fn (Tag $tag) => $tag->toArray())->all()),
        ];
    }

    // (incrementUsageCount() / decrementUsageCount(), which nothing called, are gone with the
    // stored count: a tag's uses are counted when read, Tag::getUsageCountAttribute().)
}

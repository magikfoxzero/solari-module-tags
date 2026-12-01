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
            'usage_count' => 'nullable|integer|min:0',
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
                // no is_system: input never makes a system tag (see getValidationRules())
                'usage_count' => $data['usage_count'] ?? 0,
                'partition_id' => $user->getPartitionId(),
                'created_by' => $user->getRecordId(),
                'source_plugin' => $data['source_plugin'] ?? null,
                'source_record_id' => $data['source_record_id'] ?? null,
            ];

            $tag = $this->createDataItem($tagData, $user); // a Tag: MiniAppBase<Tag>

            return $tag;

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

        return parent::updateDataItem($entity, $data, $user);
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
                ($tag->is_public ?? false) ? 'Yes' : 'No',
                ($tag->is_system ?? false) ? 'Yes' : 'No',
                $tag->usage_count ?? 0,
                $tag->created_at ?? '',
                $tag->updated_at ?? '',
            ];
        }

        return \NewSolari\Core\Support\CsvExport::fromRows([
            'ID', 'Name', 'Description', 'Color', 'Icon', 'Category',
            'Is Public', 'Is System', 'Usage Count', 'Created At', 'Updated At',
        ], $rows);
    }

    /**
     * Get tags statistics
     *
     * @return array{total_tags: int, public_tags: int, private_tags: int, system_tags: int, user_tags: int, by_category: array<int|string, int>, total_usage: int, most_used_tags: list<array<string, mixed>>}
     */
    public function getStatistics(IdentityUserContract $user): array
    {
        $query = $this->getDataQuery($user);
        $tags = $query->get();

        return [
            'total_tags' => $tags->count(),
            'public_tags' => $tags->where('is_public', true)->count(),
            'private_tags' => $tags->where('is_public', false)->count(),
            'system_tags' => $tags->where('is_system', true)->count(),
            'user_tags' => $tags->where('is_system', false)->count(),
            'by_category' => $tags->groupBy('category')->map(fn ($group) => $group->count())->all(),
            'total_usage' => array_sum(array_map(fn (Tag $tag): int => (int) $tag->usage_count, $tags->all())),
            'most_used_tags' => array_values($tags->sortByDesc('usage_count')->take(10)->map(fn (Tag $tag) => $tag->toArray())->all()),
        ];
    }

    /**
     * Increment tag usage count (never below 0: the column is unsigned)
     *
     * @param  \NewSolari\Tags\Models\Tag  $tag
     */
    public function incrementUsageCount($tag, int $incrementBy = 1): bool
    {
        try {
            $tag->usage_count = max(0, $tag->usage_count + $incrementBy);

            return $tag->save();
        } catch (\Exception $e) {
            Log::error('Failed to increment tag usage count', [
                'tag_id' => $tag->record_id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Decrement tag usage count
     *
     * @param  \NewSolari\Tags\Models\Tag  $tag
     */
    public function decrementUsageCount($tag, int $decrementBy = 1): bool
    {
        try {
            $tag->usage_count = max(0, $tag->usage_count - $decrementBy);

            return $tag->save();
        } catch (\Exception $e) {
            Log::error('Failed to decrement tag usage count', [
                'tag_id' => $tag->record_id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}

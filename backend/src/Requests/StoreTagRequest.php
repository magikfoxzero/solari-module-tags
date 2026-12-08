<?php

namespace NewSolari\Tags\Requests;

use NewSolari\Core\Http\Requests\BaseApiFormRequest;

/**
 * Form Request for creating a Tag
 *
 * @bodyParam name string required The tag name. Example: Important
 * @bodyParam description string A description of the tag. Example: Items marked as high priority
 * @bodyParam color string The tag color (hex or named). Example: #ff5733
 * @bodyParam icon string An icon identifier for the tag. Example: star
 * @bodyParam category string The tag category. Example: Priority
 * @bodyParam is_public boolean The tag's kind: true for a partition tag (shared in its partition), false (the default) for a personal one. Example: true
 */
class StoreTagRequest extends BaseApiFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // A tag name is unique in its partition and name space (TAGKIND-7, coverage/tags.md TAG-08;
        // the tags table's unique (partition_id, name, name_scope), which counts deleted tags too):
        // a partition tag's among the partition's system and partition tags, a personal tag's among
        // its creator's - the caller's - own personal tags. So a name is refused only because of a
        // tag the caller can see; another member's personal tag never blocks it (it did: the rule was
        // the whole partition's, and its 422 told B that A had a private tag of that name). A
        // duplicate was the insert's constraint violation, a 500 (2026-11-30, core's
        // TenantIsolationPropertyTest). The partition the tag is stored in: the request's
        // (MiniAppBase::storedPartition()), else the caller's home.
        $user = $this->attributes->get('authenticated_user');
        $partitionId = \NewSolari\Core\Http\PartitionContext::validated($this)
            ?? ($user instanceof \NewSolari\Core\Contracts\IdentityUserContract ? $user->getPartitionId() : null);
        $scope = \NewSolari\Tags\Models\Tag::nameScopeFor(false, $this->boolean('is_public'),
            $user instanceof \NewSolari\Core\Contracts\IdentityUserContract ? $user->getRecordId() : '');

        return [
            'name' => ['required', 'string', 'max:100', \Illuminate\Validation\Rule::unique('tags', 'name')->where('partition_id', $partitionId)->where('name_scope', $scope)],
            'description' => 'nullable|string|max:255', // its column (VARCHAR(255)), as the plugin and the model (it said 500)
            'color' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9A-Fa-f]{3}){1,2}$|^#[0-9A-Fa-f]{8}$/'],
            'icon' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'is_public' => 'boolean',
            // Source tracking for meta-app created entities
            'source_plugin' => 'nullable|string|max:64',
            'source_record_id' => 'nullable|string|max:36',
        ];
    }
}

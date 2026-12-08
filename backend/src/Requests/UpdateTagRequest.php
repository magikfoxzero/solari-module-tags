<?php

namespace NewSolari\Tags\Requests;

use NewSolari\Core\Http\Requests\BaseApiFormRequest;

/**
 * Form Request for updating a Tag
 *
 * @bodyParam name string The tag name. Example: Important
 * @bodyParam description string A description of the tag. Example: Items marked as high priority
 * @bodyParam color string The tag color (hex or named). Example: #ff5733
 * @bodyParam icon string An icon identifier for the tag. Example: star
 * @bodyParam category string The tag category. Example: Priority
 * @bodyParam is_public boolean Whether this tag is publicly visible. Example: true
 */
class UpdateTagRequest extends BaseApiFormRequest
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
        // unique in the tag's own partition and name space as it will be, this tag aside (see
        // StoreTagRequest; TAG-08): the space of its kind after the update - is_system and the
        // creator stored, is_public sent or stored - so a personal tag made partition-wide meets the
        // partition's names, and another member's personal tag blocks no rename. Renaming a tag to
        // another tag's name was the update's constraint violation, a 500. Only for a tag that
        // exists in a partition: an unknown id gets no uniqueness rule (a rule scoped to a null
        // partition would test `partition_id IS NULL`) and goes on to the controller's 404.
        $tag = $this->storedTag();
        $name = ['sometimes', 'string', 'max:100'];
        if ($tag !== null) {
            $name[] = \Illuminate\Validation\Rule::unique('tags', 'name')
                ->where('partition_id', $tag->partition_id)->where('name_scope', $this->nameScope($tag))
                ->ignore($tag->record_id, 'record_id');
        }

        return [
            'name' => $name,
            'description' => 'nullable|string|max:255', // its column (VARCHAR(255)), as the plugin and the model (it said 500)
            'color' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9A-Fa-f]{3}){1,2}$|^#[0-9A-Fa-f]{8}$/'],
            'icon' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'is_public' => 'boolean',
        ];
    }

    /**
     * A change of kind alone (is_public sent, no name): the stored name, checked in the new name
     * space as the name rule checks a sent one - a personal tag made partition-wide while a system
     * or partition tag holds its name is refused on name, 422, not met by the unique index (a 500).
     *
     * @return list<callable(\Illuminate\Validation\Validator): void>
     */
    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $validator): void {
            $tag = $this->storedTag();
            if ($tag === null || $this->has('name') || ! $this->has('is_public') || $validator->errors()->has('is_public')) {
                return;
            }
            $taken = \Illuminate\Support\Facades\DB::table('tags')
                ->where('partition_id', $tag->partition_id)->where('name', $tag->name)
                ->where('name_scope', $this->nameScope($tag))->where('record_id', '!=', $tag->record_id)
                ->exists();
            if ($taken) {
                $validator->errors()->add('name', \NewSolari\Tags\Models\Tag::NAME_TAKEN);
            }
        }];
    }

    /** The tag of the route's id (storedTag()); false once looked up and not found. */
    private \NewSolari\Tags\Models\Tag|false|null $stored = null;

    /**
     * The tag of the route's id as stored (any tag, deleted or not: the controller answers an
     * unknown or deleted id 404), or null when there is none in a partition.
     */
    private function storedTag(): ?\NewSolari\Tags\Models\Tag
    {
        if ($this->stored === null) {
            $id = $this->route('id');
            $tag = is_string($id) && $id !== ''
                ? \NewSolari\Tags\Models\Tag::query()->withoutGlobalScopes()->whereKey($id)
                    ->first(['record_id', 'partition_id', 'name', 'created_by', 'is_system', 'is_public'])
                : null;
            $this->stored = $tag instanceof \NewSolari\Tags\Models\Tag && $tag->partition_id !== '' ? $tag : false;
        }

        return $this->stored === false ? null : $this->stored;
    }

    /** The name space the tag will be in after this update (Tag::nameScopeFor()). */
    private function nameScope(\NewSolari\Tags\Models\Tag $tag): string
    {
        $public = $this->has('is_public') ? $this->boolean('is_public') : $tag->is_public;

        // created_by is NOT NULL in the table; the model's type allows null, which would share the
        // partition's name space (a stricter check, never a looser one)
        return \NewSolari\Tags\Models\Tag::nameScopeFor($tag->is_system, $public, $tag->created_by ?? '');
    }
}

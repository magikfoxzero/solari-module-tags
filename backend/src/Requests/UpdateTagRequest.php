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
        // unique in the tag's own partition, this tag aside (see StoreTagRequest): renaming a tag
        // to another tag's name was the update's constraint violation, a 500. Only for a tag that
        // exists in a partition: an unknown id gets no uniqueness rule (a rule scoped to a null
        // partition would test `partition_id IS NULL`) and goes on to the controller's 404.
        $id = $this->route('id');
        $id = is_string($id) ? $id : '';
        $partitionId = \Illuminate\Support\Facades\DB::table('tags')->where('record_id', $id)->value('partition_id');
        $name = ['sometimes', 'string', 'max:100'];
        if (is_string($partitionId) && $partitionId !== '') {
            $name[] = \Illuminate\Validation\Rule::unique('tags', 'name')->where('partition_id', $partitionId)->ignore($id, 'record_id');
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
}

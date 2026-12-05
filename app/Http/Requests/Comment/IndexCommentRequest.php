<?php

namespace App\Http\Requests\Comment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('parent_id') === '') {
            $this->merge(['parent_id' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'commentable_type' => [
                'required_without:parent_id',
                'nullable',
                'string',
                Rule::in(array_keys(config('comments.commentables', []))),
            ],
            'commentable_id' => ['required_without:parent_id', 'nullable', 'string', 'max:64'],
            'parent_id' => ['nullable', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:' . (int) config('comments.max_per_page', 50)],
            'cursor' => ['nullable', 'string'],
        ];
    }
}
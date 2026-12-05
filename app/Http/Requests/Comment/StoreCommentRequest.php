<?php

namespace App\Http\Requests\Comment;

use Illuminate\Foundation\Http\FormRequest;

class StoreCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $content = $this->input('content');

        if (is_string($content)) {
            $this->merge(['content' => trim(preg_replace("/(\r?\n){3,}/", "\n\n", $content))]);
        }
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:50'],
            'id' => ['required', 'regex:/^[\w\-]+$/', 'max:64'],
            'content' => ['required', 'string', 'min:2', 'max:' . config('commentables.max_length', 1000)],
            'parent_id' => ['nullable', 'uuid'],
        ];
    }
}
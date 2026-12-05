<?php

namespace App\Http\Requests\Comment;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCommentRequest extends FormRequest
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
            'content' => ['required', 'string', 'min:2', 'max:' . config('commentables.max_length', 1000)],
        ];
    }
}

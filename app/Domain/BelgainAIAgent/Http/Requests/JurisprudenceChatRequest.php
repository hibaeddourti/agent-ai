<?php

namespace App\Domain\BelgainAIAgent\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class JurisprudenceChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:4000'],
            'session_id' => ['nullable', 'string', 'max:100'],
            'language' => ['nullable', 'in:fr,nl,en'],
        ];
    }
}

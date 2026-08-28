<?php

namespace App\Domain\BelgainAIAgent\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LegalChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:4000'],
            'session_id' => ['nullable', 'string', 'max:255'],
            'language' => ['nullable', 'string', 'in:fr,nl,en'],
        ];
    }
}

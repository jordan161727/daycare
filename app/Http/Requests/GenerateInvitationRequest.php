<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** "Generate invite code" on the Family app page: which child, and for whom. */
class GenerateInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The routes are role:admin already; this keeps the rule beside the request.
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'child_id' => ['required', 'integer', 'exists:children,id'],
            'person_id' => ['required', 'integer', 'exists:people,id'],
        ];
    }
}

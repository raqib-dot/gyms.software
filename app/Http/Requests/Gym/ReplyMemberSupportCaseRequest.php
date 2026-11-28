<?php

namespace App\Http\Requests\Gym;

use App\Support\SupportTicketAttachments;
use Illuminate\Foundation\Http\FormRequest;

class ReplyMemberSupportCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:5000'],
            'internal' => ['sometimes', 'boolean'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => SupportTicketAttachments::rules(),
        ];
    }
}

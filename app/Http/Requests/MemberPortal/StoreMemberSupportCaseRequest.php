<?php

namespace App\Http\Requests\MemberPortal;

use App\Models\SupportTicket;
use App\Support\SupportTicketAttachments;
use Illuminate\Foundation\Http\FormRequest;

class StoreMemberSupportCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createMember', SupportTicket::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:180'],
            'category' => ['nullable', 'string', 'in:' . implode(',', SupportTicket::CATEGORIES)],
            'priority' => ['nullable', 'string', 'in:' . implode(',', [
                SupportTicket::PRIORITY_LOW,
                SupportTicket::PRIORITY_NORMAL,
                SupportTicket::PRIORITY_HIGH,
            ])],
            'message' => ['required', 'string', 'max:5000'],
            'notify_via_email' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => SupportTicketAttachments::rules(),
        ];
    }
}

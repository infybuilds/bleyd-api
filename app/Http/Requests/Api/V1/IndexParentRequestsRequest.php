<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Models\ParentRequest;

class IndexParentRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in([
                ParentRequest::STATUS_FOR_VERIFICATION,
                ParentRequest::STATUS_APPROVED,
                ParentRequest::STATUS_DECLINED,
                ParentRequest::STATUS_CANCELLED,
            ])],
            'request_type' => ['sometimes', Rule::in([
                ParentRequest::TYPE_PARENT_ACCESS,
                ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            ])],
            'requester_user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}

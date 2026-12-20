<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Suppliers\Enums\SupplierDocumentType;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AttachSupplierDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('supplier');
        if ($record instanceof Supplier) {
            Gate::authorize('manageDocuments', $record);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Public id of a file uploaded with category supplier_document (by you). */
            'file_id' => ['required', 'string', 'size:26'],
            'document_type' => ['required', Rule::enum(SupplierDocumentType::class)],
            'title' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Query of the page the PSP sends the client back to (read-only). */
class PaymentReturnRequest extends FormRequest
{
    /** Ownership of the payment is enforced by the lookup and the entity Policy. */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'reference' => ['nullable', 'string', 'alpha_num', 'max:20'],
            'issue' => ['nullable', 'in:succes,echec'],
        ];
    }
}

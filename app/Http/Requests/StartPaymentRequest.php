<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\MobileOperator;
use App\Services\Payments\PaymentGateway;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Start of a quote or folder payment: its owner picks the mobile money operator. */
final class StartPaymentRequest extends FormRequest
{
    /** Policy "pay" of the quote or folder, checked before the input is looked at. */
    public function authorize(): bool
    {
        $entity = $this->route('quote') ?? $this->route('folder');

        return $entity !== null && (bool) $this->user()?->can('pay', $entity);
    }

    /** @return array<string, list<mixed>> */
    public function rules(PaymentGateway $gateway): array
    {
        return [
            // Rule::in, not Rule::enum()->only(): an empty only() would allow every case.
            'operator' => ['required', 'string', Rule::in(array_column($gateway->operators(), 'value'))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'operator.required' => 'Choisissez votre opérateur mobile money.',
            'operator' => "Cet opérateur n'est pas disponible pour le moment.",
        ];
    }

    public function operator(): MobileOperator
    {
        return MobileOperator::from($this->validated('operator'));
    }
}

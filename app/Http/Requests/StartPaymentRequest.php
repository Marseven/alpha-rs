<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Services\Payments\PaymentGateway;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Start of a quote or folder payment: its owner picks how to pay. */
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
            'operator' => ['required', 'string', Rule::in(array_column($gateway->operators($this->user()), 'value'))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'operator.required' => 'Choisissez votre moyen de paiement.',
            'operator' => "Ce moyen de paiement n'est pas disponible pour le moment.",
        ];
    }

    public function operator(): PaymentMethod
    {
        return PaymentMethod::from($this->validated('operator'));
    }
}

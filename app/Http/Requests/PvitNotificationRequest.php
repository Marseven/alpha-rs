<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PVit status notification (POST /notify/pvit/{token}).
 *
 * PVit does not sign its callbacks: the random token of the declared URL
 * filters out forged calls before any outbound request, and the payload is
 * only used to know which payment to inquire about.
 */
class PvitNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expected = (string) config('services.pvit.webhook_token');

        if ($expected === '') {
            Log::critical('PVit webhook rejected: PVIT_WEBHOOK_TOKEN is not set.');

            return false;
        }

        return hash_equals($expected, (string) $this->route('token'));
    }

    public function rules(): array
    {
        return [
            'transactionId' => ['required', 'string', 'alpha_num', 'max:64'],
            'merchantReferenceId' => ['required', 'string', 'alpha_num', 'max:20'],
            'code' => ['required', 'integer'],
        ];
    }

    /** A wrong token looks like a missing route. */
    protected function failedAuthorization(): void
    {
        throw new NotFoundHttpException();
    }

    /** Machine-to-machine call: a 400, never a redirect back. */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(['message' => 'Bad request'], 400));
    }
}

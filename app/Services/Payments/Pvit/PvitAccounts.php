<?php

declare(strict_types=1);

namespace App\Services\Payments\Pvit;

use App\Enums\MobileOperator;
use App\Exceptions\PvitException;

/**
 * Which PVit operation account serves an operator. In production PVit ties an
 * account to one operator; the lab has a single test account for all of them.
 *
 * There is no fallback from one account to another: an operator without its own
 * account is not offered, rather than credited to the wrong one.
 */
final class PvitAccounts
{
    private const LAB_KEY = 'account_code';

    /**
     * @param  MobileOperator|null  $operator  null for a payment older than the operator choice
     *
     * @throws PvitException when no account is configured for this operator
     */
    public function codeFor(?MobileOperator $operator): string
    {
        $key = $this->keyFor($operator);
        $code = $this->read($key);

        return $code !== '' ? $code : throw PvitException::configuration([$key]);
    }

    /** @return list<MobileOperator> operators a client can pay with right now */
    public function operators(): array
    {
        return array_values(array_filter(
            MobileOperator::cases(),
            fn (MobileOperator $operator) => $this->read($this->keyFor($operator)) !== '',
        ));
    }

    private function keyFor(?MobileOperator $operator): string
    {
        return $operator === null || config('services.pvit.lab')
            ? self::LAB_KEY
            : 'accounts.' . $operator->value;
    }

    private function read(string $key): string
    {
        return trim((string) config('services.pvit.' . $key));
    }
}

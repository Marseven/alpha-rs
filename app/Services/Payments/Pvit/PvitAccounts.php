<?php

declare(strict_types=1);

namespace App\Services\Payments\Pvit;

use App\Enums\PaymentMethod;
use App\Exceptions\PvitException;

/**
 * Which PVit operation account serves an operator. In production PVit ties an
 * account to one operator; the lab has a single test account for all of them.
 *
 * There is no fallback from one account to another: an operator without its own
 * account is not offered, rather than credited to the wrong one. Likewise a
 * payment without operator was started on the lab account: once live nothing
 * may confirm it, or a simulated success would credit a real quote.
 */
final class PvitAccounts
{
    private const LAB_KEY = 'account_code';

    /**
     * @param  PaymentMethod|null  $operator  null for a payment older than the operator choice
     *
     * @throws PvitException when no account is configured for this operator
     */
    public function codeFor(?PaymentMethod $operator): string
    {
        $key = $this->keyFor($operator);
        $code = $this->read($key);

        return $code !== '' ? $code : throw PvitException::configuration([$key]);
    }

    /**
     * Methods a new payment can use right now. Never consulted to confirm a
     * payment: closing a method must not lose the payments under way.
     *
     * @return list<PaymentMethod>
     */
    public function operators(bool $isAdmin = false): array
    {
        return array_values(array_filter(
            PaymentMethod::cases(),
            fn (PaymentMethod $operator) => $this->read($this->keyFor($operator)) !== ''
                && ($operator !== PaymentMethod::Card || $this->isCardOpenTo($isAdmin)),
        ));
    }

    /**
     * PVIT_CARD_ACCESS: all, admin (first real payment) or anything else to
     * close it. The card account is required even in lab, where the test
     * account would otherwise offer a card nobody asked for.
     */
    private function isCardOpenTo(bool $isAdmin): bool
    {
        return $this->read('accounts.' . PaymentMethod::Card->value) !== ''
            && match ($this->read('card_access')) {
                'all' => true,
                'admin' => $isAdmin,
                default => false,
            };
    }

    /** @throws PvitException for a payment without operator, once live */
    private function keyFor(?PaymentMethod $operator): string
    {
        if (config('services.pvit.lab')) {
            return self::LAB_KEY;
        }

        return $operator !== null
            ? 'accounts.' . $operator->value
            : throw PvitException::configuration(['account of a payment without operator']);
    }

    private function read(string $key): string
    {
        return trim((string) config('services.pvit.' . $key));
    }
}

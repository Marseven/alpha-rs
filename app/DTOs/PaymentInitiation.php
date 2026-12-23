<?php

declare(strict_types=1);

namespace App\DTOs;

/** Result of starting a charge: where to send the client, or why it failed. */
final readonly class PaymentInitiation
{
    private function __construct(
        public bool $ok,
        public ?string $link,
        public ?string $reason,
    ) {
    }

    public static function redirect(string $link): self
    {
        return new self(true, $link, null);
    }

    public static function failed(string $reason): self
    {
        return new self(false, null, $reason);
    }

    /** What to tell the client when the charge could not start. */
    public function errorMessage(): string
    {
        return $this->reason === 'phone'
            ? 'Le numéro de téléphone de votre demande ne permet pas de payer par carte. Contactez-nous pour le corriger, ou choisissez un autre moyen de paiement.'
            : "Le paiement n'a pas pu être lancé, veuillez réessayer plus tard.";
    }
}

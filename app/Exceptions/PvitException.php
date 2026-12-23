<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A PVit call that did not give a usable answer. $reason is safe to log and to
 * map to a user message: configuration | transport | authentication | gateway.
 * Messages never carry the X-Secret key nor the rotation password.
 */
final class PvitException extends RuntimeException
{
    /** Longest part of a PVit error body kept in a message. */
    private const BODY_LIMIT = 300;

    public function __construct(
        string $message,
        public readonly string $reason,
        ?Throwable $previous = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** PVit answered that it does not know the transaction. */
    public function isNotFound(): bool
    {
        return $this->reason === 'gateway' && $this->httpStatus === 404;
    }

    /** @param  list<string>  $missing */
    public static function configuration(array $missing): self
    {
        return new self('PVit configuration missing: ' . implode(', ', $missing), 'configuration');
    }

    /** Guzzle ends its message with the URL, which holds our account and URL codes. */
    public static function transport(Throwable $previous): self
    {
        $message = (string) preg_replace('~https?://\S+~i', '[url]', $previous->getMessage());

        return new self('PVit unreachable: ' . $message, 'transport', $previous);
    }

    /** The renew-secret body holds the key: only the HTTP status is kept. */
    public static function authentication(int $status): self
    {
        return new self("PVit secret renewal refused (HTTP {$status})", 'authentication');
    }

    /**
     * Error bodies may echo the payer's number (with or without separators) or
     * our account code. Both are masked before the body is cut: cutting first
     * could leave the start of a number too short to be recognised.
     */
    public static function gateway(string $operation, int $status, string $body): self
    {
        $safeBody = (string) preg_replace(['/ACC_\w+/i', '/\d(?:[ .\-]?\d){5,}/'], ['ACC_***', '******'], $body);
        $safeBody = Str::limit($safeBody, self::BODY_LIMIT);

        return new self("PVit {$operation} rejected (HTTP {$status}): {$safeBody}", 'gateway', null, $status);
    }
}

<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Client;

use Paymos\Bagisto\Webhook\ProblemDetails;
use RuntimeException;
use Throwable;

/**
 * Structured HTTP + RFC 9457 ProblemDetails exception (never leaks raw secrets).
 */
final class PaymosException extends RuntimeException
{
    private ProblemDetails $problem;

    public function __construct(ProblemDetails $problem, ?Throwable $previous = null)
    {
        $this->problem = $problem;
        parent::__construct($problem->toSafeSummary(), $problem->getStatus(), $previous);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function create(
        int $status,
        string $code,
        string $detail,
        ?string $title = null,
        array $extraHeaders = [],
        ?Throwable $previous = null
    ): self {
        return new self(
            ProblemDetails::create($status, $code, $detail, $title, $extraHeaders),
            $previous
        );
    }

    /**
     * @param list<string> $explicitSecrets
     */
    public static function fromUpstream(
        int $httpStatus,
        string $rawBody,
        array $explicitSecrets = [],
        ?Throwable $previous = null
    ): self {
        return new self(
            ProblemDetails::fromUpstream($httpStatus, $rawBody, $explicitSecrets),
            $previous
        );
    }

    public function getHttpStatus(): int
    {
        return $this->problem->getStatus();
    }

    public function getErrorCode(): string
    {
        return $this->problem->getCode() ?? ProblemDetails::defaultCodeForStatus($this->problem->getStatus());
    }

    public function getProblemDetails(): ProblemDetails
    {
        return $this->problem;
    }
}

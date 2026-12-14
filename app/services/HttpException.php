<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/** An error that should be shown to the API client with a specific HTTP status. */
final class HttpException extends RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $m = 'The request could not be understood.'): self { return new self(400, 'bad_request', $m); }
    public static function unauthorized(string $m = 'Please sign in to continue.'): self { return new self(401, 'unauthorized', $m); }
    public static function forbidden(string $m = 'You do not have permission to do that.'): self { return new self(403, 'forbidden', $m); }
    public static function notFound(string $m = 'That record was not found.'): self { return new self(404, 'not_found', $m); }
    public static function conflict(string $m): self { return new self(409, 'conflict', $m); }
    /** @param array<string,string> $fields */
    public static function invalid(string $m, array $fields = []): self { return new self(422, 'validation_failed', $m, $fields); }
}

<?php
declare(strict_types=1);

namespace App\Services;

/** Thin wrapper around the incoming HTTP request. */
final class Request
{
    /** @var array<string,mixed>|null */
    private ?array $json = null;

    /** @param array<string,string> $params route parameters such as {id} */
    public function __construct(public readonly array $params = [])
    {
    }

    public function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
    }

    public function ip(): string
    {
        // Railway's proxy appends the real client address; take the right-most entry.
        $xff = $this->header('X-Forwarded-For');
        if ($xff) {
            $list = array_map('trim', explode(',', $xff));
            $ip = end($list);
            if ($ip !== false && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) $this->header('X-Forwarded-Proto')) === 'https';
    }

    /** @return array<string,mixed> */
    public function query(): array
    {
        return $_GET;
    }

    public function q(string $key, ?string $default = null): ?string
    {
        $v = $_GET[$key] ?? null;
        return is_string($v) && trim($v) !== '' ? trim($v) : $default;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    /** JSON request body as an array (empty for GET/DELETE with no body). */
    public function body(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        $raw = file_get_contents('php://input') ?: '';
        if (trim($raw) === '') {
            return $this->json = [];
        }
        if (strlen($raw) > 1_000_000) {
            throw new HttpException(413, 'too_large', 'The request is too large.');
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw HttpException::badRequest('The request body must be a JSON object.');
        }
        return $this->json = $data;
    }
}

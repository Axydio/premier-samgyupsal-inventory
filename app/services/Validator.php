<?php
declare(strict_types=1);

namespace App\Services;

/** Server-side input validation. Collects every error, then throws a single 422. */
final class Validator
{
    /** @var array<string,string> */
    private array $errors = [];
    /** @var array<string,mixed> */
    private array $clean = [];

    /** @param array<string,mixed> $input */
    public function __construct(private array $input)
    {
    }

    public function string(string $field, string $label, int $min, int $max, bool $required = true): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($required) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = null;
            return $this;
        }
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            $this->errors[$field] = "$label is invalid.";
            return $this;
        }
        $value = trim((string) $raw);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            $this->errors[$field] = "$label contains invalid characters.";
            return $this;
        }
        $len = mb_strlen($value);
        if ($len < $min) {
            $this->errors[$field] = "$label must be at least $min characters.";
        } elseif ($len > $max) {
            $this->errors[$field] = "$label must be $max characters or fewer.";
        } else {
            $this->clean[$field] = $value;
        }
        return $this;
    }

    /** Passwords: never trimmed or altered. Length is measured in bytes (bcrypt limit is 72). */
    public function secret(string $field, string $label, int $min, int $max, bool $required = true): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            if ($required) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = null;
            return $this;
        }
        if (!is_string($raw)) {
            $this->errors[$field] = "$label is invalid.";
        } elseif (strlen($raw) < $min) {
            $this->errors[$field] = "$label must be at least $min characters.";
        } elseif (strlen($raw) > $max) {
            $this->errors[$field] = "$label is too long (maximum $max bytes).";
        } else {
            $this->clean[$field] = $raw;
        }
        return $this;
    }

    /** @param list<string> $allowed */
    public function enum(string $field, string $label, array $allowed, bool $required = true, ?string $default = null): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            if ($required && $default === null) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = $default;
            return $this;
        }
        if (!is_string($raw) || !in_array($raw, $allowed, true)) {
            $this->errors[$field] = "$label must be one of: " . implode(', ', $allowed) . '.';
            return $this;
        }
        $this->clean[$field] = $raw;
        return $this;
    }

    /** Decimal with at most $decimals places; returned as a plain decimal string for NUMERIC columns. */
    public function number(string $field, string $label, float $min, float $max, bool $required = true, int $decimals = 3, bool $exclusiveMin = false): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            if ($required) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = null;
            return $this;
        }
        $ok = false;
        if (is_int($raw)) {
            $ok = true;
        } elseif (is_float($raw)) {
            $ok = is_finite($raw) && abs($raw * 10 ** $decimals - round($raw * 10 ** $decimals)) < 1e-6;
        } elseif (is_string($raw)) {
            $ok = (bool) preg_match('/^-?\d{1,12}(\.\d{1,' . $decimals . '})?$/', trim($raw));
        }
        if (!$ok || !is_numeric($raw)) {
            $this->errors[$field] = "$label must be a number with at most $decimals decimal places.";
            return $this;
        }
        $num = (float) $raw;
        if ($num < $min || $num > $max || ($exclusiveMin && $num <= $min)) {
            $this->errors[$field] = $exclusiveMin
                ? "$label must be greater than " . rtrim(rtrim(number_format($min, $decimals, '.', ''), '0'), '.') . '.'
                : "$label must be between " . rtrim(rtrim(number_format($min, $decimals, '.', ''), '0'), '.') . ' and ' . rtrim(rtrim(number_format($max, $decimals, '.', ''), '0'), '.') . '.';
            return $this;
        }
        $this->clean[$field] = number_format($num, $decimals, '.', '');
        return $this;
    }

    public function integer(string $field, string $label, int $min, int $max, bool $required = true): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            if ($required) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = null;
            return $this;
        }
        if (is_string($raw) && preg_match('/^-?\d+$/', trim($raw))) {
            $raw = (int) $raw;
        }
        if (!is_int($raw) || $raw < $min || $raw > $max) {
            $this->errors[$field] = "$label must be a whole number between $min and $max.";
            return $this;
        }
        $this->clean[$field] = $raw;
        return $this;
    }

    public function date(string $field, string $label, bool $required = false, ?string $notBefore = null): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            if ($required) {
                $this->errors[$field] = "$label is required.";
            }
            $this->clean[$field] = null;
            return $this;
        }
        if (!is_string($raw) || !self::isDate($raw)) {
            $this->errors[$field] = "Enter a valid $label (YYYY-MM-DD).";
            return $this;
        }
        if ($notBefore !== null && $raw < $notBefore) {
            $this->errors[$field] = "$label cannot be in the past.";
            return $this;
        }
        $this->clean[$field] = $raw;
        return $this;
    }

    /** ISO date-time (e.g. 2026-12-14T09:30 or with offset). Returned as an ISO-8601 string. */
    public function dateTime(string $field, string $label): self
    {
        $raw = $this->input[$field] ?? null;
        if ($raw === null || $raw === '') {
            $this->clean[$field] = null;
            return $this;
        }
        try {
            if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $raw)) {
                throw new \InvalidArgumentException();
            }
            $dt = new \DateTimeImmutable($raw, new \DateTimeZone(\App\Config\Config::timezone()));
            $this->clean[$field] = $dt->format('Y-m-d H:i:sP');
        } catch (\Throwable) {
            $this->errors[$field] = "Enter a valid $label.";
        }
        return $this;
    }

    public function bool(string $field, bool $default = false): self
    {
        $raw = $this->input[$field] ?? $default;
        $this->clean[$field] = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        return $this;
    }

    public static function isDate(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public function addError(string $field, string $message): self
    {
        $this->errors[$field] = $message;
        return $this;
    }

    /** @return array<string,mixed> */
    public function validated(): array
    {
        if ($this->errors) {
            throw HttpException::invalid(reset($this->errors), $this->errors);
        }
        return $this->clean;
    }
}

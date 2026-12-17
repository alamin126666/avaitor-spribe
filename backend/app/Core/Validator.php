<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Input validation with fluent rules.
 */
final class Validator
{
    private array $data;
    private array $errors = [];
    private array $clean  = [];

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function make(array $data): self
    {
        return new self($data);
    }

    public function required(string $field, ?string $label = null): self
    {
        $label = $label ?? $field;
        $value = $this->data[$field] ?? null;

        if ($value === null || (is_string($value) && trim($value) === '') || (is_array($value) && $value === [])) {
            $this->errors[$field][] = "{$label} is required";
        } else {
            $this->clean[$field] = is_string($value) ? trim($value) : $value;
        }
        return $this;
    }

    public function string(string $field, int $min = 0, int $max = 255, ?string $label = null): self
    {
        $label = $label ?? $field;
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            return $this;
        }
        if (!is_string($value)) {
            $this->errors[$field][] = "{$label} must be a string";
            return $this;
        }
        $value = trim($value);
        $len   = mb_strlen($value);
        if ($len < $min) {
            $this->errors[$field][] = "{$label} must be at least {$min} characters";
        }
        if ($len > $max) {
            $this->errors[$field][] = "{$label} must not exceed {$max} characters";
        }
        $this->clean[$field] = $value;
        return $this;
    }

    public function email(string $field, ?string $label = null): self
    {
        $label = $label ?? $field;
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return $this;
        }
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $this->errors[$field][] = "{$label} must be a valid email address";
        } else {
            $this->clean[$field] = strtolower(trim((string)$value));
        }
        return $this;
    }

    public function numeric(string $field, float $min = 0, float $max = PHP_FLOAT_MAX, ?string $label = null): self
    {
        $label = $label ?? $field;
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return $this;
        }
        if (!is_numeric($value)) {
            $this->errors[$field][] = "{$label} must be numeric";
            return $this;
        }
        $num = (float)$value;
        if ($num < $min) {
            $this->errors[$field][] = "{$label} must be at least {$min}";
        }
        if ($num > $max) {
            $this->errors[$field][] = "{$label} must not exceed {$max}";
        }
        $this->clean[$field] = $num;
        return $this;
    }

    public function in(string $field, array $allowed, ?string $label = null): self
    {
        $label = $label ?? $field;
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            return $this;
        }
        if (!in_array($value, $allowed, true)) {
            $this->errors[$field][] = "{$label} must be one of: " . implode(', ', $allowed);
        } else {
            $this->clean[$field] = $value;
        }
        return $this;
    }

    public function regex(string $field, string $pattern, string $message, ?string $label = null): self
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return $this;
        }
        if (!preg_match($pattern, (string)$value)) {
            $this->errors[$field][] = $message;
        }
        return $this;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function validated(): array
    {
        return $this->clean;
    }

    public function value(string $field, mixed $default = null): mixed
    {
        return $this->clean[$field] ?? $this->data[$field] ?? $default;
    }
}

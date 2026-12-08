<?php
declare(strict_types=1);

namespace App\Http;

final class Input
{
    public function __construct(private readonly array $data)
    {
    }

    public function text(string $key, int $max, bool $required = true): string
    {
        $raw = $this->data[$key] ?? '';
        if (!is_string($raw)) {
            throw new ApiError(422, 'Ожидалось текстовое поле: ' . $key);
        }
        $value = trim($raw);
        if (($required && $value === '') || mb_strlen($value) > $max) {
            throw new ApiError(422, 'Проверьте длину поля: ' . $key);
        }
        return $value;
    }

    public function integer(string $key, int $min = 1, int $max = 2147483647): int
    {
        $value = filter_var(
            $this->data[$key] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]
        );
        if ($value === false || is_bool($this->data[$key] ?? null)) {
            throw new ApiError(422, 'Проверьте числовое поле: ' . $key);
        }
        return $value;
    }

    public function optionalId(string $key): ?int
    {
        return ($this->data[$key] ?? null) === null ? null : $this->integer($key);
    }

    public function flag(string $key): bool
    {
        $value = $this->data[$key] ?? null;
        if (!is_bool($value)) {
            throw new ApiError(422, 'Ожидалось логическое поле: ' . $key);
        }
        return $value;
    }

    public function choice(string $key, array $choices): string
    {
        $value = $this->text($key, 30);
        if (!in_array($value, $choices, true)) {
            throw new ApiError(422, 'Недопустимое значение поля: ' . $key);
        }
        return $value;
    }

    public function email(): string
    {
        $email = strtolower($this->text('email', 255));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiError(422, 'Введите корректный email.');
        }
        return $email;
    }

    public function password(bool $new = false): string
    {
        $value = $this->data['password'] ?? null;
        if (!is_string($value) || strlen($value) > 72 || str_contains($value, "\0")
            || strlen($value) < ($new ? 10 : 1)) {
            throw new ApiError(422, 'Введите пароль от 10 до 72 байт при регистрации.');
        }
        return $value;
    }

    public function date(string $key): ?string
    {
        $value = $this->text($key, 10, false);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value || (int) substr($value, 0, 4) < 1) {
            throw new ApiError(422, 'Введите дату в формате ГГГГ-ММ-ДД.');
        }
        return $value;
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Operation;

use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use stdClass;

/**
 * @internal
 */
final class ProposalOperationSupport
{
    public const int MAX_TEXT_LENGTH = 1000;

    /**
     * @return array<string, mixed>
     */
    public static function idSchema(): array
    {
        return ['type' => 'string', 'minLength' => 1, 'maxLength' => 64];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public static function requireNonEmptyString(array $input, string $key): string
    {
        $value = $input[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be a non-empty string.', $key),
                'minLength',
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public static function optionalString(array $input, string $key, ?int $maxLength = null): ?string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) {
            return null;
        }

        $value = $input[$key];
        if (!is_string($value)) {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be a string.', $key),
                'type',
            );
        }

        if ($maxLength !== null && mb_strlen($value, 'UTF-8') > $maxLength) {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be at most %d character(s) long.', $key, $maxLength),
                'maxLength',
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public static function optionalNonEmptyString(array $input, string $key): ?string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) {
            return null;
        }

        $value = $input[$key];
        if (!is_string($value) || trim($value) === '') {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be a non-empty string.', $key),
                'minLength',
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public static function optionalBool(array $input, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        if (!is_bool($input[$key])) {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be a boolean.', $key),
                'type',
            );
        }

        return $input[$key];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function requireObject(array $input, string $key): array
    {
        $value = $input[$key] ?? null;

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::validationError(
                '/' . $key,
                sprintf('Field "%s" must be an object.', $key),
                'type',
            );
        }

        return self::normalizeObject($value);
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalizeObject(array $raw): array
    {
        $normalized = [];

        foreach ($raw as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function hashPayload(array $payload): string
    {
        return 'sha256:' . hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function validationError(string $path, string $message, string $keyword = 'validation'): ValidationException
    {
        return ValidationException::fromResult(
            ValidationResult::invalid([
                new ValidationError(
                    path: $path,
                    message: $message,
                    keyword: $keyword,
                ),
            ]),
            $message,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Server-side validation. Example:
 *   $data = Validator::validate($request->all(), [
 *       'email' => 'required|email|max:190',
 *       'amount' => 'required|money|min_value:1',
 *   ]);
 * Returns only the validated keys (empty strings become null) or throws
 * ValidationException.
 */
final class Validator
{
    /**
     * @param array<string,mixed> $input
     * @param array<string,string|list<string>> $rules
     * @param array<string,string> $labels
     * @return array<string,mixed>
     */
    public static function validate(array $input, array $rules, array $labels = []): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleSet) {
            $ruleList = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $value = $input[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $isEmpty = $value === null || $value === '' || $value === [];

            if (in_array('boolean', $ruleList, true)) {
                $clean[$field] = in_array($value, [1, '1', 'on', 'yes', 'true', true], true) ? 1 : 0;
                continue;
            }
            if ($isEmpty) {
                if (in_array('required', $ruleList, true)) {
                    $errors[$field] = "$label is required.";
                }
                $clean[$field] = null;
                continue;
            }
            if (is_array($value) && !in_array('array', $ruleList, true)) {
                $errors[$field] = "$label is invalid.";
                continue;
            }

            foreach ($ruleList as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = self::check($name, $arg, $value, $label);
                if ($error !== null) {
                    $errors[$field] = $error;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                if (in_array('int', $ruleList, true)) {
                    $value = (int) $value;
                } elseif (in_array('money', $ruleList, true) || in_array('decimal', $ruleList, true) || in_array('half_step', $ruleList, true)) {
                    $value = self::normaliseNumber((string) $value);
                } elseif (in_array('email', $ruleList, true)) {
                    $value = strtolower((string) $value);
                }
                $clean[$field] = $value;
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    private static function check(string $rule, ?string $arg, mixed $value, string $label): ?string
    {
        $str = is_scalar($value) ? (string) $value : '';
        switch ($rule) {
            case 'required':
            case 'nullable':
            case 'string':
            case 'array':
                return null;
            case 'email':
                return filter_var($str, FILTER_VALIDATE_EMAIL) ? null : "$label must be a valid email address.";
            case 'int':
                return preg_match('/^-?\d+$/', $str) ? null : "$label must be a whole number.";
            case 'numeric':
            case 'decimal':
                return preg_match('/^-?\d+(\.\d+)?$/', self::stripSeparators($str)) ? null : "$label must be a number.";
            case 'money':
                return preg_match('/^\d{1,10}(\.\d{1,2})?$/', self::stripSeparators($str))
                    ? null : "$label must be a positive amount with at most 2 decimals.";
            case 'half_step':
                $n = self::stripSeparators($str);
                if (!preg_match('/^-?\d+(\.\d+)?$/', $n)) {
                    return "$label must be a number.";
                }
                return fmod(abs((float) $n) * 2, 1.0) === 0.0 ? null : "$label must be in steps of 0.5.";
            case 'date':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $str);
                return $d && $d->format('Y-m-d') === $str ? null : "$label must be a valid date.";
            case 'month':
                return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $str) ? null : "$label must be a valid month (YYYY-MM).";
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $str) ? null : "$label must be a valid time (HH:MM).";
            case 'in':
                return in_array($str, explode(',', (string) $arg), true) ? null : "$label has an invalid value.";
            case 'max':
                return mb_strlen($str) <= (int) $arg ? null : "$label may not be longer than $arg characters.";
            case 'min':
                return mb_strlen($str) >= (int) $arg ? null : "$label must be at least $arg characters.";
            case 'min_value':
                return (float) self::stripSeparators($str) >= (float) $arg ? null : "$label must be at least $arg.";
            case 'max_value':
                return (float) self::stripSeparators($str) <= (float) $arg ? null : "$label may not be greater than $arg.";
            case 'url':
                return filter_var($str, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $str) ? null : "$label must be a valid URL.";
            case 'phone':
                return preg_match('/^[0-9+\-\s()]{5,30}$/', $str) ? null : "$label must be a valid phone number.";
            case 'alpha_dash':
                return preg_match('/^[A-Za-z0-9_\-]+$/', $str) ? null : "$label may only contain letters, numbers, dashes and underscores.";
            case 'password':
                return (mb_strlen($str) >= 10 && preg_match('/[A-Za-z]/', $str) && preg_match('/\d/', $str))
                    ? null : "$label must be at least 10 characters and contain letters and numbers.";
            default:
                throw new \InvalidArgumentException("Unknown validation rule [$rule].");
        }
    }

    private static function stripSeparators(string $value): string
    {
        return str_replace([',', ' '], '', $value);
    }

    private static function normaliseNumber(string $value): string
    {
        return self::stripSeparators($value);
    }
}

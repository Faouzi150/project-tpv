<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\ValidationException;
use DateTimeImmutable;

/**
 * Règles (séparées par |, ou tableau si une règle contient un |) :
 *   required, nullable, string, int, decimal, bool, email, date (AAAA-MM-JJ), datetime (AAAA-MM-JJ HH:MM),
 *   time (HH:MM), password (15 caractères minimum, 72 octets maximum, non modifié), min:n, max:n, in:a,b,c, regex:/…/, confirmed.
 * min / max : longueur pour un texte, valeur pour int et decimal.
 */
final class Validator
{
    private const PASSWORD_MIN = 15;
    private const PASSWORD_MAX_BYTES = 72;

    /** @var array<string, string> */
    private array $errors = [];
    /** @var array<string, mixed> */
    private array $clean = [];

    /**
     * @param array<string, mixed>        $data
     * @param array<string, string|array> $rules
     * @param array<string, string>       $labels champ => libellé affiché dans les messages
     */
    private function __construct(private array $data, private array $rules, private array $labels)
    {
        foreach ($rules as $field => $ruleSet) {
            $list = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $this->check((string) $field, array_values(array_filter($list, static fn ($r) => $r !== '')));
        }
    }

    public static function make(array $data, array $rules, array $labels = []): self
    {
        return new self($data, $rules, $labels);
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /** @return array<string, string> un message par champ */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Uniquement les champs prévus par les règles, nettoyés et convertis. */
    public function validated(): array
    {
        return $this->clean;
    }

    /** @throws ValidationException */
    public function validate(): array
    {
        if ($this->fails()) {
            throw new ValidationException($this->errors);
        }
        return $this->clean;
    }

    private function label(string $field): string
    {
        return $this->labels[$field] ?? $field;
    }

    private function fail(string $field, string $message): void
    {
        $this->errors[$field] ??= str_replace(':field', $this->label($field), $message);
    }

    private function check(string $field, array $rules): void
    {
        $names = array_map(static fn (string $r): string => explode(':', $r, 2)[0], $rules);
        $has   = static fn (string $n): bool => in_array($n, $names, true);

        $value = $this->data[$field] ?? null;
        $isPassword = $has('password');
        if (is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8'))) {
            $this->fail($field, ':field est invalide.');
            return;
        }
        if (is_string($value) && !$isPassword) {
            $value = trim($value);
        }
        $isEmpty = $value === null || $value === '';

        if ($has('bool')) {                       // case à cocher : absente = faux
            $this->clean[$field] = $this->toBool($value, $field);
            return;
        }
        if ($isEmpty) {
            if ($has('required') || $isPassword && !$has('nullable')) {
                $this->fail($field, ':field est obligatoire.');
            } else {
                $this->clean[$field] = null;
            }
            return;
        }
        if (!is_scalar($value) || is_bool($value) || (($isPassword || $has('string') || $has('email')) && !is_string($value))) {                 // tableaux (champ[]=…) et objets refusés
            $this->fail($field, ':field est invalide.');
            return;
        }
        $value = (string) $value;

        $typed = $value;
        if ($has('int')) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if ($int === false) {
                $this->fail($field, ':field doit être un nombre entier.');
                return;
            }
            $typed = $int;
        } elseif ($has('decimal')) {
            if (preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) !== 1) {
                $this->fail($field, ':field doit être un nombre décimal.');
                return;
            }
        } elseif ($has('email')) {
            $value = strtolower($value);
            if (mb_strlen($value) > 190 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $this->fail($field, ":field n'est pas une adresse email valide.");
                return;
            }
            $typed = $value;
        } elseif ($has('date')) {
            if (!$this->validDate($value, 'Y-m-d')) {
                $this->fail($field, ":field n'est pas une date valide (AAAA-MM-JJ).");
                return;
            }
        } elseif ($has('datetime')) {
            $value = str_replace('T', ' ', $value);       // champ HTML datetime-local
            if (!$this->validDate($value, 'Y-m-d H:i')) {
                $this->fail($field, ":field n'est pas une date et heure valide (AAAA-MM-JJ HH:MM).");
                return;
            }
            $typed = $value;
        } elseif ($has('time')) {
            if (!$this->validDate($value, 'H:i')) {
                $this->fail($field, ":field n'est pas une heure valide (HH:MM).");
                return;
            }
        } elseif ($isPassword) {
            $length = mb_strlen($value);
            if ($length < self::PASSWORD_MIN || strlen($value) > self::PASSWORD_MAX_BYTES) {
                $this->fail($field, ':field doit contenir au moins 15 caractères et au plus 72 octets, sans caractère nul.');
                return;
            }
        }

        foreach ($rules as $rule) {
            [$name, $arg] = array_pad(explode(':', $rule, 2), 2, '');
            $numeric = $has('int') || $has('decimal');
            $size    = $numeric ? (float) $value : (float) mb_strlen($value);
            switch ($name) {
                case 'min':
                    if ($size < (float) $arg) {
                        $this->fail($field, $numeric
                            ? ":field doit être supérieur ou égal à $arg."
                            : ":field doit contenir au moins $arg caractères.");
                    }
                    break;
                case 'max':
                    if ($size > (float) $arg) {
                        $this->fail($field, $numeric
                            ? ":field doit être inférieur ou égal à $arg."
                            : ":field doit contenir au plus $arg caractères.");
                    }
                    break;
                case 'in':
                    if (!in_array($value, explode(',', $arg), true)) {
                        $this->fail($field, ':field contient une valeur non autorisée.');
                    }
                    break;
                case 'regex':
                    if (@preg_match($arg, $value) !== 1) {
                        $this->fail($field, ':field a un format invalide.');
                    }
                    break;
                case 'confirmed':
                    $other = $this->data[$field . '_confirmation'] ?? null;
                    if (!is_string($other) || !hash_equals($value, $other)) {
                        $this->fail($field, 'La confirmation de :field ne correspond pas.');
                    }
                    break;
            }
        }

        if (!isset($this->errors[$field])) {
            $this->clean[$field] = $typed;
        }
    }

    private function validDate(string $value, string $format): bool
    {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        return $date !== false && $date->format($format) === $value;
    }

    private function toBool(mixed $value, string $field): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        $truthy = [true, 1, '1', 'on', 'true', 'oui'];
        $falsy  = [false, 0, '0', 'off', 'false', 'non'];
        if (in_array($value, $truthy, true)) {
            return true;
        }
        if (!in_array($value, $falsy, true)) {
            $this->fail($field, ':field est invalide.');
        }
        return false;
    }
}

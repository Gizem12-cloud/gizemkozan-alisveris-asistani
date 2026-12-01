<?php

namespace App\AI;

// Gece işi 8c (2026-12-01): modelin araç çağrısını, o turda açılmış araçların şemasına göre denetler (yalnız intent yolu).
//   - açılmamış (SkillSelection'ın vermediği) ya da bilinmeyen araç → not_allowed (çalıştırılmaz);
//   - şemada olmayan anahtar atılır, tip zorlanarak dönüştürülür ("3" → 3, "true" → true) → coerced (istek reddedilmez);
//   - zorunlu alan eksik ya da tip zorlanamıyor → invalid (şema hatası: model bir kez yeniden çağrılır).
// browserAction'ın kimlik ve adet doğrulaması ayrıca aynen çalışır.
final class ToolCallValidator
{
    /**
     * @param  array{name: ?string, arguments: mixed}  $call
     * @param  list<array>  $definitions  bu turda modele gösterilen araç tanımları
     * @return array{status: 'ok'|'not_allowed'|'invalid', arguments: array, coerced: bool}
     */
    public function validate(array $call, array $definitions): array
    {
        $definition = null;
        foreach ($definitions as $candidate) {
            if (($candidate['function']['name'] ?? null) === ($call['name'] ?? null)) {
                $definition = $candidate['function'];
                break;
            }
        }
        if ($definition === null) {
            return ['status' => 'not_allowed', 'arguments' => [], 'coerced' => false];
        }

        $arguments = $call['arguments'] ?? [];
        if (! is_array($arguments)) {
            return ['status' => 'invalid', 'arguments' => [], 'coerced' => false];
        }

        $properties = $definition['parameters']['properties'] ?? [];
        $required = $definition['parameters']['required'] ?? [];
        $coerced = false;
        $clean = [];

        foreach ($arguments as $key => $value) {
            if (! isset($properties[$key]) || $value === null) {
                $coerced = true;

                continue;
            }
            $converted = self::coerce($value, (string) ($properties[$key]['type'] ?? 'string'));
            if ($converted === self::INVALID) {
                return ['status' => 'invalid', 'arguments' => [], 'coerced' => $coerced];
            }
            if ($converted !== $value) {
                $coerced = true;
            }
            $clean[$key] = $converted;
        }

        foreach ($required as $key) {
            if (! array_key_exists($key, $clean)) {
                return ['status' => 'invalid', 'arguments' => [], 'coerced' => $coerced];
            }
        }

        return ['status' => 'ok', 'arguments' => $clean, 'coerced' => $coerced];
    }

    private const INVALID = "\0geçersiz";

    private static function coerce(mixed $value, string $type): mixed
    {
        return match ($type) {
            'integer' => match (true) {
                is_int($value) => $value,
                is_float($value) && floor($value) === $value => (int) $value,
                is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1 => (int) trim($value),
                default => self::INVALID,
            },
            'number' => match (true) {
                is_int($value) || is_float($value) => $value,
                is_string($value) && is_numeric(trim(str_replace(',', '.', $value))) => trim(str_replace(',', '.', $value)) + 0,
                default => self::INVALID,
            },
            'boolean' => match (true) {
                is_bool($value) => $value,
                is_string($value) && in_array(strtolower(trim($value)), ['true', '1', 'evet'], true) => true,
                is_string($value) && in_array(strtolower(trim($value)), ['false', '0', 'hayir', 'hayır'], true) => false,
                $value === 1 || $value === 0 => (bool) $value,
                default => self::INVALID,
            },
            'string' => match (true) {
                is_string($value) => $value,
                is_int($value) || is_float($value) => (string) $value,
                default => self::INVALID,
            },
            default => $value,
        };
    }
}

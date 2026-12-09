<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** CPF (11 dígitos) ou CNPJ (14 dígitos) com dígitos verificadores corretos. */
class ValidCpfOrCnpj implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        if (strlen($digits) === 11) {
            (new ValidCpf)->validate($attribute, $digits, $fail);

            return;
        }

        if (strlen($digits) === 14 && self::validCnpj($digits)) {
            return;
        }

        $fail('Informe um CPF ou CNPJ válido.');
    }

    public static function isCnpj(string $value): bool
    {
        return strlen(preg_replace('/\D/', '', $value) ?? '') === 14;
    }

    private static function validCnpj(string $cnpj): bool
    {
        if (preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cnpj[$i] * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - ($sum % 11);
            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }
}

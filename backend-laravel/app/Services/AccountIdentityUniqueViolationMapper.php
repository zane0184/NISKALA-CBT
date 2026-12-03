<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class AccountIdentityUniqueViolationMapper
{
    /**
     * Only known global identity indexes may be translated into field errors.
     * Other integrity failures must retain their original exception path.
     */
    private const INDEX_FIELDS = [
        'users_username_global_unique' => 'username',
        'users_email_global_unique' => 'email',
        'teacher_profiles_nip_global_unique' => 'nip',
        'teacher_profiles_nik_global_unique' => 'nik',
        'teacher_profiles_nuptk_global_unique' => 'nuptk',
        'student_profiles_nisn_global_unique' => 'nisn',
    ];

    public function toValidationException(QueryException $exception): ?ValidationException
    {
        $errorInfo = $exception->errorInfo ?? [];
        $sqlState = (string) ($errorInfo[0] ?? '');
        $driverCode = (int) ($errorInfo[1] ?? 0);

        // MySQL duplicate key is SQLSTATE 23000 / driver error 1062.
        if ($sqlState !== '23000' || $driverCode !== 1062) {
            return null;
        }

        $message = $exception->getMessage();
        foreach (self::INDEX_FIELDS as $indexName => $field) {
            if (str_contains($message, $indexName)) {
                $label = match ($field) {
                    'username' => 'Username',
                    'email' => 'Email',
                    'nip' => 'NIP',
                    'nik' => 'NIK',
                    'nuptk' => 'NUPTK',
                    'nisn' => 'NISN',
                };

                return ValidationException::withMessages([
                    $field => "{$label} sudah digunakan pada instalasi madrasah ini.",
                ]);
            }
        }

        return null;
    }
}

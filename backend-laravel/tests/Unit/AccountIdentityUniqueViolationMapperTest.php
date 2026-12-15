<?php

namespace Tests\Unit;

use App\Services\AccountIdentityUniqueViolationMapper;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;

class AccountIdentityUniqueViolationMapperTest extends TestCase
{
    public function test_known_global_identity_indexes_map_to_safe_field_errors(): void
    {
        $cases = [
            'users_username_global_unique' => 'username',
            'users_email_global_unique' => 'email',
            'teacher_profiles_nip_global_unique' => 'nip',
            'teacher_profiles_nik_global_unique' => 'nik',
            'teacher_profiles_nuptk_global_unique' => 'nuptk',
            'student_profiles_nisn_global_unique' => 'nisn',
        ];

        foreach ($cases as $index => $field) {
            $exception = $this->duplicateKeyException($index);
            $validation = app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception);

            $this->assertInstanceOf(ValidationException::class, $validation);
            $this->assertArrayHasKey($field, $validation->errors());
            $this->assertStringNotContainsString('private@example.test', $validation->getMessage());
            $this->assertStringNotContainsString('1234567890', $validation->getMessage());
        }
    }

    public function test_unknown_unique_index_is_not_swallowed_or_relabelled(): void
    {
        $exception = $this->duplicateKeyException('unrelated_table_unique');

        $this->assertNull(
            app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception)
        );
    }

    public function test_non_duplicate_integrity_errors_are_not_mapped(): void
    {
        $previous = new PDOException('foreign key constraint fails');
        $previous->errorInfo = ['23000', 1452, 'foreign key constraint fails'];
        $exception = new QueryException('mysql', 'insert into users (...) values (...)', [], $previous);

        $this->assertNull(
            app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception)
        );
    }

    public function test_non_integrity_errors_are_not_mapped_even_if_message_mentions_known_index(): void
    {
        $previous = new PDOException('users_username_global_unique');
        $previous->errorInfo = ['HY000', 1205, 'lock wait timeout'];
        $exception = new QueryException('mysql', 'insert into users (...) values (...)', [], $previous);

        $this->assertNull(
            app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception)
        );
    }

    private function duplicateKeyException(string $index): QueryException
    {
        $previous = new PDOException("Duplicate entry for key '{$index}'");
        $previous->errorInfo = ['23000', 1062, "Duplicate entry for key '{$index}'"];

        return new QueryException(
            'mysql',
            'insert into account_identity (...) values (...)',
            [],
            $previous
        );
    }
}

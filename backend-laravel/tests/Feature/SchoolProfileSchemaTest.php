<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchoolProfileSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_profiles_schema_is_local_and_preserves_profile_fields(): void
    {
        $this->assertTrue(Schema::hasTable('school_profiles'));

        $this->assertTrue(Schema::hasColumns('school_profiles', [
            'id',
            'name',
            'short_name',
            'level',
            'ownership_status',
            'nsm',
            'npsn',
            'address',
            'village',
            'district',
            'city',
            'province',
            'postal_code',
            'phone',
            'email',
            'website',
            'principal_name',
            'additional_info',
            'logo_path',
            'document_logo_path',
            'favicon_path',
            'status',
            'migration_source_id',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));

        $this->assertFalse(Schema::hasColumn('school_profiles', 'tenant_id'));
        $this->assertFalse(Schema::hasColumn('school_profiles', 'tenant_code'));
    }

    public function test_school_profile_identity_columns_have_unique_indexes(): void
    {
        $indexes = Schema::getIndexes('school_profiles');

        foreach (['nsm', 'npsn', 'migration_source_id'] as $column) {
            $this->assertTrue(
                collect($indexes)->contains(
                    fn (array $index): bool => ($index['unique'] ?? false)
                        && ($index['columns'] ?? []) === [$column]
                ),
                "Expected a unique index for school_profiles.{$column}."
            );
        }
    }
}

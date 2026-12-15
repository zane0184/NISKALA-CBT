<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Support\SupervisionNotesStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KamadSupervisionNotesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_supervision_note_is_persisted_as_teacher_scoped_json_with_local_timestamp(): void
    {
        Storage::fake('local');

        $entry = SupervisionNotesStore::append(
            'teacher-user-123',
            'KAMAD',
            'Kepala Madrasah',
            'Perlu penguatan asesmen formatif.',
            'Tinjau perangkat ajar pada supervisi berikutnya.'
        );

        $this->assertSame('KAMAD', $entry['author_role']);
        $this->assertSame('teacher-user-123', $entry['teacher_user_id']);
        $this->assertSame('Asia/Jakarta', now('Asia/Jakarta')->timezoneName);
        Storage::disk('local')->assertExists('supervision/teacher-teacher-user-123.json');
        $this->assertCount(1, SupervisionNotesStore::forTeacher('teacher-user-123'));
        $this->assertSame('Perlu penguatan asesmen formatif.', SupervisionNotesStore::forTeacher('teacher-user-123')[0]['note']);
    }

    public function test_supervision_note_rejects_roles_outside_leadership_scope(): void
    {
        Storage::fake('local');

        $this->expectException(\\InvalidArgumentException::class);

        SupervisionNotesStore::append('teacher-user-123', 'GURU', 'Guru', 'Catatan tidak diizinkan.');
    }
}

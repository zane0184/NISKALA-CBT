<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class DocxImagePreviewController extends Controller
{
    public function show(Request $request, string $token, string $file)
    {
        abort_unless($request->user(), 401);
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);
        abort_unless(preg_match('/^[a-z0-9]{32}\\.(jpg|png)$/', $file) === 1, 404);

        $preview = session()->get('teacher_docx_image_previews.' . $token);
        abort_unless(is_array($preview), 404);
        abort_unless(hash_equals((string) ($preview['user_id'] ?? ''), (string) $request->user()->id), 404);
        abort_unless(hash_equals((string) ($preview['tenant_id'] ?? ''), (string) $request->user()->tenant_id), 404);
        abort_unless((int) ($preview['expires_at'] ?? 0) >= now()->timestamp, 404);

        $metadata = $preview['files'][$file] ?? null;
        abort_unless(is_array($metadata), 404);
        $mime = $metadata['mime_type'] ?? null;
        abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true), 404);

        $expectedPath = 'docx-import-previews/' . $token . '/' . $file;
        abort_unless(($metadata['path'] ?? null) === $expectedPath, 404);
        abort_unless(Storage::disk('local')->exists($expectedPath), 404);

        $contents = Storage::disk('local')->get($expectedPath);
        abort_if(!is_string($contents) || $contents === '', 404);
        abort_unless(
            is_string($metadata['sha256'] ?? null)
            && hash_equals($metadata['sha256'], hash('sha256', $contents)),
            404
        );

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($contents),
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . $file . '"',
        ]);
    }
}

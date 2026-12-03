<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TagController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(
            $request->user()?->hasExactRole('GURU') && $request->user()->hasPermission('question.view'),
            403
        );

        return response()->json(['success' => true, 'data' => Tag::query()->orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        abort_unless(
            $request->user()?->hasExactRole('GURU') && $request->user()->hasPermission('question.manage'),
            403
        );

        $validated = $request->validate([
            'name' => 'required|string|max:50',
        ]);

        $tag = Tag::create([
            'name' => $validated['name'],
            'slug' => Str::slug($validated['name']),
        ]);

        return response()->json(['success' => true, 'data' => $tag], 201);
    }

    public function destroy(Request $request, Tag $tag)
    {
        abort_unless(
            $request->user()?->hasExactRole('GURU') && $request->user()->hasPermission('question.manage'),
            403
        );
        abort_unless((string) $tag->tenant_id === (string) $request->user()->tenant_id, 404);

        $tag->delete();
        return response()->json(['success' => true]);
    }
}

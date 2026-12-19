<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProfileResource;
use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProfileController extends Controller
{
    /** Search by username, name or about (Scout, database engine). */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return ProfileResource::collection(
            Profile::search($validated['q'] ?? '')->paginate(25),
        );
    }

    public function show(string $username): ProfileResource
    {
        return new ProfileResource(
            Profile::query()->where('username', strtolower($username))->firstOrFail(),
        );
    }
}

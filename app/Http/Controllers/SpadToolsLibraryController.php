<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class SpadToolsLibraryController extends Controller
{
    public function index(Request $request)
    {
        $userId = $this->userId($request);
        $preferences = DB::table('spad_tools_preferences')->where('user_id', $userId)->value('preferences');
        $results = DB::table('spad_tools_saved_results')->where('user_id', $userId)
            ->orderByDesc('updated_at')->orderBy('tool_id')->get(['tool_id', 'result', 'updated_at'])
            ->map(fn ($row) => [
                'toolId' => (int) $row->tool_id,
                'calculation' => json_decode(Crypt::decryptString($row->result), true, 512, JSON_THROW_ON_ERROR),
                'updatedAt' => $row->updated_at,
            ]);

        return $this->respond([
            'preferences' => $preferences === null ? null : json_decode($preferences, true, 512, JSON_THROW_ON_ERROR),
            'results' => $results,
        ]);
    }

    public function savePreferences(Request $request)
    {
        $userId = $this->userId($request);
        $validated = $request->validate([
            'favorites' => 'present|array|max:30',
            'favorites.*' => 'required|integer|between:1,420|distinct',
            'recent' => 'present|array|max:30',
            'recent.*' => 'required|integer|between:1,420|distinct',
        ]);
        $preferences = [
            'favorites' => array_values(array_map('intval', $validated['favorites'])),
            'recent' => array_values(array_map('intval', $validated['recent'])),
        ];

        DB::table('spad_tools_preferences')->upsert([
            'user_id' => $userId,
            'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
        ], ['user_id'], ['preferences']);

        return $this->respond($preferences);
    }

    public function saveResult(Request $request, int $tool)
    {
        $userId = $this->userId($request);
        abort_if($tool < 1 || $tool > 420, 404);
        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'project' => 'nullable|string|max:120',
            'inputs' => 'present|array|max:35',
            'inputs.*' => 'nullable|string|max:4096',
            'result' => 'required|string|max:16000',
        ]);
        $calculation = json_encode($validated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        abort_if(strlen($calculation) > 60000, 422);

        DB::table('spad_tools_saved_results')->upsert([
            'user_id' => $userId,
            'tool_id' => $tool,
            'result' => Crypt::encryptString($calculation),
            'updated_at' => now(),
        ], ['user_id', 'tool_id'], ['result', 'updated_at']);

        return $this->respond(['saved' => true]);
    }

    public function deleteResult(Request $request, int $tool)
    {
        DB::table('spad_tools_saved_results')->where('user_id', $this->userId($request))
            ->where('tool_id', $tool)->delete();

        return $this->respond(['deleted' => true]);
    }

    private function userId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        return (int) $user->getAuthIdentifier();
    }

    private function respond(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}

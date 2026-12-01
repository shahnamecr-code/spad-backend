<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SpadEngineeringAccessController extends Controller
{
    public function show(Request $request)
    {
        $profession = DB::table('spad_engineering_memberships')
            ->where('user_id', $request->user()->id)->value('profession');

        return response()->json(['data' => [
            'access' => true,
            'name' => trim($request->user()->full_name),
            'profession' => $profession,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function enroll(Request $request)
    {
        $data = $request->validate(['profession' => 'required|in:architect,engineer']);
        DB::table('spad_engineering_memberships')->insertOrIgnore([
            'user_id' => $request->user()->id,
            'profession' => $data['profession'],
            'created_at' => now(),
        ]);

        return $this->show($request);
    }
}

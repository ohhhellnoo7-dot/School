<?php

namespace App\Http\Controllers;

use App\Services\SchoolUndo;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class UndoController extends Controller
{
    public function latest(Request $request)
    {
        $step = SchoolUndo::history($request->user())->first(['id', 'label', 'created_at']);

        return response()->json(['step' => $step])->header('Cache-Control', 'no-store');
    }

    public function restore(Request $request, SchoolUndo $undo)
    {
        $request->validate(['step' => 'required|integer']);
        try {
            $undo->restore($request->user(), $request->integer('step'));
        } catch (QueryException $e) {
            report($e);

            return response()->json(['message' => 'Related records have changed. Nothing was restored.'], 409);
        }

        return response()->json(['restored' => true]);
    }
}

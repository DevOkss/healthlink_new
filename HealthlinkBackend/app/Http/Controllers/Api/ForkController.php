<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OfficialScope;
use App\Services\RecordForker;
use App\Services\ScopeService;
use Illuminate\Http\Request;

/**
 * Forks a locked record into the next calendar year's working copy.
 *
 * Household collection is annual, so an offline edit to a PHN-received record
 * is not applied in place — it is carried forward to the new year's copy. The
 * client calls this after a lock-409 and replays its update against the new ID.
 */
class ForkController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'record_type' => 'required|string|in:' . implode(',', RecordForker::LEVELS),
            'record_id' => 'required|integer|min:1',
            'calendar_year' => 'nullable|integer|min:2000|max:2100',
        ]);

        $type = $data['record_type'];
        $id = (int) $data['record_id'];

        ScopeService::assertCanAccessRecord($request, $type, $id);

        $year = $data['calendar_year'] ?? null;
        $result = app(RecordForker::class)->fork($type, $id, $year);

        // Forking into a year whose copy is *already* received would just move
        // the conflict one year along. Say so plainly instead of letting the
        // client retry until it loops.
        if (OfficialScope::isReceived($type, $result['record_id'])) {
            return response()->json([
                'message' => 'The ' . $result['calendar_year'] . ' copy of this record is also already received by the PHN and locked.',
                'code' => 'target_locked',
                'record_type' => $type,
                'record_id' => $result['record_id'],
                'calendar_year' => $result['calendar_year'],
            ], 409);
        }

        return response()->json(['data' => $result], 201);
    }
}
<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\Request;

class NotificationController extends Controller {
    public function index(Request $request) {
        $q = Notification::where('user_id', $request->user()->id)
            ->with('submission:id,status,submission_type,calendar_year')
            ->orderByRaw('read_at IS NOT NULL, created_at DESC');
        if ($request->boolean('unread_only')) $q->unread();
        $list = $q->paginate($request->integer('per_page', 15));
        return response()->json([
            'data' => $list->items(),
            'meta' => ['unread' => Notification::where('user_id', $request->user()->id)->unread()->count()],
            'links' => ['next' => $list->nextPageUrl(), 'prev' => $list->previousPageUrl()],
        ]);
    }
    public function read(Request $request, Notification $notification) {
        if ($notification->user_id !== $request->user()->id) return response()->json(['message' => 'Forbidden'], 403);
        $notification->read_at = now();
        $notification->save();
        return response()->json(['data' => $notification]);
    }
    public function readAll(Request $request) {
        Notification::where('user_id', $request->user()->id)->unread()->update(['read_at' => now()]);
        return response()->json(['message' => 'All marked as read']);
    }
    public function destroy(Request $request, Notification $notification) {
        if ($notification->user_id !== $request->user()->id) return response()->json(['message' => 'Forbidden'], 403);
        $notification->delete();
        return response()->json(['message' => 'Deleted']);
    }
    public function clearRead(Request $request) {
        $n = Notification::where('user_id', $request->user()->id)->whereNotNull('read_at')->delete();
        return response()->json(['message' => "Cleared {$n} read notifications"]);
    }
}

<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller {
    public function login(Request $request) {
        $data = $request->validate(['username' => 'required|string', 'password' => 'required|string']);
        $user = User::with(['role', 'barangays', 'clusters'])->where('username', $data['username'])->first();
        if (!$user || !Hash::check($data['password'], $user->password) || !$user->is_active) {
            return response()->json(['message' => 'Invalid credentials'], 422);
        }
        // No expiresAt and Sanctum expiration is null: the token stays valid
        // across app restarts until logout or explicit revocation.
        $token = $user->createToken('pwa')->plainTextToken;
        return response()->json(['token' => $token, 'user' => $user]);
    }
    public function me(Request $request) {
        return response()->json(['data' => $request->user()->load(['role', 'barangays', 'clusters'])]);
    }
    public function logout(Request $request) {
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['message' => 'Logged out']);
    }
}

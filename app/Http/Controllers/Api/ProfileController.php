<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\EmailVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Account settings: name (optional), light/dark appearance and email; the email changes only after a code sent to the new address. */
class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'theme' => ['sometimes', 'nullable', 'in:light,dark,system'],
        ]);

        // Only what was sent: saving the theme must not clear the name.
        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']) ?: null;
        }

        $user = $request->user();
        $user->forceFill($data)->save();

        return response()->json(['message' => 'Your account details were saved.', 'user' => new UserResource($user)]);
    }

    public function sendEmailCode(Request $request, EmailVerificationService $verifier): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));

        try {
            $this->ensureEmailFree($request->user(), $email);
            $verifier->generateAndSend($email);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'A verification code was sent to the new email.']);
    }

    public function verifyEmail(Request $request, EmailVerificationService $verifier): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'code' => ['required', 'string', 'size:6'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $user = $request->user();

        try {
            $this->ensureEmailFree($user, $email);
            $verifier->verify($email, $data['code']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();

        return response()->json(['message' => 'Your email was changed and verified.', 'user' => new UserResource($user)]);
    }

    private function ensureEmailFree(User $user, string $email): void
    {
        if ($user->email && mb_strtolower($user->email) === $email && $user->email_verified_at) {
            throw new InvalidArgumentException('This email is already on your account.');
        }
        if (User::whereRaw('LOWER(email) = ?', [$email])->whereKeyNot($user->id)->exists()) {
            throw new InvalidArgumentException('This email is already used by another account.');
        }
    }
}

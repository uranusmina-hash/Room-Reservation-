<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rule;

/** Admin only (see routes/web.php). */
class UserController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/^[^<>]*$/'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'role' => ['required', Rule::in(User::CREATABLE_ROLES)],
        ], [
            'email.email' => 'Please enter a valid email address.',
            'email.unique' => 'An account with that email already exists.',
            'password' => 'Password must be at least 8 characters with letters and numbers.',
        ]);

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->forceFill(['role' => $data['role'], 'status' => 'approved', 'must_change_password' => true])->save();

        return response()->json([
            'message' => 'Account created for ' . e($data['name']) . '. Give them the email and temporary password.',
        ], 201);
    }

    /**
     * Bulk-create accounts from rows parsed out of an uploaded CSV file.
     * The browser sends the rows in small batches (password hashing is slow),
     * so one request never has to hash hundreds of passwords at once.
     *
     * Each row: name, email, [password], [role]. A blank password is generated;
     * a blank role falls back to default_role. Bad rows are reported, not fatal.
     */
    public function bulkStore(Request $request)
    {
        $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:50'],
            'default_role' => ['required', Rule::in(User::CREATABLE_ROLES)],
            'first_row' => ['sometimes', 'integer', 'min:1'],
        ]);

        $firstRow = (int) $request->input('first_row', 1);
        $defaultRole = $request->input('default_role');
        $created = [];
        $failed = [];
        $seen = [];

        foreach ($request->input('rows') as $i => $row) {
            $line = $firstRow + $i; // line number in the uploaded file, header excluded
            $row = is_array($row) ? $row : [];

            $name = trim((string) ($row['name'] ?? ''));
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $password = (string) ($row['password'] ?? '');
            $role = strtolower(trim((string) ($row['role'] ?? '')));

            $generated = $password === '';
            if ($generated) {
                do { // letters + numbers, always at least one of each
                    $password = Str::password(10, symbols: false);
                } while (! preg_match('/[A-Za-z]/', $password) || ! preg_match('/\d/', $password));
            }
            if ($role === '') {
                $role = $defaultRole;
            }

            $v = Validator::make(
                ['name' => $name, 'email' => $email, 'password' => $password, 'role' => $role],
                [
                    'name' => ['required', 'string', 'max:255', 'regex:/^[^<>]*$/'],
                    'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                    'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
                    'role' => ['required', Rule::in(User::CREATABLE_ROLES)],
                ],
                [
                    'email.email' => 'Invalid email address.',
                    'email.unique' => 'An account with that email already exists.',
                    'password' => 'Password must be at least 8 characters with letters and numbers.',
                    'role.in' => 'Role must be teacher, staff or student.',
                    'name.regex' => 'Name contains invalid characters.',
                ]
            );

            if ($v->fails()) {
                $failed[] = ['row' => $line, 'email' => $email, 'reason' => $v->errors()->first()];
                continue;
            }

            if (isset($seen[$email])) {
                $failed[] = ['row' => $line, 'email' => $email, 'reason' => 'Duplicate email in the file.'];
                continue;
            }
            $seen[$email] = true;

            $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
            $user->forceFill(['role' => $role, 'status' => 'approved', 'must_change_password' => true])->save();

            $created[] = [
                'id' => $user->id,
                'row' => $line,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'password' => $password,
            ];
        }

        return response()->json(['created' => $created, 'failed' => $failed]);
    }

    /**
     * Undo a cancelled bulk import. Only removes accounts that were just created
     * by an import (recent, non-admin, still on their first-login password), so a
     * crafted request can't be used to delete real, active accounts.
     */
    public function bulkRollback(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
        ]);

        $deleted = User::whereIn('id', $data['ids'])
            ->whereIn('role', User::CREATABLE_ROLES)
            ->where('must_change_password', true)
            ->where('created_at', '>=', now()->subHours(2))
            ->delete();

        return response()->json(['deleted' => $deleted]);
    }

    /** Change a user's role and/or block / reactivate them. */
    public function update(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403, 'The administrator account cannot be changed here.');

        $data = $request->validate([
            'role' => ['sometimes', Rule::in(User::CREATABLE_ROLES)],
            'status' => ['sometimes', Rule::in(['approved', 'blocked'])],
        ]);

        $user->forceFill($data)->save();

        if (($data['status'] ?? null) === 'blocked') {
            DB::table('sessions')->where('user_id', $user->id)->delete(); // kick them out now
        }

        $message = match (true) {
            ($data['status'] ?? null) === 'blocked' => e($user->name) . ' has been blocked.',
            ($data['status'] ?? null) === 'approved' => e($user->name) . ' has been reactivated.',
            default => e($user->name) . "'s role was updated.",
        };

        return response()->json(['message' => $message]);
    }

    public function destroy(User $user)
    {
        abort_if($user->isAdmin(), 403, 'The administrator account cannot be removed.');

        $user->delete(); // reservations, notifications and reset requests cascade

        return response()->json(['message' => 'User account removed.']);
    }
}
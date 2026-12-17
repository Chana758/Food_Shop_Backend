<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request){
        // Validate registration request
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => 'required|string|max:20',
            'password' => 'required|string|min:8|confirmed',
        ]); 
        try {
            // Create new user
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),// Encryption password
                'role' => 'customer', //default role customer
            ]);
            // Generate access token
            $token = $user->createToken('auth_token')->plainTextToken;

            // Return successful response
            return response()->json([
                'status' => 'success',
                'message' => 'User registered successfully',
                'user' => $user,
                'access_token' => $token, 
                'token_type' => 'Bearer', 
                
                ], 201); 
        } catch (\Throwable $th) {
            return $this->fail($th, 'Registration failed.');
        }
    }
   /**
 * Login function
 */
    public function login(Request $request) {
        
        // Validate login  request
        $request->validate([
            'email'    => 'required|email',    
            'password' => 'required',          
        ]);

        try {
            
            // validate() only checks the email and password; the API uses tokens, not a session.
            if (! Auth::guard('web')->validate($request->only('email', 'password'))) { // Take only 2 columns.
                
                // Return error if authentication fails
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Invalid email or password'
                ], 401);// No access because authentication failed.
            }

            // Get the user with this email from the database and put it in $user. 
            $user = User::where('email', $request->email)->firstOrFail();

            if ($user->status === 'blocked') {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Your account has been blocked by admin.',
                ], 403);
            }

            // Generate new access token
            $token = $user->createToken('auth_token')->plainTextToken;

            // Return user data and access token
            return response()->json([
                'status'       => 'success',
                'message'      => 'you have successfully logged in',
                'user'           => $user,                   // Return user information (including role)
                'access_token' => $token,                  // Send token to React for localStorage storage
                'token_type'   => 'Bearer',
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th, 'There is a technical issue.');
        }
    }

    /** Sign out this device: its token stops working. */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Logged out.',
        ], 200);
    }

    /**
     * Change the logged-in user's password (Admin > Settings > Security).
     * Demo accounts are shared publicly, so they are not allowed to change it.
     */
    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if ($user->isDemo()) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'demo_account',
                'message' => 'Demo accounts cannot change their password.',
            ], 403);
        }

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'wrong_password',
                'message' => 'The current password is incorrect.',
                'errors'  => ['current_password' => ['The current password is incorrect.']],
            ], 422);
        }

        $user->password = $validated['password']; // the 'hashed' cast hashes it
        $user->save();

        // Sign out other devices; keep the current token
        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Password updated.',
        ], 200);
    }
}

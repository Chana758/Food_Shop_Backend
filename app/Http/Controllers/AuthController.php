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
            //throw $th;
            return response()->json([
                'status' => 'error',
                'message' => 'Registration failed: ' . $th->getMessage(), 
            ], 500); 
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
            
            // Auth::attempt() takes the email and password entered by the user and checks whether it matches the user in the database.
            if (!Auth::attempt($request->only('email', 'password'))) { // Take only 2 columns.
                
                // Return error if authentication fails
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Invalid email or password'
                ], 401);// No access because authentication failed.
            }

            // Get the user with this email from the database and put it in $user. 
            $user = User::where('email', $request->email)->firstOrFail();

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

        } catch (\Exception $e) {
            
            // Handle server errors
            return response()->json([
                'status'  => 'error',
                'message' => 'There is a technical issue: ' . $e->getMessage(),
            ], 500);
        }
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

        if (str_starts_with((string) $user->email, 'demo-') && str_ends_with((string) $user->email, '@example.com')) {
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

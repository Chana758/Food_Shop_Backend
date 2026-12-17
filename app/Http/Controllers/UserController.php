<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    /**
     * Retrieve all users with the 'staff' role.
     */
    public function getStaff() 
    {
        try {
            $staff = User::where('role', 'staff')->get();
            return response()->json([
                'status' => 'success',
                'data'   => $staff
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Create a new staff member.
     * Password is required here.
     */
    public function store(Request $request) 
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'phone'    => 'nullable|string|max:20',
            'password' => 'required|string|min:8',
        ]);

        try {
            $staff = User::create([
                'name'     => $request->name,
                'email'    => $request->email,
                'phone'    => $request->phone,
                'password' => Hash::make($request->password),
                'role'     => 'staff',
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Staff added successfully',
                'data'    => $staff
            ], 201);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Update existing staff information.
     */
    public function updateStaff(Request $request, $id) 
    {
        $request->validate([
            'name'  => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $id,
            'phone' => 'nullable|string|max:20',
        ]);

        try {
            $staff = User::where('role', 'staff')->findOrFail($id); // never an admin or a customer
            $staff->update($request->only(['name', 'email', 'phone']));
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Staff updated successfully',
                'data'    => $staff
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Delete a staff member.
     */
    public function destroyStaff($id) 
    {
        try {
            $staff = User::where('role', 'staff')->findOrFail($id); // never an admin or a customer
            $this->assertNoOrders($staff);
            $staff->delete();
            return response()->json([
                'status'  => 'success',
                'message' => 'Staff removed successfully'
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Retrieve all users with the 'customer' role.
     */
    public function getCustomers() 
    {
        try {
            $customers = User::where('role', 'customer')->get();
            
            return response()->json([
                'status' => 'success',
                'data'   => $customers
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Create a new customer.
     */
    public function storeCustomer(Request $request) 
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'phone'    => 'nullable|string|max:20',
            'password' => 'required|string|min:8', 
        ]);

        try {
            $customer = User::create([
                'name'     => $request->name,
                'email'    => $request->email,
                'phone'    => $request->phone,
                'password' => Hash::make($request->password), 
                'role'     => 'customer',
                'status'   => 'active', 
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Customer created successfully',
                'data'    => $customer
            ], 201);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Update specific customer information.
     */
    public function updateCustomer(Request $request, $id) 
    {
        $request->validate([
            'name'  => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $id,
            'phone' => 'nullable|string|max:20',
        ]);

        try {
            $user = User::where('role', 'customer')->findOrFail($id);
            $user->update($request->only(['name', 'email', 'phone']));
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Customer updated successfully'
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th, 'Failed to update customer.');
        }
    }

    /**
     * Delete a customer.
     */
    public function destroyCustomer($id) 
    {
        try {
            $customer = User::findOrFail($id);
            
            if ($customer->role !== 'customer') {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized action'], 403);
            }

            $this->assertNoOrders($customer);
            $customer->delete();
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Customer removed successfully'
            ], 200);
        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /**
     * Toggle status between 'active' and 'blocked'.
     */
    public function toggleBlockStatus(Request $request, $id) 
    {
        try {
            $customer = User::findOrFail($id);
            if ($customer->role !== 'customer') {
                return response()->json([
                    'status' => 'error', 
                    'message' => 'Unauthorized action'
                ], 403);
            }

            $newStatus = ($customer->status === 'blocked') ? 'active' : 'blocked';
            $customer->update(['status' => $newStatus]);
            
            return response()->json([
                'status'  => 'success',
                'message' => 'Customer has been ' . $newStatus . ' successfully'
            ], 200);

        } catch (\Throwable $th) {
            return $this->fail($th);
        }
    }

    /** Deleting a user also deletes their orders and payments, so the sales history would be lost. */
    private function assertNoOrders(User $user): void
    {
        if (Order::where('user_id', $user->id)->exists()) {
            abort(422, 'This account has orders, so it cannot be deleted.');
        }
    }
}

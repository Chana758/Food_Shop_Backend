<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run()
    {
        \App\Models\User::create([
            'name'     => 'Sam Channa',
            'email'    => 'admin@example.com',
            'password' => bcrypt('removed'), 
            'role'     => 'admin', 
            'phone'    => '012345678', 
        ]);

        \App\Models\User::create([
            'name'     => 'Seng Sarina',
            'email'    => 'staff1@example.com',
            'password' => bcrypt('removed'),
            'role'     => 'staff',
            'phone'    => '012345678',
        ]);
 
        \App\Models\User::create([
            'name'     => 'Vany Vyza',
            'email'    => 'staff2@example.com',
            'password' => bcrypt('removed'), 
            'role'     => 'staff',
            'phone'    => '012345678',
        ]);
        \App\Models\User::create([
            'name'     => 'Staff Name 1',
            'email'    => 'staff1@gmail.com',
            'password' => bcrypt('password123'),
            'role'     => 'staff',
            'phone'    => '097xxxxxxx',
        ]);

        \App\Models\User::create([
            'name'     => 'Staff Name 2', 
            'email'    => 'staff2@gmail.com',
            'password' => bcrypt('password123'),
            'role'     => 'staff',
            'phone'    => '097xxxxxxx',
        ]);
    }
}
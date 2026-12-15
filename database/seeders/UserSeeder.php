<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Branch;
use App\Models\InventoryLocation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class UserSeeder extends Seeder
{
    public function run()
    {
        if (User::exists()) {
            $this->command->warn('Users already exist. Skipping seeding.');
            return;
        }

        $branch = Branch::where('name', 'Main Branch')->first() ?? Branch::first();

        if (!$branch) {
            $this->command->warn('No branches found. Seed branches first.');
            return;
        }

        $users = [
            [
                'name' => 'Julius Mwakajeba (Super Admin)',
                'phone' => '2556555778030',
                'email' => 'admin0@safco.com',
                'role' => 'super-admin',
            ],
            [
                'name' => 'Julius Mwakajeba 1',
                'phone' => '2556555778031',
                'email' => 'admin1@safco.com',
                'role' => 'admin',
            ],
        ];

        foreach ($users as $userData) {
            $user = User::create([
                'name' => $userData['name'],
                'phone' => $userData['phone'],
                'email' => $userData['email'],
                'password' => Hash::make('12345'),
                'company_id' => $branch->company_id,
                'role' => $userData['role'],
                'is_active' => 'yes',
                'sms_verification_code' => '654321',
                'sms_verified_at' => now(),
            ]);

            $user->assignRole($userData['role']);

            // Attach super-admin to Main Branch and its locations
            if ($userData['role'] === 'super-admin') {
                $user->branches()->syncWithoutDetaching([$branch->id]);

                $locations = InventoryLocation::where('branch_id', $branch->id)->get();
                if ($locations->isNotEmpty()) {
                    $syncData = [];
                    foreach ($locations as $location) {
                        $syncData[$location->id] = [
                            'is_default' => false,
                            'branch_id' => $location->branch_id,
                        ];
                    }
                    $user->locations()->syncWithoutDetaching($syncData);

                    $defaultLocationId = $locations->first()->id;
                    DB::table('location_user')
                        ->where('user_id', $user->id)
                        ->update(['is_default' => false]);
                    DB::table('location_user')
                        ->where('user_id', $user->id)
                        ->where('inventory_location_id', $defaultLocationId)
                        ->update(['is_default' => true]);
                }
            }
        }
    }
}

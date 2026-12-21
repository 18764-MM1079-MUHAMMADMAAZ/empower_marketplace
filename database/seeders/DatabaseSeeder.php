<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call(PackageSeeder::class);
        $this->call(QuestionnaireSeeder::class);
        $this->call(CompliancePolicySeeder::class);
        $this->call(IntakeSectionSeeder::class);

        // Admins: a new admin gets a random password nobody knows and sets their own with "Forgot
        // password" on the sign-in page. An admin who already exists is left exactly as they are.

        foreach ([
            'Admin' => 'muhammadkashif8@carecloud.com',
            'Casey' => 'cwessel@carecloud.com',
            'Mitchell Brie' => 'mbrie@empowerhcp.com',
            'Abdullah Jahangir' => 'abdullahjahangir@carecloud.com',
            'Adnan Ali' => 'adnanali2@carecloud.com',
            'Lorraine' => 'lorraine@empowerhcp.com',
        ] as $name => $email) {
            User::firstOrCreate(['email' => $email], [
                'name' => $name,
                'role' => UserRole::Admin,
                'password' => Str::password(32),
            ]);
        }

        // Sample client user for local development
        // User::factory()->create([
        //     'name' => 'Test Client',
        //     'email' => 'client@empower.test',
        //     'role' => UserRole::Client,
        // ]);
    }
}

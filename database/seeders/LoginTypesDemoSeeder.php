<?php

namespace Database\Seeders;

use App\Models\Chore;
use App\Models\Classroom;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Three accounts to try login types with (docs/login-types.md): one Kitchen,
 * one Chores and one ordinary Teacher, all on the same password, plus a
 * starter chores list if there is none.
 *
 * Run it again to reset them: each account goes back to the type below, so
 * a Teacher promoted to Director while testing is a teacher again.
 *
 *     php artisan db:seed --class=LoginTypesDemoSeeder --force
 */
class LoginTypesDemoSeeder extends Seeder
{
    public const PASSWORD = 'AngelNest-Test-2026';

    public const ACCOUNTS = [
        ['email' => 'kitchen.test@angelnest.test', 'name' => 'Kitchen Kim (test)', 'login_type' => 'kitchen', 'job_role' => 'Cook'],
        ['email' => 'chores.test@angelnest.test', 'name' => 'Chores Charlie (test)', 'login_type' => 'chores', 'job_role' => null],
        ['email' => 'teacher.test@angelnest.test', 'name' => 'Teacher Tess (test)', 'login_type' => null, 'job_role' => 'Assistant'],
    ];

    public const CHORES = [
        ['Mop the kitchen floor', 'Kitchen'],
        ['Sanitize toys', 'Toddlers'],
        ['Wipe lunch tables', 'Lunch room'],
        ['Take out garbage and recycling', 'Outside'],
        ['Restock paper towels and soap', 'Bathrooms'],
    ];

    public function run(): void
    {
        $room = Classroom::query()->orderBy('id')->value('name');

        foreach (self::ACCOUNTS as $account) {
            $user = User::firstOrNew(['email' => $account['email']]);
            $user->forceFill([
                'name' => $account['name'],
                'password' => Hash::make(self::PASSWORD),
                'role' => 'teacher',
                'login_type' => $account['login_type'],
                'job_role' => $account['job_role'],
                'must_change_password' => false,
                // Only the teacher holds a room; Kitchen and Chores hold none.
                'classrooms' => $account['login_type'] === null && $room ? [$room] : [],
                'classroom' => $account['login_type'] === null ? $room : null,
            ])->save();
        }

        if (Chore::query()->doesntExist()) {
            foreach (self::CHORES as $i => [$name, $area]) {
                Chore::create(['name' => $name, 'area' => $area, 'position' => $i + 1]);
            }
        }

        $this->command?->info('Login type test accounts ready. Password for all three: '.self::PASSWORD);
    }
}

<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class LoadTestSeeder extends Seeder
{
    /**
     * Canonical email for admin user (for verification).
     */
    public const ADMIN_EMAIL = 'loadtest_admin@example.com';

    /**
     * Canonical path for tokens file.
     */
    public const TOKENS_FILE = 'load_test_tokens.txt';

    /**
     * Run the database seeds.
     *
     * Creates 200 users with tokens for load testing.
     * Tokens are written to storage/load_test_tokens.txt (canonical path).
     *
     * GUARANTEE: First token belongs to admin user (for event creation in load test).
     * This is verified by:
     * 1. Admin user is created FIRST with known email (ADMIN_EMAIL constant)
     * 2. Admin token is written FIRST to the file
     * 3. Test can verify: first line token belongs to user with ADMIN_EMAIL
     */
    public function run(): void
    {
        $tokens = [];
        $userCount = 200;

        // ========================================
        // STEP 1: Create ADMIN user FIRST
        // ========================================
        $adminUser = User::create([
            'name' => 'Load Test Admin',
            'email' => self::ADMIN_EMAIL,
            'password' => Hash::make('password'),
        ]);
        $adminToken = $adminUser->createToken('load-test-admin')->plainTextToken;

        // Admin token is FIRST in the array (index 0)
        $tokens[] = $adminToken;

        $this->command->info('✓ Created admin user: '.self::ADMIN_EMAIL);
        $this->command->info("  Admin user ID: {$adminUser->id}");

        // ========================================
        // STEP 2: Create remaining 199 regular users
        // ========================================
        for ($i = 1; $i < $userCount; $i++) {
            $user = User::create([
                'name' => "Load Test User {$i}",
                'email' => "loadtest_user_{$i}@example.com",
                'password' => Hash::make('password'),
            ]);
            $token = $user->createToken('load-test')->plainTextToken;
            $tokens[] = $token;
        }

        // ========================================
        // STEP 3: Write tokens to canonical path
        // ========================================
        $tokensContent = implode("\n", $tokens);
        $tokensPath = storage_path(self::TOKENS_FILE);
        file_put_contents($tokensPath, $tokensContent);

        // ========================================
        // STEP 4: Verify admin is first (self-check)
        // ========================================
        $firstLine = explode("\n", file_get_contents($tokensPath))[0];
        if ($firstLine !== $adminToken) {
            throw new \RuntimeException('CRITICAL: Admin token is not first in file!');
        }

        $this->command->newLine();
        $this->command->info("✓ Created {$userCount} users for load testing");
        $this->command->info("✓ Tokens written to: {$tokensPath}");
        $this->command->info('✓ VERIFIED: First token is ADMIN_TOKEN');
        $this->command->newLine();
        $this->command->info('Usage:');
        $this->command->info('  export ADMIN_TOKEN=$(head -1 storage/'.self::TOKENS_FILE.')');
        $this->command->info('  ./tests/load/load_test.sh');
    }
}

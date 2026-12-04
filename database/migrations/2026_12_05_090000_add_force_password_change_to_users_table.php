<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Make "you must change your first password" real.
 *
 * New accounts were created with force_password_change => true, but there was
 * no such column and nothing read it, so the value was silently dropped and a
 * first password - random, sent in plain text, or for imported staff the same
 * one for everybody - stayed valid for ever.
 *
 * Accounts still on that shared import password are flagged here, so the next
 * time they sign in they are made to choose their own.
 */
return new class extends Migration
{
    public const SHARED_IMPORT_PASSWORD = 'Welcome@123';

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'force_password_change')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('force_password_change')->default(false)->after('password');
            });
        }

        // bcrypt cannot be searched, so each hash is tried. A few dozen people.
        DB::table('users')->select('id', 'password')->orderBy('id')->each(function ($user) {

            if ($user->password && Hash::check(self::SHARED_IMPORT_PASSWORD, $user->password)) {
                DB::table('users')->where('id', $user->id)->update(['force_password_change' => true]);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'force_password_change')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('force_password_change');
            });
        }
    }
};

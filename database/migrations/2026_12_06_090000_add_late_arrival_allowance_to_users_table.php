<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How late one employee may arrive before it counts, set by an admin.
 *
 * Grace has only ever belonged to the shift, so everybody on a shift was held
 * to the same figure. Somebody with a standing arrangement - a long journey,
 * a health reason - needs a number of their own, the way they can already be
 * given one for leaving early. Blank means the shift's own grace.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'late_arrival_allowance_minutes')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedSmallInteger('late_arrival_allowance_minutes')
                    ->nullable()
                    ->after('early_leave_allowance_minutes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'late_arrival_allowance_minutes')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('late_arrival_allowance_minutes');
            });
        }
    }
};

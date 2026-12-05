<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cancelar» a scheduled meeting of psychopedagogy's agenda (screen 10,
 * ClickUp 1dfd3mc4bge delivery 2): the meeting stays in the agenda as
 * «Cancelada» (status `cancelled`) with when and by whom; its calendar event
 * is removed from every calendar with a «Se canceló…» notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psychopedagogy_meetings', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->foreignId('cancelled_by_id')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('psychopedagogy_meetings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by_id');
            $table->dropColumn('cancelled_at');
        });
    }
};

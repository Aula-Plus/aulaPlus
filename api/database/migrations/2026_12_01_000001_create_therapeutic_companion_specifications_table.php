<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Acompañante terapéutico» in the student's file (ClickUp 1dfd3mc4bge,
 * delivery 2): the companion's role for that student is one or more rows —
 * subject («Todas» = null, or one subject), moment (free text) and what the
 * companion does (free text). They replace the single free-text `role`.
 *
 * Nothing is lost: each existing non-empty `role` becomes one row with
 * subject «Todas» (null), an empty moment and the old text as `activity`.
 * `down()` puts the first row's activity back into `role`.
 *
 * `moment` and `activity` describe a minor's support (CLAUDE.md rule 11):
 * they are excluded from the audit diffs (TherapeuticCompanionSpecification).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('therapeutic_companion_specifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('therapeutic_companion_id')->constrained()->cascadeOnDelete();
            // Null = «Todas» (every subject). Subjects soft-delete, so the
            // restriction only guards a hard delete.
            $table->foreignId('subject_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('moment', 160)->nullable();
            $table->string('activity', 500);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['therapeutic_companion_id', 'position']);
        });

        $now = now();
        DB::table('therapeutic_companions')
            ->whereNotNull('role')
            ->where('role', '<>', '')
            ->orderBy('id')
            ->select(['id', 'school_id', 'role'])
            ->chunkById(500, function ($companions) use ($now): void {
                $rows = [];
                foreach ($companions as $companion) {
                    if (trim((string) $companion->role) === '') {
                        continue;
                    }
                    $rows[] = [
                        'school_id' => $companion->school_id,
                        'therapeutic_companion_id' => $companion->id,
                        'subject_id' => null,
                        'moment' => null,
                        'activity' => trim((string) $companion->role),
                        'position' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($rows !== []) {
                    DB::table('therapeutic_companion_specifications')->insert($rows);
                }
            });

        Schema::table('therapeutic_companions', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }

    public function down(): void
    {
        Schema::table('therapeutic_companions', function (Blueprint $table) {
            $table->string('role', 160)->nullable()->after('days');
        });

        DB::table('therapeutic_companion_specifications')
            ->orderBy('therapeutic_companion_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['therapeutic_companion_id', 'activity'])
            ->unique('therapeutic_companion_id')
            ->each(fn ($row) => DB::table('therapeutic_companions')
                ->where('id', $row->therapeutic_companion_id)
                ->update(['role' => mb_substr($row->activity, 0, 160)]));

        Schema::dropIfExists('therapeutic_companion_specifications');
    }
};

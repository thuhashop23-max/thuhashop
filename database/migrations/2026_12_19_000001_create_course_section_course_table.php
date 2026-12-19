<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('course_section_course')) {
            Schema::create('course_section_course', function (Blueprint $table) {
                $table->id();
                $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
                $table->foreignId('course_section_id')->constrained('course_sections')->cascadeOnDelete();
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['course_id', 'course_section_id']);
                $table->index(['course_id', 'sort_order']);
            });
        }

        if (Schema::hasTable('course_sections')) {
            DB::table('course_sections')
                ->orderBy('id')
                ->chunkById(500, function ($rows) {
                    $now = now();
                    $payload = [];
                    foreach ($rows as $row) {
                        $payload[] = [
                            'course_id' => $row->course_id,
                            'course_section_id' => $row->id,
                            'sort_order' => (int) ($row->sort_order ?? 0),
                            'created_at' => $row->created_at ?? $now,
                            'updated_at' => $row->updated_at ?? $now,
                        ];
                    }
                    if (! empty($payload)) {
                        DB::table('course_section_course')->insertOrIgnore($payload);
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_section_course');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('success_showcase_items')) {
            Schema::create('success_showcase_items', function (Blueprint $table) {
                $table->id();
                $table->string('category', 30)->index(); // testimonial, review, result
                $table->string('title', 255);
                $table->string('subtitle', 255)->nullable();
                $table->string('badge', 120)->nullable();
                $table->string('image_url', 500)->nullable();
                $table->string('video_url', 500)->nullable();
                $table->text('quote')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('success_showcase_items');
    }
};

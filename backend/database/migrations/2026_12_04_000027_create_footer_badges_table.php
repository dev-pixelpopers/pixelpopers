<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review and award badges in the website footer (Content → Footer badges):
 * Clutch, Trustpilot, Google reviews, awards… each an uploaded image (or a
 * text pill until one is uploaded) with an optional link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('footer_badges', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('image')->nullable();
            $table->string('url')->nullable();
            $table->unsignedSmallInteger('height')->default(56);
            $table->boolean('new_tab')->default(true);
            $table->boolean('is_published')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // The first badge: Clutch. Add the profile link and the official badge image in the admin.
        DB::table('footer_badges')->insert([
            'name' => 'Reviewed on Clutch',
            'image' => null,
            'url' => null,
            'height' => 56,
            'new_tab' => true,
            'is_published' => true,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('footer_badges');
    }
};

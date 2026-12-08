<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uploaded images (App\Media). One row per distinct image per workspace and collection:
 * identical uploads (same sha256) share the row and its files, so 100k members can point at
 * a handful of pictures. Owners reference a row by id (users.avatar_media_id,
 * products.image_media_id); unreferenced rows are pruned by `media:prune`.
 *
 * Adding nullable columns without a default is a metadata-only change in PostgreSQL, so this
 * is instant on a large users table. Their indexes are built concurrently by the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // avatar | product (App\Media\MediaCollection)
            $table->string('collection', 32);
            // Disk and directory the variants were written to: {directory}/{variant}.webp
            $table->string('disk', 32);
            $table->string('directory');
            // sha256 of the uploaded bytes: dedup key
            $table->char('checksum', 64);
            $table->string('original_mime', 64);
            $table->unsignedBigInteger('original_size');
            // Of the oriented source image
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            // Every variant together: what the workspace's storage quota counts
            $table->unsignedBigInteger('stored_size');
            // {name: {width, height, size}}
            $table->json('variants');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'collection', 'checksum']);
            // The pruner scans for rows untouched since the grace period
            $table->index('updated_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('avatar_media_id')->nullable()->constrained('media')->nullOnDelete();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('image_media_id')->nullable()->constrained('media')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('image_media_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('avatar_media_id');
        });

        Schema::dropIfExists('media');
    }
};

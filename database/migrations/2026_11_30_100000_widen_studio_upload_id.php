<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio (2026-11-30): the bucket's multipart upload ids do not fit in 255
 * characters. Cloudflare R2 (Laravel Cloud's bucket) hands out ids of about
 * 400, and the first video upload in production failed with "Data too long
 * for column 's3UploadId'". TEXT holds any of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_uploads') && Schema::hasColumn('studio_uploads', 's3UploadId')) {
            Schema::table('studio_uploads', function (Blueprint $table) {
                $table->text('s3UploadId')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_uploads') && Schema::hasColumn('studio_uploads', 's3UploadId')) {
            Schema::table('studio_uploads', function (Blueprint $table) {
                $table->string('s3UploadId', 255)->nullable()->change();
            });
        }
    }
};

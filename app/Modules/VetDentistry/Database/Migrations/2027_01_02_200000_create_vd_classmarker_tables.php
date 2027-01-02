<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veterinary Dentistry > ClassMarker (2027-01-02): the monthly continuing-education attendance
 * report that C:\xampp\htdocs\classmarker's "Course Report Generator" made, inside DS AXIS.
 *
 *   vd_cm_courses      one ClassMarker test + link per course; providerNumber / programNumber are
 *                      the old columnA / columnB (columns A and B of every row of the report)
 *   vd_cm_settings     key / value; the API key, the API secret and the Google service account encrypted
 *   vd_cm_results      every result fetched from ClassMarker (GET /v1/links/recent_results.json),
 *                      one row per link_result_id; times are unix seconds as ClassMarker gives them
 *   vd_cm_states       what people typed as their state -> its 2-letter code, from the AI or the admin
 *                      (the fixed list in StateLookup is never stored), so the AI is asked once per spelling
 *   vd_cm_report_rows  the admin's changes to one row of one course's month: license, state, profession,
 *                      taken out (excluded), or a result without a license added with one typed in (added)
 *   vd_cm_reports      per course and month: rows in the last file, last download, last write to the Google Sheet
 *
 * Shared by everyone who may open Veterinary Dentistry (createdBy / updatedBy say who).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vd_cm_courses')) {
            Schema::create('vd_cm_courses', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 120);
                $table->unsignedBigInteger('testId');
                $table->unsignedBigInteger('linkId');
                $table->string('providerNumber', 40);
                $table->string('programNumber', 40);
                $table->string('spreadsheetId', 120)->nullable();
                $table->unsignedInteger('sortOrder')->default(0);
                $table->boolean('isOn')->default(true);
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['delete_status', 'sortOrder'], 'vd_cm_courses_list');
                $table->index(['testId', 'linkId'], 'vd_cm_courses_test_link');
            });
        }

        if (! Schema::hasTable('vd_cm_settings')) {
            Schema::create('vd_cm_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('settingKey', 80)->unique();
                $table->longText('settingValue')->nullable();
                $table->boolean('isSecret')->default(false);
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vd_cm_results')) {
            Schema::create('vd_cm_results', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('linkResultId')->unique();
                $table->unsignedBigInteger('testId');
                $table->unsignedBigInteger('linkId');
                $table->unsignedBigInteger('cmUserId')->nullable();
                $table->string('firstName', 191)->nullable();
                $table->string('lastName', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->decimal('percentage', 6, 2)->nullable();
                $table->decimal('pointsScored', 10, 2)->nullable();
                $table->decimal('pointsAvailable', 10, 2)->nullable();
                $table->decimal('percentagePassmark', 6, 2)->nullable();
                $table->boolean('passed')->nullable();
                $table->string('status', 30)->nullable();
                $table->string('duration', 30)->nullable();
                $table->unsignedBigInteger('timeStarted')->nullable();
                $table->unsignedBigInteger('timeFinished')->nullable();
                $table->string('extraInfo', 255)->nullable();
                $table->string('extraInfo2', 255)->nullable();
                $table->string('extraInfo3', 255)->nullable();
                $table->string('extraInfo4', 255)->nullable();
                $table->string('extraInfo5', 255)->nullable();
                $table->string('accessCode', 191)->nullable();
                $table->string('certificateSerial', 191)->nullable();
                $table->timestamp('fetchedAt')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['testId', 'linkId', 'timeFinished'], 'vd_cm_results_course_time');
                $table->index('timeFinished', 'vd_cm_results_time');
            });
        }

        if (! Schema::hasTable('vd_cm_states')) {
            Schema::create('vd_cm_states', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('writtenKey', 191)->unique();
                $table->string('written', 191);
                $table->string('code', 4)->nullable();
                $table->string('source', 10)->default('ai');
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vd_cm_report_rows')) {
            Schema::create('vd_cm_report_rows', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('courseId');
                $table->string('month', 7);
                $table->unsignedBigInteger('linkResultId');
                $table->string('license', 60)->nullable();
                $table->string('state', 4)->nullable();
                $table->string('profession', 4)->nullable();
                $table->boolean('excluded')->default(false);
                $table->boolean('added')->default(false);
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->unique(['courseId', 'month', 'linkResultId'], 'vd_cm_report_rows_one');
            });
        }

        if (! Schema::hasTable('vd_cm_reports')) {
            Schema::create('vd_cm_reports', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('courseId');
                $table->string('month', 7);
                $table->unsignedInteger('rowCount')->default(0);
                $table->timestamp('downloadedAt')->nullable();
                $table->unsignedBigInteger('downloadedBy')->nullable();
                $table->string('downloadFormat', 10)->nullable();
                $table->timestamp('sheetAt')->nullable();
                $table->unsignedBigInteger('sheetBy')->nullable();
                $table->string('sheetError', 500)->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->unique(['courseId', 'month'], 'vd_cm_reports_one');
            });
        }
    }

    public function down(): void
    {
        foreach (['vd_cm_reports', 'vd_cm_report_rows', 'vd_cm_states', 'vd_cm_results', 'vd_cm_settings', 'vd_cm_courses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

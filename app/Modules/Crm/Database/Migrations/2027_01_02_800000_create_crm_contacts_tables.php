<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM (2027-01-02): contacts, their companies (our businesses, config/outreach.php) and tags,
 * custom fields, a timeline, the Lead Finder leads each came from, saved views and settings.
 *
 * New table names only: the CRM removed on 2026-12-17 left crm_leads, crm_business_contacts,
 * crm_forms, crm_form_*, crm_lead_* and crm_business_contact_stores behind with their data,
 * and nothing reads them; none of them is touched here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_contacts')) {
            Schema::create('crm_contacts', function (Blueprint $table) {
                $table->id();
                // one contact per address (kept in lower case); a contact may have none (a phone only)
                $table->string('email', 191)->nullable()->unique();
                $table->string('firstName', 80)->nullable();
                $table->string('lastName', 80)->nullable();
                $table->string('businessName', 191)->nullable();
                $table->string('jobTitle', 120)->nullable();
                $table->string('phone', 60)->nullable();
                $table->string('website', 255)->nullable();
                $table->string('address', 255)->nullable();
                $table->string('town', 120)->nullable();
                $table->string('province', 120)->nullable();
                $table->string('country', 80)->nullable();
                $table->string('category', 120)->nullable();
                // the custom fields' values, by crm_fields.fieldKey
                $table->json('fields')->nullable();
                // leadfinder | manual | import
                $table->string('source', 20)->default('manual');
                // replied | clicked | opened | delivered | checked | unknown | bounced
                $table->string('emailStatus', 12)->default('unknown');
                $table->timestamp('emailStatusAt')->nullable();
                $table->timestamp('firstOpenedAt')->nullable();
                $table->timestamp('lastOpenedAt')->nullable();
                $table->timestamp('lastRepliedAt')->nullable();
                $table->timestamp('lastEmailedAt')->nullable();
                $table->timestamp('bouncedAt')->nullable();
                $table->unsignedInteger('opens')->default(0);
                $table->unsignedInteger('replies')->default(0);
                $table->unsignedInteger('emailsSent')->default(0);
                $table->boolean('doNotEmail')->default(false);
                $table->string('doNotEmailWhy', 255)->nullable();
                $table->timestamp('doNotEmailAt')->nullable();
                // the Lead Finder account it came from (its mailboxes and leads), and who added it
                $table->unsignedBigInteger('usersId')->nullable()->index();
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->timestamp('lastActivityAt')->nullable()->index();
                $table->enum('delete_status', ['active', 'deleted'])->default('active')->index();
                $table->timestamps();
                $table->index('emailStatus');
                $table->index('source');
            });
        }

        if (! Schema::hasTable('crm_contact_companies')) {
            Schema::create('crm_contact_companies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contactId');
                $table->string('businessKey', 40);
                // auto (Lead Finder) | manual | import | flow
                $table->string('source', 12)->default('manual');
                $table->timestamps();
                $table->unique(['contactId', 'businessKey']);
                $table->index('businessKey');
            });
        }

        if (! Schema::hasTable('crm_tags')) {
            Schema::create('crm_tags', function (Blueprint $table) {
                $table->id();
                $table->string('name', 60);
                $table->string('color', 9)->default('#556ee6');
                // a tag the CRM itself gives ("lead"); null for the admin's own
                $table->string('tagKey', 40)->nullable()->unique();
                $table->unsignedInteger('tagOrder')->default(0);
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('crm_contact_tags')) {
            Schema::create('crm_contact_tags', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contactId');
                $table->unsignedBigInteger('tagId');
                $table->string('source', 12)->default('manual');
                $table->timestamps();
                $table->unique(['contactId', 'tagId']);
                $table->index('tagId');
            });
        }

        if (! Schema::hasTable('crm_fields')) {
            Schema::create('crm_fields', function (Blueprint $table) {
                $table->id();
                // a-z and _ only: it is also the {token} in emails
                $table->string('fieldKey', 40)->unique();
                $table->string('label', 80);
                // text | textarea | number | date | select | checkbox | url
                $table->string('type', 12)->default('text');
                $table->json('options')->nullable();
                $table->string('help', 255)->nullable();
                $table->unsignedInteger('fieldOrder')->default(0);
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('crm_activities')) {
            Schema::create('crm_activities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contactId')->index();
                // created | status | tag | company | field | note | emailed | flow | donotemail | imported | merged
                $table->string('type', 24);
                $table->string('title', 255);
                $table->text('body')->nullable();
                $table->json('data')->nullable();
                // the same thing written once (e.g. "status:opened")
                $table->string('refKey', 80)->nullable();
                $table->unsignedBigInteger('usersId')->nullable();
                $table->timestamp('happenedAt')->nullable()->index();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['contactId', 'refKey']);
            });
        }

        if (! Schema::hasTable('crm_contact_leads')) {
            Schema::create('crm_contact_leads', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contactId')->index();
                $table->unsignedBigInteger('leadId')->unique();
                $table->unsignedBigInteger('usersId')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('crm_views')) {
            Schema::create('crm_views', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80);
                $table->json('filters')->nullable();
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('crm_settings')) {
            Schema::create('crm_settings', function (Blueprint $table) {
                $table->id();
                $table->string('settingKey', 60)->unique();
                $table->json('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['crm_settings', 'crm_views', 'crm_contact_leads', 'crm_activities', 'crm_fields', 'crm_contact_tags', 'crm_tags', 'crm_contact_companies', 'crm_contacts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

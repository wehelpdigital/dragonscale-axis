<?php

use App\Modules\Crm\Http\Controllers\CrmContactsController;
use App\Modules\Crm\Http\Controllers\CrmImportController;
use App\Modules\Crm\Http\Controllers\CrmSetupController;
use Illuminate\Support\Facades\Route;

/*
| CRM (2027-01-02). Loaded by CrmServiceProvider inside the 'web' group. One-part addresses;
| ids in the query on GET (?id=5) and in the body on POST. Its Email flows are the shared
| engine's pages at /crm-email-{company}-* (routes/mail-flows.php).
*/

Route::middleware('auth')->group(function () {
    Route::get('/crm', fn () => redirect()->route('crm.contacts'))->name('crm');

    // contacts
    Route::get('/crm-contacts', [CrmContactsController::class, 'index'])->name('crm.contacts');
    Route::get('/crm-contacts-data', [CrmContactsController::class, 'data'])->name('crm.contacts.data');
    Route::get('/crm-contact', [CrmContactsController::class, 'show'])->name('crm.contact');
    Route::post('/crm-contact-save', [CrmContactsController::class, 'save'])->name('crm.contact.save');
    Route::post('/crm-contact-delete', [CrmContactsController::class, 'destroy'])->name('crm.contact.delete');
    Route::post('/crm-contacts-bulk', [CrmContactsController::class, 'bulk'])->name('crm.contacts.bulk');
    Route::get('/crm-contact-timeline', [CrmContactsController::class, 'timeline'])->name('crm.contact.timeline');
    Route::post('/crm-contact-note', [CrmContactsController::class, 'note'])->name('crm.contact.note');
    Route::post('/crm-contact-note-delete', [CrmContactsController::class, 'noteDelete'])->name('crm.contact.note-delete');
    Route::get('/crm-contact-email-info', [CrmContactsController::class, 'emailInfo'])->name('crm.contact.email-info');
    Route::post('/crm-contact-email', [CrmContactsController::class, 'email'])->middleware('throttle:30,1')->name('crm.contact.email');
    Route::post('/crm-contact-refresh', [CrmContactsController::class, 'refresh'])->name('crm.contact.refresh');

    // flows: put people in, or one email to many (a one-off flow)
    Route::get('/crm-flows', [CrmContactsController::class, 'flows'])->name('crm.flows');
    Route::get('/crm-flow-options', [CrmContactsController::class, 'flowOptions'])->name('crm.flow-options');
    Route::post('/crm-flow-put', [CrmContactsController::class, 'flowPut'])->name('crm.flow-put');
    Route::post('/crm-contacts-email-many', [CrmContactsController::class, 'emailMany'])->middleware('throttle:10,1')->name('crm.contacts.email-many');

    // saved views of the list
    Route::post('/crm-view-save', [CrmContactsController::class, 'viewSave'])->name('crm.view.save');
    Route::post('/crm-view-delete', [CrmContactsController::class, 'viewDelete'])->name('crm.view.delete');

    // CSV in and out
    Route::get('/crm-export', [CrmImportController::class, 'export'])->name('crm.export');
    Route::post('/crm-import-preview', [CrmImportController::class, 'preview'])->middleware('throttle:20,1')->name('crm.import.preview');
    Route::post('/crm-import', [CrmImportController::class, 'import'])->middleware('throttle:10,1')->name('crm.import');

    // fields & tags
    Route::get('/crm-fields', [CrmSetupController::class, 'fields'])->name('crm.fields');
    Route::post('/crm-field-save', [CrmSetupController::class, 'fieldSave'])->name('crm.field.save');
    Route::post('/crm-field-delete', [CrmSetupController::class, 'fieldDelete'])->name('crm.field.delete');
    Route::post('/crm-field-move', [CrmSetupController::class, 'fieldMove'])->name('crm.field.move');
    Route::post('/crm-tag-save', [CrmSetupController::class, 'tagSave'])->name('crm.tag.save');
    Route::post('/crm-tag-delete', [CrmSetupController::class, 'tagDelete'])->name('crm.tag.delete');

    // settings
    Route::get('/crm-settings', [CrmSetupController::class, 'settings'])->name('crm.settings');
    Route::post('/crm-settings-save', [CrmSetupController::class, 'settingsSave'])->name('crm.settings.save');
    Route::post('/crm-collect-now', [CrmSetupController::class, 'collectNow'])->middleware('throttle:6,1')->name('crm.collect-now');
});

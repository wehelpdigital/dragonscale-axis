<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/**
 * A person in the CRM, one per address (Services/CrmContacts). Tagged by our companies
 * (crm_contact_companies, config/outreach.php businesses) and by tags (crm_contact_tags).
 * emailStatus says how sure we are the address is live: replied, clicked or opened (live),
 * delivered (emailed, no bounce), checked (the email check says it exists), unknown, bounced.
 * Shared by the team: usersId is the Lead Finder account it came from, createdBy who added it.
 */
class CrmContact extends BaseModel
{
    protected $table = 'crm_contacts';

    protected $fillable = [
        'email', 'firstName', 'lastName', 'businessName', 'jobTitle', 'phone', 'website', 'address', 'town', 'province', 'country',
        'category', 'fields', 'source', 'emailStatus', 'emailStatusAt', 'firstOpenedAt', 'lastOpenedAt', 'lastRepliedAt', 'lastEmailedAt',
        'bouncedAt', 'opens', 'replies', 'emailsSent', 'doNotEmail', 'doNotEmailWhy', 'doNotEmailAt', 'usersId', 'createdBy',
        'lastActivityAt', 'delete_status',
    ];

    protected $casts = [
        'fields' => 'array',
        'emailStatusAt' => 'datetime',
        'firstOpenedAt' => 'datetime',
        'lastOpenedAt' => 'datetime',
        'lastRepliedAt' => 'datetime',
        'lastEmailedAt' => 'datetime',
        'bouncedAt' => 'datetime',
        'doNotEmailAt' => 'datetime',
        'lastActivityAt' => 'datetime',
        'opens' => 'integer',
        'replies' => 'integer',
        'emailsSent' => 'integer',
        'doNotEmail' => 'boolean',
        'usersId' => 'integer',
        'createdBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public const SOURCE_LEAD_FINDER = 'leadfinder';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_IMPORT = 'import';

    public const SOURCES = [
        self::SOURCE_LEAD_FINDER => 'Lead Finder',
        self::SOURCE_MANUAL => 'Added by hand',
        self::SOURCE_IMPORT => 'Imported',
    ];

    /** Strongest first. The first three are "live". */
    public const STATUSES = [
        'replied' => 'Replied',
        'clicked' => 'Clicked',
        'opened' => 'Opened',
        'delivered' => 'Delivered',
        'checked' => 'Checked',
        'unknown' => 'Not known yet',
        'bounced' => 'Bounced',
    ];

    public const LIVE = ['replied', 'clicked', 'opened'];

    /** How strong each status is (bounced is apart: it says the address is dead). */
    public const RANK = ['unknown' => 0, 'checked' => 1, 'delivered' => 2, 'opened' => 3, 'clicked' => 4, 'replied' => 5, 'bounced' => -1];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function companies()
    {
        return $this->hasMany(CrmContactCompany::class, 'contactId');
    }

    public function tagLinks()
    {
        return $this->hasMany(CrmContactTag::class, 'contactId');
    }

    public function leadLinks()
    {
        return $this->hasMany(CrmContactLead::class, 'contactId');
    }

    public function name(): string
    {
        $name = trim(trim((string) $this->firstName) . ' ' . trim((string) $this->lastName));

        return $name !== '' ? $name : trim((string) $this->businessName);
    }

    /** The name to show: the person, else the business, else the address. */
    public function label(): string
    {
        $name = $this->name();

        return $name !== '' ? $name : (string) ($this->email ?: 'Contact #' . $this->id);
    }

    public function isLive(): bool
    {
        return in_array($this->emailStatus, self::LIVE, true);
    }

    public function businessKeys(): array
    {
        return $this->companies()->pluck('businessKey')->all();
    }

    public function tagIds(): array
    {
        return $this->tagLinks()->pluck('tagId')->map(fn ($id) => (int) $id)->all();
    }
}

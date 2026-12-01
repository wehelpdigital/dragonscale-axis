<?php

namespace App\Models;

/**
 * One of the admin's own 1st-degree LinkedIn connections, read from LinkedIn by
 * the extension (read_contacts pages through the whole list; check_connections
 * also adds the newest). LinkedIn > Engage comments on their posts when the
 * campaigns' people have nothing to comment on (linkedin_settings.engageContacts).
 */
class LinkedinContact extends BaseModel
{
    protected $table = 'linkedin_contacts';

    protected $fillable = [
        'usersId', 'profileId', 'publicId', 'firstName', 'lastName', 'headline', 'connectedAt',
        'postsCheckedAt', 'lastEngagedAt', 'lockedUntil', 'delete_status',
    ];

    protected $casts = [
        'connectedAt' => 'datetime',
        'postsCheckedAt' => 'datetime',
        'lastEngagedAt' => 'datetime',
        'lockedUntil' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeUnlocked($query)
    {
        return $query->where(fn ($q) => $q->whereNull('lockedUntil')->orWhere('lockedUntil', '<', LinkedinSetting::now()));
    }

    public function displayName(): string
    {
        $name = trim(trim((string) $this->firstName) . ' ' . trim((string) $this->lastName));

        return $name !== '' ? $name : 'LinkedIn member';
    }

    public function linkedinUrl(): string
    {
        return $this->publicId
            ? 'https://www.linkedin.com/in/' . rawurlencode($this->publicId) . '/'
            : 'https://www.linkedin.com/in/' . rawurlencode($this->profileId) . '/';
    }

    /**
     * Adds or refreshes connections as the extension read them; returns how
     * many were new. Skips the admin's own profile.
     *
     * @param  array<int, array>  $items  {profileId, publicId, firstName, lastName, headline, connectedAt}
     */
    public static function remember(LinkedinSetting $s, array $items): int
    {
        $new = 0;
        foreach ($items as $item) {
            $profileId = \App\Services\Linkedin\LinkedinResults::profileId($item['profileId'] ?? null);
            if ($profileId === null || $profileId === $s->meProfileId) {
                continue;
            }
            $fields = array_filter([
                'publicId' => \App\Services\Linkedin\LinkedinResults::str($item['publicId'] ?? null, 120),
                'firstName' => \App\Services\Linkedin\LinkedinResults::str($item['firstName'] ?? null, 100),
                'lastName' => \App\Services\Linkedin\LinkedinResults::str($item['lastName'] ?? null, 100),
                'headline' => \App\Services\Linkedin\LinkedinResults::str($item['headline'] ?? null, 500),
                'connectedAt' => \App\Services\Linkedin\LinkedinResults::time($item['connectedAt'] ?? null),
            ], fn ($v) => $v !== null);
            $contact = static::where('usersId', $s->usersId)->where('profileId', $profileId)->first();
            if ($contact) {
                $contact->update($fields + ['delete_status' => 'active']);
            } else {
                static::create(['usersId' => $s->usersId, 'profileId' => $profileId, 'delete_status' => 'active'] + $fields);
                $new++;
            }
        }

        return $new;
    }
}

<?php

namespace App\Models;

/** Facebook > Marketplace manager: something to sell, made here and listed on Marketplace by the Sharer extension. */
class FbmListing extends BaseModel
{
    protected $table = 'fbm_listings';

    public const STATUSES = [
        'draft' => 'Draft', 'queued' => 'Waiting for the extension', 'posting' => 'Being listed', 'listed' => 'Listed',
        'needs_you' => 'Needs you', 'failed' => 'Not listed', 'sold' => 'Sold', 'removed' => 'Taken down',
    ];

    public const CONDITIONS = [
        'new' => 'New', 'used_like_new' => 'Used - like new', 'used_good' => 'Used - good', 'used_fair' => 'Used - fair',
    ];

    /** Facebook's own Marketplace categories for items (the words its form shows). */
    public const CATEGORIES = [
        'Tools', 'Furniture', 'Household', 'Garden', 'Appliances', 'Video games', 'Books, movies & music', 'Bags & luggage',
        'Women\'s clothing & shoes', 'Men\'s clothing & shoes', 'Jewelry & accessories', 'Health & beauty', 'Pet supplies',
        'Baby & kids', 'Toys & games', 'Electronics & computers', 'Mobile phones', 'Bicycles', 'Arts & crafts',
        'Sports & outdoors', 'Auto parts', 'Musical instruments', 'Antiques & collectibles', 'Garage sale', 'Miscellaneous',
    ];

    protected $fillable = ['usersId', 'title', 'price', 'category', 'condition', 'description', 'location', 'photos', 'aiNotes', 'flowId',
        'status', 'listingUrl', 'fbListingId', 'queuedAt', 'stepAt', 'listedAt', 'soldAt', 'tries', 'lastError', 'delete_status',
        // brought in from Facebook (2026-12-23): FbMarketplace's import
        'importedAt', 'fbStatus', 'fbSeenAt', 'needsDetails', 'detailsTries', 'detailsStepAt', 'detailsAt', 'photoUrls',
        // 2026-12-24: not needed (hidden, never read again, no flow), its chats in the Inbox only once its flow shows them,
        // the inventory, Facebook kept in step with it, renewing, and a press on its card on Your listings (FbmUpkeep)
        'notNeeded', 'notNeededAt', 'inboxAfterFlow', 'stock', 'soldCount', 'fbSync', 'fbExpired', 'renewedAt', 'cardAction', 'cardStepAt', 'cardTries', 'cardError'];

    protected $casts = [
        'usersId' => 'integer',
        'price' => 'decimal:2',
        'photos' => 'array',
        'flowId' => 'integer',
        'tries' => 'integer',
        'queuedAt' => 'datetime',
        'stepAt' => 'datetime',
        'listedAt' => 'datetime',
        'soldAt' => 'datetime',
        'importedAt' => 'datetime',
        'fbSeenAt' => 'datetime',
        'needsDetails' => 'boolean',
        'detailsTries' => 'integer',
        'detailsStepAt' => 'datetime',
        'detailsAt' => 'datetime',
        'photoUrls' => 'array',
        'notNeeded' => 'boolean',
        'notNeededAt' => 'datetime',
        'inboxAfterFlow' => 'boolean',
        'stock' => 'integer',
        'soldCount' => 'integer',
        'fbSync' => 'boolean',
        'fbExpired' => 'boolean',
        'renewedAt' => 'datetime',
        'cardStepAt' => 'datetime',
        'cardTries' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** The listings the manager looks after (not set as not needed). */
    public function scopeNeeded($query)
    {
        return $query->where('notNeeded', false);
    }

    /** How many are left (null: not counted). */
    public function left(): ?int
    {
        return $this->stock === null ? null : max(0, (int) $this->stock - (int) $this->soldCount);
    }

    /** None left to sell: sold, or counted and all gone. */
    public function soldOut(): bool
    {
        return $this->status === 'sold' || ($this->stock !== null && $this->left() <= 0);
    }

    /** "₱1,500" (no centavos when there are none); "Free" at 0, as Facebook writes it. */
    public function priceText(): string
    {
        $p = (float) $this->price;
        if ($p <= 0) {
            return 'Free';
        }

        return '₱' . number_format($p, fmod($p, 1.0) == 0.0 ? 0 : 2);
    }
}

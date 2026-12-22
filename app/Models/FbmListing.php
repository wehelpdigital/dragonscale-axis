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
        'status', 'listingUrl', 'fbListingId', 'queuedAt', 'stepAt', 'listedAt', 'soldAt', 'tries', 'lastError', 'delete_status'];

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
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** "₱1,500" (no centavos when there are none). */
    public function priceText(): string
    {
        $p = (float) $this->price;

        return '₱' . number_format($p, fmod($p, 1.0) == 0.0 ? 0 : 2);
    }
}

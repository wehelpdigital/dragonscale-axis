<?php

namespace App\Models;

/**
 * A chunked upload in progress (App\Services\Studio\StudioUploads): on the
 * bucket an S3 multipart upload whose parts are listed here, on a local disk
 * a file the chunks are appended to. Each chunk names its index, so a chunk
 * sent twice (a retry after a lost answer) is recognised, not stored twice.
 */
class StudioUpload extends BaseModel
{
    protected $table = 'studio_uploads';

    protected $fillable = [
        'usersId', 'mediaId', 'uploadKey', 'driver', 'path', 's3UploadId', 'parts', 'chunkSize',
        'totalBytes', 'receivedBytes', 'nextPart', 'status', 'expiresAt', 'delete_status',
    ];

    protected $casts = [
        'mediaId' => 'integer',
        'parts' => 'array',
        'chunkSize' => 'integer',
        'totalBytes' => 'integer',
        'receivedBytes' => 'integer',
        'nextPart' => 'integer',
        'expiresAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function media()
    {
        return $this->belongsTo(StudioMedia::class, 'mediaId');
    }

    public function totalParts(): int
    {
        return max(1, (int) ceil($this->totalBytes / max(1, $this->chunkSize)));
    }
}

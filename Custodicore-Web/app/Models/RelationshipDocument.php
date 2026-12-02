<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// A file a visitor uploaded for one BJMP requirement of a visitor↔PDL
// relationship (marriage certificate, CENOMAR, ...). Stored on the private
// `local` disk; staff open it through RelationshipRequirementController::file.
//
// Files sent with the registration have no relationship yet
// (relationship_id NULL, visitor_id set). They are attached when staff link
// the PDL — see VisitorPdlRelationship::attachRegistrationDocuments().
//
// Files sent with a request to add another PDL (Phase 5B) also start
// without a relationship, but carry pdl_link_request_id. They belong to that
// request only and are never registration documents: always use
// registrationUploads() to find registration files.
class RelationshipDocument extends Model
{
    protected $table = 'relationship_documents';
    protected $primaryKey = 'document_id';
    public $timestamps = false; // only uploaded_at

    protected $fillable = [
        'relationship_id',
        'visitor_id',
        'pdl_link_request_id',
        'requirement_key',
        'file_path',
        'original_name',
        'status',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
        'uploaded_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
        'uploaded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // The file's SHA-256, for duplicates(). Taken here so every upload
        // path (app registration, re-uploads, PDL requests, walk-ins) gets it.
        static::saving(function (self $document) {
            if (! $document->file_path || ($document->file_hash && ! $document->isDirty('file_path'))) {
                return;
            }
            $document->file_hash = self::hashOf($document->file_path);
        });
    }

    /** SHA-256 of a file on the private disk, or null if it can't be read. */
    public static function hashOf(string $path): ?string
    {
        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('local');

            return $disk->exists($path) ? (hash_file('sha256', $disk->path($path)) ?: null) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Other uploads of the exact same file: by another visitor, or by this
     * visitor for a different requirement (e.g. one file sent as both
     * CENOMARs). A visitor re-sending the same file for the same requirement
     * is not counted. Byte-for-byte only: a re-photographed or re-saved copy
     * is a different file.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function duplicates(): \Illuminate\Support\Collection
    {
        if (! $this->file_hash) {
            return collect();
        }

        return static::where('file_hash', $this->file_hash)
            ->where('document_id', '!=', $this->document_id)
            ->where(fn ($q) => $q->where('visitor_id', '!=', $this->visitor_id)
                ->orWhere('requirement_key', '!=', $this->requirement_key))
            ->with('visitor:visitor_id,full_name')
            ->orderBy('document_id')
            ->get()
            ->unique(fn (self $d) => $d->visitor_id . '|' . $d->requirement_key)
            ->values();
    }

    public function relationship()
    {
        return $this->belongsTo(VisitorPdlRelationship::class, 'relationship_id', 'relationship_id');
    }

    public function visitor()
    {
        return $this->belongsTo(VisitorProfile::class, 'visitor_id', 'visitor_id');
    }

    /** The add-another-PDL request this file was sent with, if any. */
    public function pdlLinkRequest()
    {
        return $this->belongsTo(PdlLinkRequest::class, 'pdl_link_request_id', 'request_id');
    }

    /**
     * Files sent with the registration and not attached to a relationship
     * yet. A PDL-link request's files are excluded: they are not registration
     * documents and may only move to the relationship their request is linked to.
     */
    public function scopeRegistrationUploads($query)
    {
        return $query->whereNull('relationship_id')->whereNull('pdl_link_request_id');
    }

    public function label(): string
    {
        return \App\Services\RelationshipRequirements::DOCUMENTS[$this->requirement_key][0]
            ?? ucwords(str_replace('_', ' ', $this->requirement_key));
    }

    public function reviewedBy()
    {
        return $this->belongsTo(StaffProfile::class, 'reviewed_by', 'staff_id');
    }
}

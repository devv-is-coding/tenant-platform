<?php

namespace App\Actions\Catalog;

use App\Concerns\RecordsAuditEvents;
use App\Enums\AuditAction;
use App\Models\Media;
use Illuminate\Support\Facades\Storage;

class DeleteItemMediaAction
{
    use RecordsAuditEvents;

    /**
     * Delete a gallery file for good: the file on the agency's disk (on
     * ImageKit, from ImageKit too), then its row. No copy is kept, since the
     * agency can upload it again (user, 2026-12-12: "we do not need back ups
     * for photo since they can re-upload it"); the audit log keeps the record
     * of it.
     *
     * The file goes first, so a failure there leaves the row, and the removal
     * can be tried again rather than leave a file nothing points at.
     */
    public function handle(Media $media): void
    {
        Storage::disk($media->disk)->delete($media->path);

        $media->forceDelete();

        $this->recordAuditEvent(AuditAction::MediaDeleted, $media, __(':file removed from :item.', ['file' => $media->file_name, 'item' => $media->item?->name]));
    }
}

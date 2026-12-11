<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private document metadata only; Phase 1 exposes no upload, public URL, or download. */
final class Attachment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['disk', 'storage_key'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}

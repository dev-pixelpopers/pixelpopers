<?php

namespace App\Models;

use App\Models\Concerns\IsContent;
use Illuminate\Database\Eloquent\Model;

/**
 * A review or award badge in the website footer (Clutch, Trustpilot, Google
 * reviews, awards…): an image with an optional link. Without an image the
 * website shows the name as a small pill.
 */
class FooterBadge extends Model
{
    use IsContent;

    protected $fillable = [
        'name',
        'image',
        'url',
        'height',
        'new_tab',
        'is_published',
        'sort_order',
    ];

    protected $casts = [
        'height' => 'integer',
        'new_tab' => 'boolean',
        'is_published' => 'boolean',
        'sort_order' => 'integer',
    ];
}

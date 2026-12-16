<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database\Model;

/**
 * WZ-AZ-21 / WP-07: the single canonical tag entity (T-11, D-010).
 *
 * One row per canonical tag name. The name is the canonical identifier and
 * the URL segment; the lifecycle lives in `status`. The association between
 * tags and content stays content-derived (HashtagService::extractTags is the
 * one extractor) - this model owns identity and lifecycle, not membership.
 */
class Tag extends Model
{
    protected static string $table = 'tags';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';
}
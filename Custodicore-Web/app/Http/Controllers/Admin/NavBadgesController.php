<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminNavBadges;
use Illuminate\Http\JsonResponse;

/**
 * GET admin/nav-badges — the Admin sidebar badges, rendered, so the sidebar
 * can refresh them without a page reload (see layouts/admin).
 */
class NavBadgesController extends Controller
{
    /**
     * How it works: AdminNavBadges::all() returns one entry per sidebar
     * link (the badge data, or null when there is nothing to show). Each
     * badge is rendered to HTML with the nav-badge partial, so the
     * browser can drop the HTML straight into the sidebar. The result is
     * JSON like {"dashboard": "<a ...>3</a>", "pdls": null, ...}.
     */
    public function __invoke(AdminNavBadges $badges): JsonResponse
    {
        return response()->json(collect($badges->all())->map(
            fn ($badge) => $badge ? trim(view('admin.partials.nav-badge', ['badge' => $badge])->render()) : null
        ));
    }
}

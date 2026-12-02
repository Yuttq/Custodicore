<?php

namespace App\Http\Controllers;

use App\Models\Pdl;
use App\Models\VisitorPdlRelationship;
use App\Models\VisitorProfile;
use App\Services\RelationshipCheck;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The "Compare the documents with the records" panel for one visitor and the
 * PDL / relationship the officer has picked on the Account Review card.
 * Read only: returns the panel's HTML, nothing is saved.
 */
class RelationshipCompareController extends Controller
{
    public function __invoke(Request $request, VisitorProfile $visitor)
    {
        $input = $request->validate([
            'pdl_id' => ['nullable', 'integer'],
            'relationship_type' => ['nullable', Rule::in(VisitorPdlRelationship::RELATIONSHIP_TYPES)],
            'has_children_together' => ['nullable', 'boolean'],
        ]);

        $pdl = ! empty($input['pdl_id']) ? Pdl::find($input['pdl_id']) : null;
        $children = isset($input['has_children_together']) ? (bool) $input['has_children_together'] : null;

        return view('partials.relationship-compare', [
            'compare' => RelationshipCheck::for($visitor, $pdl, $input['relationship_type'] ?? null, $children),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ActivityEntry;
use App\Support\Access;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The audit log: who did what, on which website, from where, in plain words. Filters by
 * website, kind of action and text; newest first, 50 per page.
 */
final class AuditController
{
    public function index(Request $request): View
    {
        $website = (string) $request->query('website', '');
        $kind = (string) $request->query('kind', '');
        $q = trim((string) $request->query('q', ''));
        $entries = ActivityEntry::query()->visibleTo(Access::user())->with('user')->latest('id')
            ->when($website !== '', fn ($query) => $query->where('website', $website))
            ->when(isset(ActivityEntry::KINDS[$kind]), fn ($query) => $query->where('action', 'like', $kind.'.%'))
            ->when($q !== '', fn ($query) => $query->where('summary', 'like', '%'.addcslashes(mb_substr($q, 0, 100), '%_\\').'%'))
            ->paginate(50)->withQueryString();

        return view('jobs.audit', [
            'entries' => $entries, 'website' => $website, 'kind' => $kind, 'q' => $q,
            'websites' => Access::websites()->orderBy('slug')->pluck('slug')
                ->merge(ActivityEntry::query()->visibleTo(Access::user())->whereNotNull('website')->distinct()->pluck('website'))->unique()->sort()->values(),
        ]);
    }
}

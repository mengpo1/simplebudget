<?php

namespace App\Http\Controllers;

use App\Models\Account;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class HomeController
{
    /** An administrative action stays announced on this page for this many days; it cannot be dismissed. */
    private const ALERT_DAYS = 30;

    /**
     * Overview of the accounts the signed-in user may see, with their balance today, and the
     * recent administrative actions that concern this user (in-application alert, DF-023).
     */
    public function __invoke(Request $request): View
    {
        return view('home', [
            'accounts' => Account::query()->with('owner')->orderBy('name')->get(),
            'recentAdminActions' => $request->user()->adminActions()->where('created_at', '>=', now()->subDays(self::ALERT_DAYS))->get(),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AdminAction;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class HomeController
{
    /**
     * Overview of the accounts in service the signed-in user may see, with their balance today, and
     * the administrative actions to announce to this user (in-application alert, DF-023).
     */
    public function __invoke(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('home', [
            'accounts' => Account::query()->active()->with('owner')->orderBy('name')->get(),
            'recentAdminActions' => AdminAction::alertsFor($user),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AdminAction;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class HomeController
{
    /**
     * The home page: its figures and the accounts in service come from the dashboard component (App\Livewire\Dashboard);
     * here, the administrative actions to announce to the signed-in user (in-application alert, DF-023).
     */
    public function __invoke(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('home', [
            'recentAdminActions' => AdminAction::alertsFor($user),
        ]);
    }
}

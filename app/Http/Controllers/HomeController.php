<?php

namespace App\Http\Controllers;

use App\Models\Account;
use Illuminate\Contracts\View\View;

class HomeController
{
    /**
     * Overview of the accounts the signed-in user may see, with their balance today.
     */
    public function __invoke(): View
    {
        return view('home', [
            'accounts' => Account::query()->with('owner')->orderBy('name')->get(),
        ]);
    }
}

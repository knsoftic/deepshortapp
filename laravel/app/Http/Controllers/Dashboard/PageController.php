<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PageController extends Controller
{
    public function home(Request $request): View
    {
        return view('pages.home', [
            'subscription' => $request->user()->activeSubscription(),
            'categories' => config('deepshot.categories'),
        ]);
    }

    public function templates(): View
    {
        return view('pages.templates', [
            'categories' => config('deepshot.categories'),
        ]);
    }

    public function designs(): View
    {
        return view('pages.designs');
    }

    public function plans(Request $request): View
    {
        return view('pages.plans', [
            'plans' => config('deepshot.plans'),
            'subscription' => $request->user()->activeSubscription(),
        ]);
    }
}

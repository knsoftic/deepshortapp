<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Studio\TemplateController;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PageController extends Controller
{
    public function home(Request $request): View
    {
        return view('pages.home', [
            'subscription' => $request->user()->activeSubscription(),
            'categories' => Category::active()->get(),
            'templates' => TemplateController::liveMain()->with('category')->latest('updated_at')->limit(8)->get(),
            'recentDesigns' => $request->user()->designs()->latest()->limit(4)->get(),
        ]);
    }

    public function plans(Request $request): View
    {
        return view('pages.plans', [
            'plans' => config('deepshot.plans'),
            'subscription' => $request->user()->activeSubscription(),
        ]);
    }
}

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
        ] + \App\Services\Subscriptions::badges($request->user()));
    }

    public function plans(Request $request): View
    {
        return view('pages.plans', [
            'plans' => \App\Models\Plan::forSale()->withCount('templates')->get(),
            'freePlan' => \App\Models\Plan::where('is_free', true)->withCount('templates')->first(),
            'payments' => $request->user()->payments()->latest()->limit(5)->get(),
            'subscription' => $request->user()->activeSubscription(),
        ]);
    }
}

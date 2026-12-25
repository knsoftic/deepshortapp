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
            'categories' => Category::active()->withLiveCount()->get(),
            'templates' => TemplateController::liveMain()->with('category')->latest('updated_at')->limit(8)->get(),
            'recentDesigns' => $request->user()->designs()->latest()->limit(4)->get(),
        ] + \App\Services\Subscriptions::badges($request->user()));
    }

    public function plans(Request $request): View
    {
        $live = fn ($q) => $q->published();
        $list = fn ($q) => $q->published()->with('category:id,name')->orderBy('name')->select('templates.id', 'templates.name', 'templates.slug', 'templates.category_id', 'templates.width', 'templates.height', 'templates.updated_at');

        return view('pages.plans', [
            // Each plan lists its live templates, so people can see what they get before paying
            'plans' => \App\Models\Plan::forSale()->withCount(['templates' => $live])->with(['templates' => $list])->get(),
            'freePlan' => \App\Models\Plan::where('is_free', true)->withCount(['templates' => $live])->with(['templates' => $list])->first(),
            'payments' => $request->user()->payments()->latest()->limit(5)->get(),
            'subscription' => $request->user()->activeSubscription(),
        ]);
    }
}

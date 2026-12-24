<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Template;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Plans: price, length, features and the templates each one unlocks. */
class PlanController extends Controller
{
    public function index(): View
    {
        return view('admin.plans.index', [
            'plans' => Plan::ordered()->withCount(['templates', 'subscriptions as active_count' => fn ($q) => $q->where('status', 'active')->where('ends_at', '>', now())])->get(),
            'templateTotal' => Template::main()->count(),
        ]);
    }

    public function create(): View
    {
        return $this->form(new Plan(['days' => 30, 'is_active' => true, 'watermark' => false]));
    }

    public function edit(Plan $plan): View
    {
        return $this->form($plan);
    }

    public function store(Request $request): RedirectResponse
    {
        $plan = new Plan();
        $this->fill($request, $plan);

        return redirect()->route('admin.plans.edit', $plan)->with('status', "{$plan->name} plan created.");
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $this->fill($request, $plan);

        return back()->with('status', "{$plan->name} plan saved.");
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        abort_if($plan->is_free, 403);

        if ($plan->subscriptions()->exists() || $plan->payments()->exists()) {
            $plan->update(['is_active' => false]);

            return redirect()->route('admin.plans.index')->with('status', "{$plan->name} has buyers, so it was hidden instead of deleted.");
        }

        $plan->delete();

        return redirect()->route('admin.plans.index')->with('status', 'Plan deleted.');
    }

    private function form(Plan $plan): View
    {
        return view('admin.plans.edit', [
            'plan' => $plan,
            'categories' => Category::orderBy('sort')->get(),
            'templates' => Template::main()->with('category')->orderBy('category_id')->orderBy('name')->get(['id', 'name', 'slug', 'status', 'category_id', 'width', 'height', 'updated_at']),
            'selected' => $plan->exists ? $plan->templates()->pluck('templates.id')->all() : [],
        ]);
    }

    private function fill(Request $request, Plan $plan): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'price' => [$plan->is_free ? 'nullable' : 'required', 'integer', 'min:0', 'max:10000000'],
            'days' => [$plan->is_free ? 'nullable' : 'required', 'integer', 'min:1', 'max:3650'],
            'features' => ['nullable', 'string', 'max:2000'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:999'],
            'templates' => ['array'],
            'templates.*' => ['integer', Rule::exists('templates', 'id')->whereNull('parent_id')],
        ]);

        $plan->fill([
            'name' => $data['name'],
            'features' => trim(str_replace("\r\n", "\n", (string) ($data['features'] ?? ''))),
            'sort' => (int) ($data['sort'] ?? 0),
            'is_active' => $plan->is_free || $request->boolean('is_active'),
            'watermark' => $request->boolean('watermark'),
        ]);

        if (! $plan->is_free) {
            $plan->price = (int) $data['price'];
            $plan->days = (int) $data['days'];
        }

        if (! $plan->exists) {
            $base = Str::slug($data['name']) ?: 'plan';
            $slug = $base;
            for ($i = 2; Plan::where('slug', $slug)->exists(); $i++) {
                $slug = $base.'-'.$i;
            }
            $plan->slug = $slug;
        }

        $plan->save();
        $plan->templates()->sync($data['templates'] ?? []);
    }
}

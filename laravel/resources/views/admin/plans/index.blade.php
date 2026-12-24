@extends('layouts.app')

@section('title', 'Plans')

@section('content')
    <div class="page-head">
        <div>
            <h2>Plans</h2>
            <p>Set the price and length of each plan and choose which templates it unlocks. Templates in the Free plan are open to everyone.</p>
        </div>
        <a class="btn btn-primary btn-sm" href="{{ route('admin.plans.create') }}"><x-icon name="plus" :size="16" /> New plan</a>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Plan</th><th>Price</th><th>Length</th><th>Templates</th><th>Active buyers</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($plans as $plan)
                    <tr>
                        <td>
                            <strong>{{ $plan->name }}</strong>
                            @if ($plan->is_free)<span class="pill">Everyone</span>@endif
                            @unless ($plan->is_active)<span class="pill pill-danger">Hidden</span>@endunless
                            @if ($plan->watermark)<span class="pill pill-warning">Watermark</span>@endif
                        </td>
                        <td>{{ $plan->priceLabel() }}</td>
                        <td class="small">{{ $plan->lengthLabel() }}</td>
                        <td>{{ $plan->templates_count }} <small class="muted">/ {{ $templateTotal }}</small></td>
                        <td>{{ $plan->is_free ? '—' : $plan->active_count }}</td>
                        <td class="num"><a class="btn btn-soft btn-xs" href="{{ route('admin.plans.edit', $plan) }}">Edit</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="muted-note"><x-icon name="sparkle" :size="16" /> New templates are added to every paid plan automatically. Untick them in a plan to leave them out.</p>
@endsection

@if (session('status'))
    <div class="alert alert-success" role="status">
        <x-icon name="check" :size="18" /> <span>{{ session('status') }}</span>
    </div>
@endif

@if (session('warning'))
    <div class="alert alert-warning" role="alert">
        <x-icon name="alert" :size="18" /> <span>{{ session('warning') }}</span>
    </div>
@endif

@props([
    'status' => session('status'),
    'error' => session('error'),
])

@if ($status)
    <div role="status" class="mb-6 rounded-xl border border-income-100 bg-income-50 px-4 py-3 text-sm font-medium text-income-700">
        {{ $status }}
    </div>
@endif

@if ($error)
    <div role="alert" class="mb-6 rounded-xl border border-expense-100 bg-expense-50 px-4 py-3 text-sm font-medium text-expense-700">
        {{ $error }}
    </div>
@endif

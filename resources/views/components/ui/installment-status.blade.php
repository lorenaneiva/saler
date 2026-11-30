@props(['installment'])

<span {{ $attributes->class(['badge-group']) }}>
    @foreach ($installment->statuses() as $status)
        <x-ui.badge :tone="match ($status) {
            \App\Models\SaleInstallment::Paid => 'success',
            \App\Models\SaleInstallment::Overdue => 'danger',
            \App\Models\SaleInstallment::DueToday, \App\Models\SaleInstallment::PartiallyPaid => 'warning',
            default => 'neutral',
        }">{{ $status }}</x-ui.badge>
    @endforeach
</span>

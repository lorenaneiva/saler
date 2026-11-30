<x-ui.data-table id="customer-installments" title="Parcelas pendentes" label="Parcelas pendentes do cliente" :paginator="$installments" :unit="['parcela', 'parcelas']">
    <thead>
        <tr>
            <x-ui.sort-header :sort="$installmentsSort" column="venda">Compra</x-ui.sort-header>
            <th scope="col">Parcela</th>
            <x-ui.sort-header :sort="$installmentsSort" column="vencimento">Vencimento</x-ui.sort-header>
            <x-ui.sort-header :sort="$installmentsSort" column="valor" class="money">Valor</x-ui.sort-header>
            <th scope="col" class="money">Pago</th>
            <th scope="col" class="money">Saldo</th>
            <th scope="col">Situação</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($installments as $installment)
            <tr>
                <th scope="row">
                    <a data-row-link href="{{ route('sales.show', $installment->sale_id) }}#sale-installments">{{ $installment->sale_id }}</a>
                </th>
                <td>{{ $installment->label($installment->sale->installments_count) }}</td>
                <td>{{ $installment->due_on->format('d/m/Y') }}</td>
                <td class="money"><x-ui.money :value="$installment->amount" /></td>
                <td class="money"><x-ui.money :value="$installment->paidAmount()" /></td>
                <td class="money"><x-ui.money :value="$installment->outstandingAmount()" /></td>
                <td><x-ui.installment-status :installment="$installment" /></td>
            </tr>
        @empty
            <x-ui.empty :columns="7">Nenhuma parcela pendente.</x-ui.empty>
        @endforelse
    </tbody>
</x-ui.data-table>

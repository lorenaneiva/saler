@extends('layout')

@section('title', 'Detalhes da venda | Saler')

@section('content')
    @php
        $isCompleted = $sale->status === \App\Models\Sale::Completed;
        $paymentStatus = $sale->paymentStatus();
        $outstandingAmount = $sale->outstandingAmount();
        $hasOutstandingAmount = $outstandingAmount->isPositive();
        $hasDiscount = \Brick\Math\BigDecimal::of($sale->discount ?? 0)->isPositive();
        $canReceivePayment = $isCompleted && $hasOutstandingAmount;
        $visibleItems = $sale->items->count();
        $itemsMeta = request()->filled('q_itens')
            ? $visibleItems.' de '.$sale->items_count.' '.($sale->items_count === 1 ? 'item' : 'itens')
            : $sale->items_count.' '.($sale->items_count === 1 ? 'item' : 'itens');
        $paymentsMeta = request()->filled('q_pagamentos')
            ? $payments->total().' de '.$paymentsCount.' '.($paymentsCount === 1 ? 'pagamento' : 'pagamentos')
            : $paymentsCount.' '.($paymentsCount === 1 ? 'pagamento' : 'pagamentos');
        $installmentCount = $sale->installmentCount();
        $canPayInstallments = $isCompleted && $openInstallments->isNotEmpty();
    @endphp

    <div class="grid gap-4">
        <x-ui.page-header :title="'Venda #'.$sale->id" :back="route('sales.index')" back-label="Vendas" />

        <section id="sale-summary" class="panel sale-summary" aria-label="Resumo da venda" data-live-region>
            <div class="sale-summary-main">
                <dl class="sale-facts">
                    <div>
                        <dt>Cliente</dt>
                        <dd class="wrap-anywhere"><a class="text-link" href="{{ route('customers.show', $sale->customer_id) }}">{{ $sale->customer->name }}</a></dd>
                    </div>
                    <div>
                        <dt>Data da venda</dt>
                        <dd>{{ $sale->sold_on->format('d/m/Y') }}</dd>
                    </div>
                    @if ($installmentCount)
                        <div>
                            <dt>Condição</dt>
                            <dd>Parcelada em {{ $installmentCount }}x</dd>
                        </div>
                    @endif
                </dl>
                <dl class="sale-total">
                    <dt>Total da venda</dt>
                    <dd><x-ui.money :value="$sale->total" /></dd>
                </dl>
            </div>

            <dl class="sale-status">
                <div>
                    <dt>Situação operacional</dt>
                    <dd><x-ui.badge :tone="$isCompleted ? 'success' : 'neutral'">{{ $isCompleted ? 'Concluída' : 'Cancelada' }}</x-ui.badge></dd>
                </div>
                <div>
                    <dt>Situação financeira</dt>
                    <dd><x-ui.payment-status :status="$paymentStatus" /></dd>
                </div>
                <div>
                    <dt>Valor pago</dt>
                    <dd class="tabular-nums"><x-ui.money :value="$sale->paidAmount()" /></dd>
                </div>
                <div @class(['sale-outstanding' => $hasOutstandingAmount])>
                    <dt>Saldo em aberto</dt>
                    <dd class="tabular-nums"><x-ui.money :value="$outstandingAmount" /></dd>
                </div>
            </dl>

            @if ($sale->notes)
                <p class="sale-notes">{{ $sale->notes }}</p>
            @endif
        </section>

        <x-ui.data-table id="sale-items" title="Produtos da venda" :meta="$itemsMeta">
            <x-slot:filters>
                <x-ui.list-search label="Buscar produto da venda" placeholder="Nome ou código de barras" name="q_itens" :keep="['q_pagamentos', 'page']" />
            </x-slot:filters>
            <thead>
                <tr>
                    <x-ui.sort-header :sort="$itemsSort" column="produto" class="w-2/5">Produto</x-ui.sort-header>
                    <x-ui.sort-header :sort="$itemsSort" column="quantidade">Quantidade</x-ui.sort-header>
                    <x-ui.sort-header :sort="$itemsSort" column="preco" class="money">Preço unitário</x-ui.sort-header>
                    <x-ui.sort-header :sort="$itemsSort" column="subtotal" class="money">Subtotal</x-ui.sort-header>
                </tr>
            </thead>
            <tbody>
                @forelse ($sale->items as $item)
                    <tr>
                        <th scope="row" class="min-w-36 wrap-anywhere font-semibold">
                            <a data-row-link href="{{ route('products.show', $item->product_id) }}">{{ $item->product->name }}</a>
                        </th>
                        <td>{{ $item->quantity }}</td>
                        @foreach ([$item->unit_price, $item->subtotal] as $amount)
                            <td class="money"><x-ui.money :value="$amount" /></td>
                        @endforeach
                    </tr>
                @empty
                    <x-ui.empty :columns="4">{{ request()->filled('q_itens') ? 'Nenhum produto desta venda corresponde à busca.' : 'Nenhum item registrado nesta venda.' }}</x-ui.empty>
                @endforelse
            </tbody>
            <tfoot class="table-totals">
                <tr>
                    <th scope="row" colspan="3">Subtotal</th>
                    <td class="money"><x-ui.money :value="$sale->subtotal" /></td>
                </tr>
                <tr>
                    <th scope="row" colspan="3">Desconto</th>
                    <td class="money">{{ $hasDiscount ? '− ' : '' }}<x-ui.money :value="$sale->discount" /></td>
                </tr>
                <tr class="table-grand-total">
                    <th scope="row" colspan="3">Total da venda</th>
                    <td class="money"><x-ui.money :value="$sale->total" /></td>
                </tr>
            </tfoot>
        </x-ui.data-table>

        @if ($installmentCount)
            <x-ui.data-table id="sale-installments" title="Parcelas" :meta="$installmentCount.' parcelas'">
                <thead>
                    <tr>
                        <th scope="col">Parcela</th>
                        <th scope="col">Vencimento</th>
                        <th scope="col" class="money">Valor original</th>
                        <th scope="col" class="money">Valor pago</th>
                        <th scope="col" class="money">Saldo pendente</th>
                        <th scope="col">Situação</th>
                        <th scope="col" class="text-right">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sale->installments as $installment)
                        <tr>
                            <th scope="row">{{ $installment->label($installmentCount) }}</th>
                            <td>{{ $installment->due_on->format('d/m/Y') }}</td>
                            <td class="money"><x-ui.money :value="$installment->amount" /></td>
                            <td class="money"><x-ui.money :value="$installment->paidAmount()" /></td>
                            <td class="money"><x-ui.money :value="$installment->outstandingAmount()" /></td>
                            <td><x-ui.installment-status :installment="$installment" /></td>
                            <td>
                                <div class="row-actions">
                                    @if ($isCompleted && ! $installment->isPaid())
                                        <button type="button" class="button-secondary button-small" data-dialog-open="installment-payment" data-installment-id="{{ $installment->id }}"
                                            aria-label="Registrar pagamento da parcela {{ $installment->label($installmentCount) }}">Pagar</button>
                                    @else
                                        <x-ui.blank />
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.data-table>
        @endif

        <x-ui.data-table id="sale-payments" title="Pagamentos desta venda" :meta="$paymentsMeta" :paginator="$payments">
            <x-slot:filters>
                <x-ui.list-search label="Buscar pagamento" placeholder="Número, forma ou observação" name="q_pagamentos" :keep="['q_itens']" :disabled="$paymentsCount === 0" />
            </x-slot:filters>
            <x-slot:actions>
                <span id="sale-payment-action" class="contents" data-live-region>
                    <button type="button" class="button-primary" data-dialog-open="sale-payment" @disabled(! $canReceivePayment)
                        @unless ($canReceivePayment) title="{{ $isCompleted ? 'Esta venda já está quitada.' : 'Vendas canceladas não recebem pagamentos.' }}" @endunless>Registrar pagamento</button>
                </span>
            </x-slot:actions>
            <thead>
                <tr>
                    <x-ui.sort-header :sort="$paymentsSort" column="numero">Pagamento</x-ui.sort-header>
                    <x-ui.sort-header :sort="$paymentsSort" column="data">Data</x-ui.sort-header>
                    <x-ui.sort-header :sort="$paymentsSort" column="forma">Forma de pagamento</x-ui.sort-header>
                    @if ($installmentCount)
                        <th scope="col">Destino</th>
                    @endif
                    <x-ui.sort-header :sort="$paymentsSort" column="valor" class="money">Valor abatido nesta venda</x-ui.sort-header>
                </tr>
            </thead>
            <tbody>
                @forelse ($payments as $payment)
                    <tr>
                        <th scope="row">{{ $payment->id }}</th>
                        <td>{{ $payment->paid_on->format('d/m/Y') }}</td>
                        <td>{{ \App\Models\Payment::Methods[$payment->method] }}</td>
                        @if ($installmentCount)
                            <td>{{ $payment->allocations->map(fn ($allocation) => $allocation->installment ? 'Parcela '.$allocation->installment->label($installmentCount) : 'Entrada')->implode(', ') }}</td>
                        @endif
                        <td class="money"><x-ui.money :value="$payment->sale_amount" /></td>
                    </tr>
                @empty
                    @if ($paymentsCount === 0)
                        <x-ui.empty :columns="$installmentCount ? 5 : 4" title="Nenhum pagamento vinculado a esta venda.">
                            {{ $hasOutstandingAmount ? 'Use “Registrar pagamento” para receber o saldo em aberto desta venda.' : 'Não há valores a receber nesta venda.' }}
                        </x-ui.empty>
                    @else
                        <x-ui.empty :columns="$installmentCount ? 5 : 4">Nenhum pagamento corresponde à busca.</x-ui.empty>
                    @endif
                @endforelse
            </tbody>
        </x-ui.data-table>
    </div>

    <x-ui.dialog id="sale-payment" title="Registrar pagamento" :auto-open="$errors->any() && ! old('sale_installment_id')" drawer inline-fallback>
        <div id="sale-payment-form" class="contents" data-live-region>
            @include('customers.payment-form', [
                'action' => route('sales.payments.store', $sale),
                'outstandingTotal' => (string) $outstandingAmount,
                'balanceLabel' => 'Saldo em aberto desta venda',
                'allocationHint' => 'O pagamento será destinado exclusivamente à venda #'.$sale->id.'.',
                'distributionPreviewUrl' => $installmentCount && $canReceivePayment ? route('sales.payments.preview', $sale) : null,
                'distributionHint' => 'O pagamento fica nesta venda: primeiro as parcelas vencidas e as que vencem hoje, da mais antiga para a mais recente. Parcelas futuras só são antecipadas com a sua confirmação.',
                'liveSubmit' => true,
                'settledMessage' => $isCompleted ? 'Esta venda está quitada.' : 'Vendas canceladas não recebem pagamentos.',
            ])
        </div>
    </x-ui.dialog>

    @if ($installmentCount)
        <x-ui.dialog id="installment-payment" title="Pagar parcela" :auto-open="$errors->any() && old('sale_installment_id')" drawer inline-fallback>
            <div id="installment-payment-form" class="contents" data-live-region>
                @include('customers.payment-form', [
                    'action' => route('sales.payments.store', $sale),
                    'outstandingTotal' => (string) ($canPayInstallments ? $outstandingAmount : '0.00'),
                    'balanceLabel' => 'Saldo em aberto desta venda',
                    'installmentOptions' => $openInstallments,
                    'allocationHint' => 'O pagamento será destinado exclusivamente à parcela escolhida.',
                    'liveSubmit' => true,
                    'settledMessage' => $isCompleted ? 'Todas as parcelas estão pagas.' : 'Vendas canceladas não recebem pagamentos.',
                ])
            </div>
        </x-ui.dialog>
    @endif
@endsection

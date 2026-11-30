@extends('layout')

@section('title', 'Detalhes do cliente | Saler')

@section('content')
    @php($editForm = 'customer-'.$customer->id)
    <div data-inline-editor class="grid gap-4">
        <x-ui.page-header :title="$customer->name" :back="route('customers.index')" back-label="Clientes">
            <x-slot:actions>
                <x-ui.inline-actions :id="$editForm" :action="route('customers.update', $customer)" label="Editar cliente" text="Editar cliente" />
                @if ($outstandingTotal !== '0.00')
                    <button type="button" class="button-primary" data-dialog-open="customer-payment">Registrar pagamento</button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>

        <section class="grid gap-2" aria-labelledby="customer-data-title">
            <h2 id="customer-data-title" class="text-base font-semibold">Dados cadastrais</h2>
            <dl class="panel grid gap-4 p-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    'name' => ['Nome', 'text', 255, 'name', true],
                    'phone' => ['Telefone', 'tel', 30, 'tel', true],
                    'cpf' => ['CPF (opcional)', 'text', 14, 'off', false],
                    'email' => ['E-mail (opcional)', 'email', 255, 'email', false],
                    'postal_code' => ['CEP (opcional)', 'text', 9, 'postal-code', false],
                ] as $field => [$label, $type, $maxLength, $autocomplete, $required])
                    <div class="min-w-0">
                        <dt data-inline-display class="text-xs font-medium text-slate-600">{{ $label }}</dt>
                        <dd class="wrap-anywhere text-sm">
                            <x-ui.inline-field :form="$editForm" :name="$field" :label="$label" :value="$customer->{$field}"
                                :type="$type" :maxlength="$maxLength" :autocomplete="$autocomplete" :required="$required">
                                @if ($field === 'name')
                                    {{ $customer->name }}
                                @else
                                    <x-ui.contact :value="$customer->{$field}" :kind="$field" />
                                @endif
                            </x-ui.inline-field>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>
    </div>

    <dl class="metrics" aria-label="Resumo financeiro">
        <div class="metric">
            <dt>Total comprado</dt>
            <dd><x-ui.money :value="$purchasedTotal" /></dd>
        </div>
        <div class="metric">
            <dt>Total pago</dt>
            <dd><x-ui.money :value="$paidTotal" /></dd>
        </div>
        <div class="metric metric-emphasis">
            <dt>Saldo em aberto</dt>
            <dd><x-ui.money :value="$outstandingTotal" /></dd>
        </div>
        <div class="metric">
            <dt>Vendas em aberto</dt>
            <dd>{{ $openSalesCount }}</dd>
        </div>
    </dl>

    @if ($hasInstallments && $outstandingTotal !== '0.00')
        <section class="grid gap-2" aria-labelledby="customer-receivables-title">
            <h2 id="customer-receivables-title" class="text-base font-semibold">Situação das contas</h2>
            <dl class="metrics sm:grid-cols-5">
                <div @class(['metric', 'metric-danger' => $receivables['overdue']->isPositive()])>
                    <dt>Vencido</dt>
                    <dd><x-ui.money :value="$receivables['overdue']" /></dd>
                </div>
                <div @class(['metric', 'metric-warning' => $receivables['due_today']->isPositive()])>
                    <dt>Vence hoje</dt>
                    <dd><x-ui.money :value="$receivables['due_today']" /></dd>
                </div>
                <div class="metric">
                    <dt>Compras não parceladas</dt>
                    <dd><x-ui.money :value="$receivables['open_sales']" /></dd>
                </div>
                <div class="metric">
                    <dt>Parcelas a vencer</dt>
                    <dd><x-ui.money :value="$receivables['upcoming']" /></dd>
                </div>
                <div class="metric col-span-2 sm:col-span-1">
                    <dt>Próximo vencimento</dt>
                    @if ($receivables['next_due_on'])
                        <dd>{{ $receivables['next_due_on']->format('d/m/Y') }} · <x-ui.money :value="$receivables['next_due_amount']" /></dd>
                    @else
                        <dd><x-ui.blank /></dd>
                    @endif
                </div>
            </dl>
        </section>
    @endif

    <nav class="section-tabs" aria-label="Seções do cliente">
        @foreach (array_filter(['compras' => 'Compras', 'aberto' => 'Contas em aberto', 'parcelas' => $hasInstallments ? 'Parcelas' : null, 'pagamentos' => 'Pagamentos', 'cadastro' => 'Cadastro']) as $key => $label)
            <a href="{{ $key === 'compras' ? route('customers.show', $customer) : route('customers.show', [$customer, 'secao' => $key]) }}"
                @if ($section === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($section === 'compras' || $section === 'aberto')
        @include('customers.purchase-history', ['sales' => $sales, 'section' => $section])
    @elseif ($section === 'parcelas')
        @include('customers.installments', ['installments' => $installments])
    @elseif ($section === 'pagamentos')
        @include('customers.payment-history', ['payments' => $payments])
    @endif

    @if ($outstandingTotal !== '0.00' || $errors->any())
        <x-ui.dialog id="customer-payment" title="Registrar pagamento" :auto-open="$errors->any()" drawer inline-fallback>
            @include('customers.payment-form', [
                'action' => route('customers.payments.store', $customer),
                'distributionPreviewUrl' => route('customers.payments.preview', $customer),
                'obligations' => $obligations,
                'distributionHint' => $hasInstallments
                    ? 'Automática: primeiro as parcelas vencidas e as que vencem hoje (vencimento mais antigo primeiro), depois as compras não parceladas com menor saldo. Parcelas futuras só são antecipadas com a sua confirmação.'
                    : 'O pagamento será distribuído automaticamente, priorizando a quitação das compras com menor saldo em aberto.',
            ])
        </x-ui.dialog>
    @endif
@endsection

@extends('layout')

@section('title', 'Nova venda | Saler')

@section('content')
    @php
        $previousItems = old('items');
        $rows = is_array($previousItems) && $previousItems !== [] ? array_slice(array_values($previousItems), 0, 50) : [[]];
        $date = old('sold_on', now()->toDateString());
        $discount = old('discount');
        $notes = old('notes');
        $isInstallmentPlan = (bool) old('installment_plan');
        $downPayment = old('down_payment');
        $installmentCount = old('installment_count', 2);
        $firstDueOn = old('first_due_on', now()->addMonthNoOverflow()->toDateString());
    @endphp

    <x-ui.page-header title="Nova venda" description="Selecione o cliente e os produtos que serão vendidos." :back="route('sales.index')" back-label="Vendas" />
    <div class="grid gap-4" data-line-editor>

        <form method="POST" action="{{ route('sales.store') }}" class="panel form-panel">
            @csrf
            <input type="hidden" name="submission_token" value="{{ old('submission_token', $submissionToken) }}">
            <x-ui.errors />

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <label for="sale-customer" class="font-medium">Cliente <x-required-mark /></label>
                    <select id="sale-customer" name="customer_id" class="field" required data-autocomplete-url="{{ route('autocomplete.options', 'customers') }}">
                        <option value="">Selecione</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}" @selected(old('customer_id') == $customer->id)>{{ $customer->name }}</option>
                        @endforeach
                    </select>
                    @if ($customers->isEmpty())
                        <a href="{{ route('customers.create') }}" class="w-fit text-sm text-brand underline">Cadastrar cliente</a>
                    @endif
                </div>
                <label class="grid content-start gap-2 font-medium">
                    <span>Data da venda <x-required-mark /></span>
                    <input name="sold_on" class="field" type="date" required value="{{ is_string($date) ? $date : '' }}">
                </label>
            </div>

            <fieldset class="grid gap-3">
                <legend class="mb-3 text-lg font-semibold">Itens da venda</legend>
                @if ($products->isEmpty())
                    <p class="text-sm text-slate-600">Nenhum produto ativo com saldo disponível.</p>
                    <a href="{{ route('products.index') }}" class="w-fit text-sm text-brand underline">Consultar estoque</a>
                @endif
                <div data-line-items class="grid gap-3">
                    @foreach ($rows as $index => $item)
                        @include('sales.item-fields', ['index' => $index, 'item' => is_array($item) ? $item : []])
                    @endforeach
                </div>
                <button type="button" data-line-add class="button-secondary disabled:opacity-50">Adicionar produto</button>
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <label class="grid content-start gap-2 font-medium">
                    <span>Desconto total (R$, opcional)</span>
                    <input name="discount" type="number" class="field" min="0" step="0.01" value="{{ is_scalar($discount) ? $discount : '' }}">
                </label>
                <label class="grid gap-2 font-medium">
                    <span>Observação (opcional)</span>
                    <textarea name="notes" class="field" maxlength="2000" rows="2">{{ is_string($notes) ? $notes : '' }}</textarea>
                </label>
            </div>

            <fieldset class="grid gap-4" data-installment-plan>
                <legend class="mb-3 text-lg font-semibold">Financeiro</legend>
                <div class="grid gap-2">
                    <span id="installment-plan-label" class="font-medium">Parcelar?</span>
                    <div class="payment-mode" role="radiogroup" aria-labelledby="installment-plan-label">
                        @foreach (['0' => 'Não', '1' => 'Sim'] as $value => $label)
                            <label>
                                <input type="radio" name="installment_plan" value="{{ $value }}" data-installment-toggle @checked($isInstallmentPlan === ((string) $value === '1'))>
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="text-xs text-slate-600">Use para vendas no crediário, pagas diretamente à loja. Parcelamento no cartão de crédito é recebido pela operadora: registre-o como pagamento integral em Cartão de crédito, sem parcelar aqui.</p>
                </div>

                <div class="grid gap-4" data-installment-fields @unless ($isInstallmentPlan) hidden @endunless>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="grid content-start gap-2 font-medium">
                            <span>Valor de entrada (R$, opcional)</span>
                            <input name="down_payment" type="number" class="field" min="0" step="0.01" value="{{ is_scalar($downPayment) ? $downPayment : '' }}"
                                @error('down_payment') aria-invalid="true" @enderror @unless ($isInstallmentPlan) disabled @endunless>
                        </label>
                        <label class="grid content-start gap-2 font-medium">
                            <span>Forma de pagamento da entrada</span>
                            <select name="down_payment_method" class="field" @error('down_payment_method') aria-invalid="true" @enderror @unless ($isInstallmentPlan) disabled @endunless>
                                <option value="">Sem entrada</option>
                                @foreach (\App\Models\Payment::Methods as $value => $label)
                                    <option value="{{ $value }}" @selected(old('down_payment_method') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="grid content-start gap-2 font-medium">
                            <span>Quantidade de parcelas <x-required-mark /></span>
                            <input name="installment_count" type="number" class="field" min="2" max="{{ \App\Models\SaleInstallment::MaxCount }}" step="1" required
                                value="{{ is_scalar($installmentCount) ? $installmentCount : '' }}" @error('installment_count') aria-invalid="true" @enderror @unless ($isInstallmentPlan) disabled @endunless>
                        </label>
                        <label class="grid content-start gap-2 font-medium">
                            <span>Vencimento da 1ª parcela <x-required-mark /></span>
                            <input name="first_due_on" type="date" class="field" required value="{{ is_string($firstDueOn) ? $firstDueOn : '' }}"
                                @error('first_due_on') aria-invalid="true" @enderror @unless ($isInstallmentPlan) disabled @endunless>
                        </label>
                    </div>
                    <p class="text-xs text-slate-600">Parcelas mensais, sem juros, calculadas sobre o total com desconto menos a entrada.</p>
                    <section class="payment-distribution" aria-labelledby="installment-preview-title">
                        <h3 id="installment-preview-title" class="text-sm font-semibold">Prévia das parcelas</h3>
                        <div class="payment-distribution-content" data-installment-preview="{{ route('sales.installments.preview') }}" aria-live="polite">
                            <p class="payment-distribution-message">Preencha os dados do parcelamento para ver as parcelas.</p>
                        </div>
                    </section>
                </div>
            </fieldset>

            <div class="page-actions">
                <button class="button-primary">Registrar venda</button>
                <a href="{{ route('sales.index') }}" class="button-secondary">Voltar</a>
            </div>
        </form>

        <template data-line-template>
            @include('sales.item-fields', ['index' => 0, 'item' => []])
        </template>
    </div>
@endsection

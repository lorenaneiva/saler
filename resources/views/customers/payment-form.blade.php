<x-ui.errors />

<dl class="metric metric-emphasis">
    <dt>{{ $balanceLabel ?? 'Saldo disponível para abater' }}</dt>
    <dd><x-ui.money :value="$outstandingTotal" /></dd>
</dl>

@if ($outstandingTotal !== '0.00')
    @php
        $amount = old('amount');
        $paidOn = old('paid_on', now()->toDateString());
        $notes = old('notes');
        $isManual = isset($obligations) && old('distribution_mode') === \App\Actions\PlanPaymentDistribution::Manual;
        $oldAllocations = old('allocations');
    @endphp
    <form method="POST" action="{{ $action }}" class="grid gap-4" data-payment-form @if ($liveSubmit ?? false) data-live-submit @endif>
        @csrf
        <input type="hidden" name="submission_token" value="{{ $paymentToken }}">
        @isset($installmentOptions)
            <label class="grid gap-1.5 text-sm font-medium">
                <span>Parcela <x-required-mark /></span>
                <select name="sale_installment_id" class="field" required data-installment-select @error('sale_installment_id') aria-invalid="true" @enderror>
                    @foreach ($installmentOptions as $installment)
                        <option value="{{ $installment->id }}" @selected((string) old('sale_installment_id') === (string) $installment->id)>
                            Parcela {{ $installment->label($installmentCount) }} · vence {{ $installment->due_on->format('d/m/Y') }} · saldo <x-ui.money :value="$installment->outstandingAmount()" />
                        </option>
                    @endforeach
                </select>
            </label>
        @endisset
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="grid gap-1.5 text-sm font-medium">
                <span>Valor recebido (R$) <x-required-mark /></span>
                <input name="amount" type="number" min="0.01" max="{{ $outstandingTotal }}" step="0.01" class="field" required autofocus
                    value="{{ is_scalar($amount) ? $amount : '' }}" @error('amount') aria-invalid="true" @enderror>
            </label>
            <label class="grid gap-1.5 text-sm font-medium">
                <span>Data do pagamento <x-required-mark /></span>
                <input name="paid_on" type="date" max="{{ now()->toDateString() }}" class="field" required
                    value="{{ is_string($paidOn) ? $paidOn : '' }}" @error('paid_on') aria-invalid="true" @enderror>
            </label>
        </div>
        <label class="grid gap-1.5 text-sm font-medium">
            <span>Forma de pagamento <x-required-mark /></span>
            <select name="method" class="field" required @error('method') aria-invalid="true" @enderror>
                <option value="">Selecione</option>
                @foreach (\App\Models\Payment::Methods as $value => $label)
                    <option value="{{ $value }}" @selected(old('method') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1.5 text-sm font-medium">
            <span>Observação (opcional)</span>
            <textarea name="notes" maxlength="2000" rows="2" class="field">{{ is_string($notes) ? $notes : '' }}</textarea>
        </label>
        @isset($distributionPreviewUrl)
            <section class="payment-distribution" aria-labelledby="payment-distribution-title">
                <div class="grid gap-2">
                    <h3 id="payment-distribution-title" class="text-sm font-semibold">Distribuição do pagamento</h3>
                    @isset($obligations)
                        <fieldset class="payment-mode">
                            <legend class="sr-only">Forma de distribuição</legend>
                            @foreach ([\App\Actions\PlanPaymentDistribution::Automatic => 'Automática', \App\Actions\PlanPaymentDistribution::Manual => 'Manual'] as $mode => $label)
                                <label>
                                    <input type="radio" name="distribution_mode" value="{{ $mode }}" data-distribution-mode @checked($isManual === ($mode === \App\Actions\PlanPaymentDistribution::Manual))>
                                    <span>{{ $label }}</span>
                                </label>
                            @endforeach
                        </fieldset>
                    @endisset
                    <p class="text-xs text-slate-600" data-mode-hint="automatic" @if ($isManual) hidden @endif>{{ $distributionHint }}</p>
                    @isset($obligations)
                        <p class="text-xs text-slate-600" data-mode-hint="manual" @unless ($isManual) hidden @endunless>Informe quanto do pagamento vai para cada conta, inclusive parcelas futuras. A soma deve ser igual ao valor recebido.</p>
                    @endisset
                </div>
                @isset($obligations)
                    <div class="payment-distribution-table" data-manual-allocations @unless ($isManual) hidden @endunless role="region" aria-label="Contas em aberto para distribuição manual" tabindex="0">
                        <table class="data-table data-table-compact">
                            <thead>
                                <tr>
                                    <th scope="col">Conta</th>
                                    <th scope="col" class="money">Saldo</th>
                                    <th scope="col" class="money">Valor a aplicar</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($obligations as $obligation)
                                    @php($value = is_array($oldAllocations) ? ($oldAllocations[$obligation['key']] ?? '') : '')
                                    <tr>
                                        <th scope="row">
                                            <a class="cell-link" href="{{ route('sales.show', $obligation['sale']) }}" target="_blank" rel="noopener" title="Abrir a venda em outra aba">#{{ $obligation['sale']->id }}</a>
                                            @if ($obligation['installment'])
                                                <span class="block text-xs font-normal">Parcela {{ $obligation['installment']->label() }} · vence {{ $obligation['due_on']->format('d/m/Y') }}</span>
                                            @else
                                                <span class="block text-xs font-normal">Não parcelada</span>
                                            @endif
                                        </th>
                                        <td class="money"><x-ui.money :value="$obligation['balance']" /></td>
                                        <td class="money">
                                            <input name="allocations[{{ $obligation['key'] }}]" type="number" min="0" max="{{ $obligation['balance'] }}" step="0.01" inputmode="decimal"
                                                class="field text-right" value="{{ is_scalar($value) ? $value : '' }}" @unless ($isManual) disabled @endunless
                                                aria-label="Valor a aplicar na venda #{{ $obligation['sale']->id }}{{ $obligation['installment'] ? ', parcela '.$obligation['installment']->label() : '' }}">
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
                <div class="payment-distribution-content" data-payment-distribution="{{ $distributionPreviewUrl }}" aria-live="polite">
                    @include('customers.payment-distribution', ['distribution' => null])
                </div>
            </section>
        @else
            <div class="grid gap-1 text-sm">
                @unless (isset($installmentOptions))
                    <output class="font-semibold" data-payment-preview="{{ $outstandingTotal }}" aria-live="polite"></output>
                @endunless
                <p class="text-slate-600">{{ $allocationHint }}</p>
            </div>
        @endisset
        <div class="page-actions">
            <button class="button-primary">Registrar pagamento</button>
            <button type="button" class="button-secondary" data-dialog-close>Cancelar</button>
        </div>
    </form>
@else
    <p class="text-sm text-slate-600">{{ $settledMessage ?? 'O cliente está sem saldo em aberto.' }}</p>
@endif

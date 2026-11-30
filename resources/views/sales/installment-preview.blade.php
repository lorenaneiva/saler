@if ($error !== null)
    <p class="payment-distribution-message" @if ($plan === null && $error !== 'Adicione os produtos da venda para calcular as parcelas.') role="alert" @endif>{{ $error }}</p>
@elseif ($plan === null)
    <p class="payment-distribution-message">Preencha os dados do parcelamento para ver as parcelas.</p>
@else
    <dl class="payment-distribution-summary sm:grid-cols-4">
        <div><dt>Total da venda</dt><dd><x-ui.money :value="$total" /></dd></div>
        <div><dt>Entrada</dt><dd><x-ui.money :value="$plan['down_payment']" /></dd></div>
        <div><dt>Saldo restante</dt><dd><x-ui.money :value="$plan['balance']" /></dd></div>
        <div><dt>Valor da parcela</dt><dd>{{ count($plan['installments']) }}x <x-ui.money :value="$plan['installments'][0]['amount']" /></dd></div>
    </dl>
    <div class="payment-distribution-table" tabindex="0" role="region" aria-label="Prévia das parcelas">
        <table class="data-table data-table-compact">
            <thead>
                <tr>
                    <th scope="col">Parcela</th>
                    <th scope="col">Vencimento</th>
                    <th scope="col" class="money">Valor</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($plan['installments'] as $installment)
                    <tr>
                        <th scope="row">{{ $installment['number'] }}/{{ count($plan['installments']) }}</th>
                        <td>{{ $installment['due_on']->format('d/m/Y') }}</td>
                        <td class="money"><x-ui.money :value="$installment['amount']" /></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @php($last = end($plan['installments']))
    @unless ($last['amount']->isEqualTo($plan['installments'][0]['amount']))
        <p class="text-xs text-slate-600">A diferença de centavos da divisão fica na última parcela.</p>
    @endunless
@endif

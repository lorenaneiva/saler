@php $scopeLabel ??= 'do cliente'; @endphp
@if ($distribution === null)
    <p class="payment-distribution-message">Informe o valor recebido para ver como o pagamento será distribuído.</p>
@elseif ($distribution['amount']->isGreaterThan($distribution['outstanding']))
    <p class="payment-distribution-message text-red-800" role="alert">
        O valor informado supera o saldo em aberto {{ $scopeLabel }} (<x-ui.money :value="$distribution['outstanding']" />).
    </p>
@else
    @php
        $lines = $distribution['lines'];
        $isValid = $distribution['errors'] === [] && $distribution['unallocated']->isZero();
        $showsAnticipation = $distribution['mode'] === \App\Actions\PlanPaymentDistribution::Automatic
            && ($distribution['needs_anticipation'] || $distribution['anticipated']->isPositive());
        $settledCount = collect($lines)->filter(fn (array $line): bool => $line['remaining']->isZero())->count();
        $partialCount = count($lines) - $settledCount;
        $currentAmount = $distribution['amount']->minus($distribution['unallocated'])->minus($distribution['anticipated']);
        $groupBadges = [
            \App\Actions\PlanPaymentDistribution::Overdue => ['danger', 'Vencida'],
            \App\Actions\PlanPaymentDistribution::DueToday => ['warning', 'Vence hoje'],
            \App\Actions\PlanPaymentDistribution::Upcoming => ['neutral', 'Antecipação'],
        ];
    @endphp

    @if ($isValid)
        <input type="hidden" name="distribution_signature" value="{{ $distribution['signature'] }}">
    @endif

    @if ($distribution['errors'] !== [])
        <ul class="payment-distribution-message grid gap-1 text-red-800" role="alert">
            @foreach ($distribution['errors'] as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    @if ($showsAnticipation)
        <div class="payment-anticipation" role="group" aria-labelledby="payment-anticipation-title">
            <p id="payment-anticipation-title" class="text-sm">
                <strong><x-ui.money :value="$currentAmount" /></strong> vai para as contas vencidas e atuais.
                @if ($distribution['needs_anticipation'])
                    Os <strong><x-ui.money :value="$distribution['unallocated']" /></strong> restantes só podem antecipar parcelas futuras.
                @else
                    <strong><x-ui.money :value="$distribution['anticipated']" /></strong> antecipará parcelas futuras, começando pelos vencimentos mais próximos.
                @endif
            </p>
            <label class="flex items-start gap-2 text-sm font-medium">
                <input type="checkbox" name="anticipate" value="1" class="mt-0.5" @checked($distribution['anticipate'])>
                <span>Antecipar parcelas futuras com o valor excedente</span>
            </label>
            @if ($distribution['needs_anticipation'])
                <p class="text-xs text-slate-600">Sem a antecipação, ajuste o valor recebido para até <x-ui.money :value="$distribution['current_due']" />.</p>
            @endif
        </div>
    @endif

    @if ($lines !== [])
        <div class="payment-distribution-table" tabindex="0" role="region" aria-label="Contas contempladas pelo pagamento">
            <table class="data-table data-table-compact">
                <thead>
                    <tr>
                        <th scope="col">Conta</th>
                        <th scope="col" class="money">Saldo anterior</th>
                        <th scope="col" class="money">Valor aplicado</th>
                        <th scope="col" class="money">Saldo após</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $line)
                        @php($isSettled = $line['remaining']->isZero())
                        <tr @class(['is-settled' => $isSettled])>
                            <th scope="row">
                                <a class="cell-link" href="{{ route('sales.show', $line['sale']) }}" target="_blank" rel="noopener" title="Abrir a venda em outra aba">#{{ $line['sale']->id }}</a>
                                @if ($line['installment'])
                                    <span class="block text-xs font-normal">Parcela {{ $line['installment']->label() }} · vence {{ $line['due_on']->format('d/m/Y') }}</span>
                                @endif
                                <span class="badge-group mt-0.5">
                                    @isset($groupBadges[$line['group']])
                                        <x-ui.badge :tone="$groupBadges[$line['group']][0]">{{ $groupBadges[$line['group']][1] }}</x-ui.badge>
                                    @endisset
                                    <x-ui.badge :tone="$isSettled ? 'success' : 'warning'">{{ $isSettled ? ($line['installment'] ? 'Paga' : 'Quitada') : 'Parcial' }}</x-ui.badge>
                                </span>
                            </th>
                            <td class="money"><x-ui.money :value="$line['balance']" /></td>
                            <td class="money font-semibold"><x-ui.money :value="$line['applied']" /></td>
                            <td class="money"><x-ui.money :value="$line['remaining']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($isValid)
        <dl class="payment-distribution-summary">
            <div><dt>Total do pagamento</dt><dd><x-ui.money :value="$distribution['amount']" /></dd></div>
            <div><dt>Contas que serão quitadas</dt><dd>{{ $settledCount }}</dd></div>
            <div><dt>Contas com pagamento parcial</dt><dd>{{ $partialCount }}</dd></div>
            <div><dt>Saldo {{ $scopeLabel }} após o pagamento</dt><dd><x-ui.money :value="$distribution['outstanding']->minus($distribution['amount'])" /></dd></div>
        </dl>
    @endif
@endif

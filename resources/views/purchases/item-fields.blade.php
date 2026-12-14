@php
    $newProduct = $item['new_product'] ?? [];
    $newProduct = is_array($newProduct) ? $newProduct : [];
    $creatingProduct = array_key_exists('new_product', $item) || $products->isEmpty();
@endphp

<div data-item-row class="grid gap-3 border border-slate-200 p-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr_1fr_auto] lg:items-end">
    <div class="flex flex-wrap items-end gap-2">
        <label class="grid min-w-0 flex-1 gap-2 text-sm font-medium">
            <span>Produto <x-required-mark /></span>
            <select @if (! $creatingProduct) name="items[{{ $index }}][product_id]" @endif data-product-select class="field" required data-autocomplete-url="{{ route('autocomplete.options', 'purchase-products') }}">
                <option value="">Selecione</option>
                @foreach ($products as $product)
                    <option value="{{ $product->id }}" @selected(! $creatingProduct && ($item['product_id'] ?? null) == $product->id)
                        data-sale-price="{{ $product->sale_price }}" data-last-unit-cost="{{ $product->last_unit_cost }}">{{ $product->name }}</option>
                @endforeach
                <option value="new" data-autocomplete-pinned @selected($creatingProduct)>Cadastrar novo produto</option>
            </select>
        </label>
        <button type="button" data-create-product class="button-secondary" @if ($creatingProduct) hidden @endif>
            Novo produto
        </button>
    </div>
    @foreach ([
        'quantity' => ['Quantidade', '1', '1000000', '1', true],
        'unit_cost' => ['Custo unitário (R$)', '0', '999999.99', '0.01', true],
        'discount' => ['Desconto (R$)', '0', '999999999999.99', '0.01', false],
    ] as $field => [$label, $min, $max, $step, $required])
        @php($value = $item[$field] ?? null)
        <label class="grid gap-2 text-sm font-medium">
            <span>{{ $label }} @if ($required)<x-required-mark />@endif</span>
            <input name="items[{{ $index }}][{{ $field }}]" data-item-field="{{ $field }}" type="number" class="field"
                min="{{ $min }}" max="{{ $max }}" step="{{ $step }}" value="{{ is_scalar($value) ? $value : '' }}" @required($required)>
        </label>
    @endforeach
    @php($salePrice = $item['sale_price'] ?? null)
    <label data-existing-product-field class="grid gap-2 text-sm font-medium" @if ($creatingProduct) hidden @endif>
        <span>Preço de venda (R$) <x-required-mark /></span>
        <input name="items[{{ $index }}][sale_price]" data-item-field="sale_price" type="number" class="field"
            min="0" max="9999999999.99" step="0.01" value="{{ is_scalar($salePrice) ? $salePrice : '' }}" required @disabled($creatingProduct)>
    </label>
    <button type="button" data-remove-item class="button-secondary disabled:opacity-50">Remover</button>
    <fieldset data-new-product-fields @if (! $creatingProduct) hidden disabled @endif
        class="border border-slate-200 bg-slate-50 p-3 sm:col-span-2 lg:col-span-full">
        <legend class="px-1 text-sm font-semibold">Novo produto</legend>
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach ([
                'name' => ['Nome', 'text', 255, true],
                'barcode' => ['Código de barras (opcional)', 'text', 64, false],
                'sale_price' => ['Preço de venda (R$)', 'number', null, true],
            ] as $field => [$label, $type, $maxLength, $required])
                @php($value = $newProduct[$field] ?? null)
                <label class="grid gap-2 text-sm font-medium">
                    <span>{{ $label }} @if ($required)<x-required-mark />@endif</span>
                    <input name="items[{{ $index }}][new_product][{{ $field }}]" data-new-product-field="{{ $field }}"
                        type="{{ $type }}" class="field" value="{{ is_scalar($value) ? $value : '' }}" @required($required)
                        @if ($field === 'barcode') data-barcode-input autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="Digite ou use o leitor" @endif
                        @if ($maxLength) maxlength="{{ $maxLength }}" @endif
                        @if ($field === 'sale_price') min="0" max="9999999999.99" step="0.01" @endif>
                </label>
            @endforeach
            <label class="grid gap-2 text-sm font-medium">
                <span>Categoria <x-required-mark /></span>
                <select name="items[{{ $index }}][new_product][category_id]" data-new-product-field="category_id" class="field" required>
                    <option value="">Selecione</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected(($newProduct['category_id'] ?? null) == $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </label>
            @if ($categories->isEmpty())
                <a href="{{ route('categories.index') }}" class="w-fit text-sm text-brand underline sm:col-span-2">Cadastrar categoria</a>
            @endif
        </div>
        <x-ui.commercial-summary class="mt-3" empty-cost-text="Informe quantidade e custo" />
        <p class="mt-2 text-xs text-slate-600">Custo calculado com a quantidade, o custo unitário e o desconto deste item. O fornecedor é o da compra.</p>
    </fieldset>
</div>

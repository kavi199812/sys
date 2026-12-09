@php
    $existing_tiers = old('discount_tiers');
    if ($existing_tiers === null) {
        $sourceProduct = !empty($product) ? $product : (!empty($duplicate_product) ? $duplicate_product : null);
        $existing_tiers = ($sourceProduct && $sourceProduct->relationLoaded('discount_tiers'))
            ? $sourceProduct->discount_tiers->map(function ($t) {
                return [
                    'min_qty' => rtrim(rtrim(number_format((float) $t->min_qty, 4, '.', ''), '0'), '.'),
                    'max_qty' => $t->max_qty !== null ? rtrim(rtrim(number_format((float) $t->max_qty, 4, '.', ''), '0'), '.') : '',
                    'discount_percentage' => rtrim(rtrim(number_format((float) $t->discount_percentage, 4, '.', ''), '0'), '.'),
                    'effective_from' => $t->effective_from ? $t->effective_from->format('Y-m-d') : date('Y-m-01'),
                    'effective_to' => $t->effective_to ? $t->effective_to->format('Y-m-d') : '',
                ];
            })->toArray()
            : [];
    }
    $default_effective_from = date('Y-m-01');
@endphp

@component('components.widget', ['class' => 'box-primary', 'title' => __('lang_v1.monthly_volume_discount_tiers')])
<div class="row">
    <div class="col-sm-12">
        <p class="help-block" style="margin-top: 0;">
            <i class="fa fa-info-circle text-info"></i> @lang('lang_v1.max_qty_open_ended_help')
        </p>
        <div class="table-responsive">
            <table class="table table-condensed table-bordered" id="item_discount_tiers_table">
                <thead>
                    <tr class="bg-gray">
                        <th>@lang('lang_v1.min_qty') *</th>
                        <th>@lang('lang_v1.max_qty') <small class="text-muted">(Blank = &infin;)</small></th>
                        <th>@lang('lang_v1.discount_percentage') *</th>
                        <th>@lang('lang_v1.effective_from') *</th>
                        <th>@lang('lang_v1.effective_to') <small class="text-muted">(Optional)</small></th>
                        <th style="width: 50px;" class="text-center">
                            <button type="button" class="btn btn-xs btn-primary" id="add_discount_tier_row" title="@lang('lang_v1.add_discount_tier')">
                                <i class="fa fa-plus"></i> @lang('lang_v1.add_discount_tier')
                            </button>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($existing_tiers as $idx => $tier)
                        <tr class="discount_tier_row">
                            <td>
                                <input type="number" step="0.0001" min="0.0001" name="discount_tiers[{{ $idx }}][min_qty]" value="{{ $tier['min_qty'] ?? '' }}" class="form-control input-sm" placeholder="e.g. 1" required>
                            </td>
                            <td>
                                <input type="number" step="0.0001" min="0.0001" name="discount_tiers[{{ $idx }}][max_qty]" value="{{ $tier['max_qty'] ?? '' }}" class="form-control input-sm" placeholder="∞ if blank">
                            </td>
                            <td>
                                <input type="number" step="0.01" min="0" max="100" name="discount_tiers[{{ $idx }}][discount_percentage]" value="{{ $tier['discount_percentage'] ?? '' }}" class="form-control input-sm" placeholder="e.g. 10" required>
                            </td>
                            <td>
                                <input type="date" name="discount_tiers[{{ $idx }}][effective_from]" value="{{ $tier['effective_from'] ?? $default_effective_from }}" class="form-control input-sm" required>
                            </td>
                            <td>
                                <input type="date" name="discount_tiers[{{ $idx }}][effective_to]" value="{{ $tier['effective_to'] ?? '' }}" class="form-control input-sm">
                            </td>
                            <td class="text-center">
                                <button type="button" class="btn btn-xs btn-danger remove_discount_tier_row" title="Remove">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endcomponent

<script type="text/javascript">
(function() {
    var defaultEffFrom = @json($default_effective_from);
    var tierIndex = {{ count($existing_tiers) }};

    function bindTierHandlers() {
        var $ = window.jQuery;
        if (!$ || window.__discountTierFormBound) return;
        window.__discountTierFormBound = true;

        $(document).on('click', '#add_discount_tier_row', function() {
            var idx = tierIndex++;
            var rowHtml = '<tr class="discount_tier_row">' +
                '<td><input type="number" step="0.0001" min="0.0001" name="discount_tiers[' + idx + '][min_qty]" class="form-control input-sm" placeholder="e.g. 1" required></td>' +
                '<td><input type="number" step="0.0001" min="0.0001" name="discount_tiers[' + idx + '][max_qty]" class="form-control input-sm" placeholder="∞ if blank"></td>' +
                '<td><input type="number" step="0.01" min="0" max="100" name="discount_tiers[' + idx + '][discount_percentage]" class="form-control input-sm" placeholder="e.g. 10" required></td>' +
                '<td><input type="date" name="discount_tiers[' + idx + '][effective_from]" value="' + defaultEffFrom + '" class="form-control input-sm" required></td>' +
                '<td><input type="date" name="discount_tiers[' + idx + '][effective_to]" class="form-control input-sm"></td>' +
                '<td class="text-center"><button type="button" class="btn btn-xs btn-danger remove_discount_tier_row" title="Remove"><i class="fa fa-trash"></i></button></td>' +
                '</tr>';
            $('#item_discount_tiers_table tbody').append(rowHtml);
        });

        $(document).on('click', '.remove_discount_tier_row', function() {
            $(this).closest('tr').remove();
        });
    }

    if (typeof window.jQuery !== 'undefined') {
        bindTierHandlers();
    } else {
        document.addEventListener('DOMContentLoaded', bindTierHandlers);
    }
})();
</script>

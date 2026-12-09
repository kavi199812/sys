@php
    $hide_tax = '';
    if( session()->get('business.enable_inline_tax') == 0){
        $hide_tax = 'hide';
    }
    $currency_precision = session('business.currency_precision', 2);
    $quantity_precision = session('business.quantity_precision', 2);
@endphp
<div class="table-responsive">
    <table class="table table-condensed table-bordered table-th-green text-center table-striped" 
    id="purchase_entry_table">
        <thead>
              <tr>
                <th>#</th>
                <th>@lang( 'product.product_name' )</th>
                <th>@if(empty($is_purchase_order)) @lang( 'purchase.purchase_quantity' ) @else @lang( 'lang_v1.order_quantity' ) @endif</th>
                <th>@lang( 'lang_v1.unit_cost_before_discount' )</th>
                <th>@lang( 'lang_v1.discount_percent' )</th>
                <th>@lang( 'purchase.unit_cost_before_tax' )</th>
                <th class="{{$hide_tax}}">@lang( 'purchase.subtotal_before_tax' )</th>
                <th class="{{$hide_tax}}">@lang( 'purchase.product_tax' )</th>
                <th class="{{$hide_tax}}">@lang( 'purchase.net_cost' )</th>
                <th>@lang( 'purchase.line_total' )</th>
                <th class="@if(!session('business.enable_editing_product_from_purchase') || !empty($is_purchase_order)) hide @endif">
                    @lang( 'lang_v1.profit_margin' )
                </th>
                @if(empty($is_purchase_order))
                    <th>@lang( 'purchase.unit_selling_price') <small>(@lang('product.inc_of_tax'))</small></th>
                    @if(session('business.enable_lot_number'))
                        <th>
                            @lang('lang_v1.lot_number')
                        </th>
                    @endif
                    @if(session('business.enable_product_expiry'))
                        <th>@lang('product.mfg_date') / @lang('product.exp_date')</th>
                    @endif
                @endif
                <th>
                    <i class="fa fa-trash" aria-hidden="true"></i>
                </th>
              </tr>
        </thead>
        <tbody>
    <?php $row_count = 0; ?>
    @foreach($purchase->purchase_lines as $purchase_line)
        <tr @if(!empty($purchase_line->purchase_order_line) && !empty($common_settings['enable_purchase_order'])) data-purchase_order_id="{{$purchase_line->purchase_order_line->transaction_id}}" @endif  @if(!empty($purchase_line->purchase_requisition_line) && !empty($common_settings['enable_purchase_requisition'])) data-purchase_requisition_id="{{$purchase_line->purchase_requisition_line->transaction_id}}" @endif>
            <td><span class="sr_number"></span></td>
            <td>
                {{ $purchase_line->product->name }} ({{$purchase_line->variations->sub_sku}})
                @if( $purchase_line->product->type == 'variable') 
                    <br/>(<b>{{ $purchase_line->variations->product_variation->name}}</b> : {{ $purchase_line->variations->name}})
                @endif
                @if(empty($is_purchase_order))
                    @if($purchase_line->product->enable_serial_number == 1)
                        @php
                            $existing_serials = $purchase_line->serial_numbers->pluck('serial_number')->all();
                            $serials_count = count($existing_serials);
                            $qty_int = (int) round($purchase_line->quantity);
                            $serial_btn_class = ($qty_int > 0 && $serials_count === $qty_int) ? 'btn-success' : 'btn-warning';
                        @endphp
                        <div style="margin-top: 5px;">
                            <input type="hidden" class="serial_numbers_input" name="purchases[{{$loop->index}}][serial_numbers]" value="{{ implode("\n", $existing_serials) }}">
                            <button type="button" class="btn btn-xs {{ $serial_btn_class }} open_serial_entry_modal" data-product-name="{{ $purchase_line->product->name }} ({{ $purchase_line->variations->sub_sku }})">
                                <i class="fa fa-barcode"></i> Serials (<span class="serial_count_text">{{ $serials_count }} / {{ $qty_int }}</span>)
                            </button>
                        </div>
                    @endif
                    @php
                        $is_free_checked = !empty($purchase_line->is_free);
                        $default_ref_cost = $purchase_line->variations->dpp_inc_tax > 0 ? $purchase_line->variations->dpp_inc_tax : $purchase_line->variations->default_purchase_price;
                        $ref_cost_val = $purchase_line->reference_unit_cost !== null ? ($purchase_line->reference_unit_cost / $purchase->exchange_rate) : $default_ref_cost;
                    @endphp
                    <div style="margin-top: 5px; text-align: left;">
                        <label class="checkbox-inline" style="font-size: 12px; font-weight: 600;">
                            <input type="checkbox" class="is_free_item_checkbox" name="purchases[{{$loop->index}}][is_free]" value="1" @if($is_free_checked) checked @endif>
                            @lang('lang_v1.free_item')
                        </label>
                        <div class="free_ref_cost_wrapper @if(!$is_free_checked) hide @endif" style="margin-top: 4px;">
                            <small class="text-muted">@lang('lang_v1.reference_unit_cost'):</small>
                            <input type="text"
                                name="purchases[{{$loop->index}}][reference_unit_cost]"
                                value="{{ number_format($ref_cost_val, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator) }}"
                                data-default-ref="{{ $default_ref_cost }}"
                                class="form-control input-sm input_number free_reference_unit_cost"
                                style="width: 110px;">
                        </div>
                        <div class="allocated_cost_preview @if(!$purchase->cost_allocation_applied) hide @endif" style="margin-top: 3px;">
                            <span class="label label-info">@lang('lang_v1.effective_unit_cost'): <span class="eff_unit_cost_val">{{ $purchase_line->allocated_unit_cost !== null ? number_format($purchase_line->allocated_unit_cost / $purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator) : '0.00' }}</span></span>
                        </div>
                    </div>
                @endif
            </td>

            <td>
                @if(!empty($purchase_line->purchase_order_line_id) && !empty($common_settings['enable_purchase_order']))
                    {!! Form::hidden('purchases[' . $loop->index . '][purchase_order_line_id]', $purchase_line->purchase_order_line_id ); !!}
                @endif

                @if(!empty($purchase_line->purchase_requisition_line_id) && !empty($common_settings['enable_purchase_requisition']))
                    {!! Form::hidden('purchases[' . $loop->index . '][purchase_requisition_line_id]', $purchase_line->purchase_requisition_line_id ); !!}
                @endif

                {!! Form::hidden('purchases[' . $loop->index . '][product_id]', $purchase_line->product_id ); !!}
                {!! Form::hidden('purchases[' . $loop->index . '][variation_id]', $purchase_line->variation_id ); !!}
                {!! Form::hidden('purchases[' . $loop->index . '][purchase_line_id]',
                $purchase_line->id); !!}

                @php
                    $check_decimal = 'false';
                    if($purchase_line->product->unit->allow_decimal == 0){
                        $check_decimal = 'true';
                    }
                    $max_quantity = 0;

                    if(!empty($purchase_line->purchase_order_line_id) && !empty($common_settings['enable_purchase_order'])){
                        $max_quantity = $purchase_line->purchase_order_line->quantity - $purchase_line->purchase_order_line->po_quantity_purchased + $purchase_line->quantity;
                    }
                @endphp

                <input type="text" 
                name="purchases[{{$loop->index}}][quantity]" 
                value="{{@format_quantity($purchase_line->quantity)}}"
                class="form-control input-sm purchase_quantity input_number mousetrap"
                required
                data-rule-abs_digit={{$check_decimal}}
                data-msg-abs_digit="{{__('lang_v1.decimal_value_not_allowed')}}"
                @if(!empty($max_quantity))
                    data-rule-max-value="{{$max_quantity}}"
                    data-msg-max-value="{{__('lang_v1.max_quantity_quantity_allowed', ['quantity' => $max_quantity])}}" 
                @endif
                >

                <input type="hidden" class="base_unit_cost" value="{{$purchase_line->variations->default_purchase_price}}">
                @if(!empty($purchase_line->sub_units_options))
                    <br>
                    <select name="purchases[{{$loop->index}}][sub_unit_id]" class="form-control input-sm sub_unit">
                        @foreach($purchase_line->sub_units_options as $sub_units_key => $sub_units_value)
                            <option value="{{$sub_units_key}}" 
                                data-multiplier="{{$sub_units_value['multiplier']}}"
                                @if($sub_units_key == $purchase_line->sub_unit_id) selected @endif>
                                {{$sub_units_value['name']}}
                            </option>
                        @endforeach
                    </select>
                @else
                    {{ $purchase_line->product->unit->short_name }}
                @endif

                <input type="hidden" name="purchases[{{$loop->index}}][product_unit_id]" value="{{$purchase_line->product->unit->id}}">

                <input type="hidden" class="base_unit_selling_price" value="{{$purchase_line->variations->sell_price_inc_tax}}">

                @if(!empty($purchase_line->product->second_unit))
                    <br><br>
                    <span style="white-space: nowrap;">
                    @lang('lang_v1.quantity_in_second_unit', ['unit' => $purchase_line->product->second_unit->short_name])*:</span><br>
                    <input type="text" 
                    name="purchases[{{$row_count}}][secondary_unit_quantity]" 
                    value="{{@format_quantity($purchase_line->secondary_unit_quantity)}}"
                    class="form-control input-sm input_number"
                    required>
                @endif
            </td>
            @php
                $editable_pp_without_discount = $purchase_line->base_unit_price !== null
                    ? $purchase_line->base_unit_price
                    : ($purchase_line->original_pp_without_discount !== null ? $purchase_line->original_pp_without_discount : $purchase_line->pp_without_discount);
                $editable_purchase_price = $purchase_line->original_purchase_price !== null ? $purchase_line->original_purchase_price : $purchase_line->purchase_price;
                $editable_purchase_price_inc_tax = $purchase_line->original_purchase_price_inc_tax !== null ? $purchase_line->original_purchase_price_inc_tax : $purchase_line->purchase_price_inc_tax;
                $editable_discount_percent = !empty($purchase_line->is_free) ? 0 : $purchase_line->discount_percent;
                $editable_item_tax = !empty($purchase_line->is_free) ? 0 : $purchase_line->item_tax;
                $readonly_attr = !empty($purchase_line->is_free) ? ['readonly' => 'readonly'] : [];

                $tierInfo = empty($is_purchase_order) && !empty($monthly_tier_data_by_product[$purchase_line->product_id])
                    ? $monthly_tier_data_by_product[$purchase_line->product_id]
                    : ['existing_qty' => 0, 'tiers' => []];
                $has_monthly_tiers = empty($is_purchase_order) && !empty($tierInfo['tiers']);
                $discount_extra_attrs = $has_monthly_tiers ? ['readonly' => 'readonly', 'data-monthly-locked' => '1'] : $readonly_attr;
            @endphp
            <td>
                {!! Form::text('purchases[' . $loop->index . '][pp_without_discount]', number_format($editable_pp_without_discount/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), array_merge(['class' => 'form-control input-sm purchase_unit_cost_without_discount input_number', 'required'], $readonly_attr)); !!}
            </td>
            <td>
                {!! Form::text('purchases[' . $loop->index . '][discount_percent]', number_format($editable_discount_percent, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), array_merge(['class' => 'form-control input-sm inline_discounts input_number', 'required'], $discount_extra_attrs)); !!} <b>%</b>
                <div class="monthly_volume_discount_box @if(!$has_monthly_tiers) hide @endif"
                     data-product-id="{{ $purchase_line->product_id }}"
                     data-existing-month-qty="{{ $tierInfo['existing_qty'] ?? 0 }}"
                     data-month-key="{{ $purchase_month_key ?? date('Y-m') }}"
                     data-monthly-tiers='@json($tierInfo['tiers'] ?? [])'
                     style="margin-top: 4px; text-align: left;">
                    <span class="label label-primary" style="display:inline-block; white-space: normal; text-align: left; line-height: 1.35;">
                        <i class="fa fa-layer-group"></i>
                        <span class="mv_month_label">{{ $purchase_month_key ?? date('Y-m') }}</span>:
                        Qty <strong class="mv_cum_qty">0</strong>
                        &rarr; <strong class="mv_tier_pct">0%</strong>
                    </span>
                </div>
                @if(!empty($purchase_line->settlement_status))
                    <div style="margin-top: 3px;">
                        <span class="label {{ $purchase_line->settlement_status === 'SETTLED' ? 'label-success' : 'label-warning' }}">
                            {{ $purchase_line->settlement_status }}
                        </span>
                    </div>
                @endif
            </td>
            <td>
                {!! Form::text('purchases[' . $loop->index . '][purchase_price]', 
                number_format($editable_purchase_price/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), array_merge(['class' => 'form-control input-sm purchase_unit_cost input_number', 'required'], $readonly_attr)); !!}
            </td>
            <td class="{{$hide_tax}}">
                <span class="row_subtotal_before_tax">
                    {{number_format($purchase_line->quantity * $editable_purchase_price/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}
                </span>
                <input type="hidden" class="row_subtotal_before_tax_hidden" value="{{number_format($purchase_line->quantity * $editable_purchase_price/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}">
            </td>

            <td class="{{$hide_tax}}">
                <div class="input-group">
                    <select name="purchases[{{ $loop->index }}][purchase_line_tax_id]" class="form-control input-sm purchase_line_tax_id" placeholder="'Please Select'">
                        <option value="" data-tax_amount="0" @if( empty( $purchase_line->tax_id ) )
                        selected @endif >@lang('lang_v1.none')</option>
                        @foreach($taxes as $tax)
                            <option value="{{ $tax->id }}" data-tax_amount="{{ $tax->amount }}" @if( $purchase_line->tax_id == $tax->id) selected @endif >{{ $tax->name }}</option>
                        @endforeach
                    </select>
                    <span class="input-group-addon purchase_product_unit_tax_text">
                        {{number_format($editable_item_tax/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}
                    </span>
                    {!! Form::hidden('purchases[' . $loop->index . '][item_tax]', number_format($editable_item_tax/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), ['class' => 'purchase_product_unit_tax']); !!}
                </div>
            </td>
            <td class="{{$hide_tax}}">
                {!! Form::text('purchases[' . $loop->index . '][purchase_price_inc_tax]', number_format($editable_purchase_price_inc_tax/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), array_merge(['class' => 'form-control input-sm purchase_unit_cost_after_tax input_number', 'required'], $readonly_attr)); !!}
            </td>
            <td>
                <span class="row_subtotal_after_tax">
                {{number_format($editable_purchase_price_inc_tax * $purchase_line->quantity/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}
                </span>
                <input type="hidden" class="row_subtotal_after_tax_hidden" value="{{number_format($editable_purchase_price_inc_tax * $purchase_line->quantity/$purchase->exchange_rate, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}">
            </td>

            <td class="@if(!session('business.enable_editing_product_from_purchase') || !empty($is_purchase_order)) hide @endif">
                @php
                    $pp = $purchase_line->purchase_price_inc_tax;
                    $sp = $purchase_line->variations->sell_price_inc_tax;
                    if(!empty($purchase_line->sub_unit->base_unit_multiplier)) {
                        $sp = $sp * $purchase_line->sub_unit->base_unit_multiplier;
                    }
                    if($pp == 0){
                        $profit_percent = 100;
                    } else {
                        $profit_percent = (($sp - $pp) * 100 / $pp);
                    }
                @endphp
                
                {!! Form::text('purchases[' . $loop->index . '][profit_percent]', 
                number_format($profit_percent, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), 
                ['class' => 'form-control input-sm input_number profit_percent', 'required']); !!}
            </td>
            @if(empty($is_purchase_order))
            <td>
                @if(session('business.enable_editing_product_from_purchase'))
                    {!! Form::text('purchases[' . $loop->index . '][default_sell_price]', number_format($sp, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator), ['class' => 'form-control input-sm input_number default_sell_price', 'required']); !!}
                @else
                    {{number_format($sp, $currency_precision, $currency_details->decimal_separator, $currency_details->thousand_separator)}}
                @endif

            </td>
            @if(session('business.enable_lot_number'))
                <td>
                    {!! Form::text('purchases[' . $loop->index . '][lot_number]', $purchase_line->lot_number, ['class' => 'form-control input-sm']); !!}
                </td>
            @endif

            @if(session('business.enable_product_expiry'))
                <td style="text-align: left;">
                    @php
                        $expiry_period_type = !empty($purchase_line->product->expiry_period_type) ? $purchase_line->product->expiry_period_type : 'month';
                    @endphp
                    @if(!empty($expiry_period_type))
                    <input type="hidden" class="row_product_expiry" value="{{ $purchase_line->product->expiry_period }}">
                    <input type="hidden" class="row_product_expiry_type" value="{{ $expiry_period_type }}">

                    @if(session('business.expiry_type') == 'add_manufacturing')
                        @php
                            $hide_mfg = false;
                        @endphp
                    @else
                        @php
                            $hide_mfg = true;
                        @endphp
                    @endif

                    <b class="@if($hide_mfg) hide @endif"><small>@lang('product.mfg_date'):</small></b>
                    @php
                        $mfg_date = null;
                        $exp_date = null;
                        if(!empty($purchase_line->mfg_date)){
                            $mfg_date = $purchase_line->mfg_date;
                        }
                        if(!empty($purchase_line->exp_date)){
                            $exp_date = $purchase_line->exp_date;
                        }
                    @endphp
                    <div class="input-group @if($hide_mfg) hide @endif">
                        <span class="input-group-addon">
                            <i class="fa fa-calendar"></i>
                        </span>
                        {!! Form::text('purchases[' . $loop->index . '][mfg_date]', !empty($mfg_date) ? @format_date($mfg_date) : null, ['class' => 'form-control input-sm expiry_datepicker mfg_date', 'readonly']); !!}
                    </div>
                    <b><small>@lang('product.exp_date'):</small></b>
                    <div class="input-group">
                        <span class="input-group-addon">
                            <i class="fa fa-calendar"></i>
                        </span>
                        {!! Form::text('purchases[' . $loop->index . '][exp_date]', !empty($exp_date) ? @format_date($exp_date) : null, ['class' => 'form-control input-sm expiry_datepicker exp_date', 'readonly']); !!}
                    </div>
                    @else
                    <div class="text-center">
                        @lang('product.not_applicable')
                    </div>
                    @endif
                </td>
            @endif
            @endif
            <td><i class="fa fa-times remove_purchase_entry_row text-danger" title="Remove" style="cursor:pointer;"></i></td>
        </tr>
        <?php $row_count = $loop->index + 1 ; ?>
    @endforeach
        </tbody>
    </table>
</div>
<input type="hidden" id="row_count" value="{{ $row_count }}">
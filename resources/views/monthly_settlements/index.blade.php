@extends('layouts.app')
@section('title', __('lang_v1.monthly_settlements'))

@section('content')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        @lang('lang_v1.monthly_settlements')
        <small class="tw-text-sm md:tw-text-base tw-text-gray-700 tw-font-semibold">Retroactive Volume Discount Review &amp; Month-End Supplier Payable</small>
    </h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary', 'title' => 'Filter Month & Supplier'])
        <form method="GET" action="{{ route('monthly-settlements.index') }}" class="row">
            <div class="col-md-3 col-sm-6">
                <div class="form-group">
                    <label for="ms_month">Calendar Month (YYYY-MM):</label>
                    <input type="month" id="ms_month" name="month" value="{{ $month }}" class="form-control">
                </div>
            </div>
            <div class="col-md-4 col-sm-6">
                <div class="form-group">
                    <label for="ms_contact_id">@lang('purchase.supplier'):</label>
                    {!! Form::select('contact_id', $suppliers, $contact_id, ['class' => 'form-control select2', 'id' => 'ms_contact_id', 'placeholder' => __('lang_v1.all')]) !!}
                </div>
            </div>
            <div class="col-md-5 col-sm-12" style="padding-top: 24px;">
                <button type="submit" class="btn btn-primary">
                    <i class="fa fa-filter"></i> @lang('report.apply_filters')
                </button>
                <a href="{{ route('monthly-settlements.index', ['month' => $month]) }}" class="btn btn-default">Reset</a>
            </div>
        </form>
    @endcomponent

    @php
        $totalBase = collect($summary['suppliers'])->sum('gross_total');
        $totalDiscount = collect($summary['suppliers'])->sum('discount_total');
        $totalNetPayable = collect($summary['suppliers'])->sum('net_payable');
        $totalBalanceDue = collect($summary['suppliers'])->sum('balance_due');
        $isSettled = ($summary['status'] ?? 'OPEN') === 'SETTLED';
    @endphp

    <div class="row" style="margin-bottom: 15px;">
        <div class="col-md-12">
            <div class="callout {{ $isSettled ? 'callout-success' : 'callout-warning' }}" style="margin-bottom: 0; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px;">
                <div>
                    <h4 style="margin: 0 0 4px;">
                        Month: <strong>{{ $month }}</strong> &nbsp;
                        @if($isSettled)
                            <span class="label label-success" style="font-size: 13px;"><i class="fa fa-lock"></i> @lang('lang_v1.settled')</span>
                        @else
                            <span class="label label-warning" style="font-size: 13px;"><i class="fa fa-clock"></i> OPEN (@lang('lang_v1.provisional'))</span>
                        @endif
                    </h4>
                    @if($isSettled && !empty($summary['settlement']))
                        <small>
                            Settled on {{ optional($summary['settlement']->settled_at)->format('Y-m-d H:i') }}
                            @if($summary['settlement']->settled_by_user)
                                by {{ $summary['settlement']->settled_by_user->user_full_name }}
                            @endif
                            &mdash; Purchases in {{ $month }} are locked and supplier payables are finalized.
                        </small>
                    @else
                        <small>
                            Discounts are currently <strong>PROVISIONAL</strong>. Any new Received purchase, edit, or delete in {{ $month }} updates item totals automatically. Settle the month to lock discounts and enable month-end Pay Due.
                        </small>
                    @endif
                </div>
                @if(!$isSettled && (auth()->user()->can('purchase.update') || auth()->user()->can('purchase.payments') || auth()->user()->can('purchase.create')))
                    <form method="POST" action="{{ route('monthly-settlements.settle') }}" id="settle_month_form" style="margin: 0;">
                        @csrf
                        <input type="hidden" name="month" value="{{ $month }}">
                        <button type="button" id="confirm_settle_month_btn" class="btn btn-success btn-lg">
                            <i class="fa fa-check-circle"></i> @lang('lang_v1.confirm_settle_month') ({{ $month }})
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-aqua"><i class="fa fa-file-invoice-dollar"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Gross Purchase Total</span>
                    <span class="info-box-number display_currency" data-currency_symbol="true">{{ $totalBase }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-green"><i class="fa fa-tags"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Total Volume Discount</span>
                    <span class="info-box-number display_currency" data-currency_symbol="true">{{ $totalDiscount }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-blue"><i class="fa fa-calculator"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Final Net Payable</span>
                    <span class="info-box-number display_currency" data-currency_symbol="true">{{ $totalNetPayable }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon {{ $totalBalanceDue > 0 ? 'bg-yellow' : 'bg-green' }}"><i class="fa fa-wallet"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Balance Due</span>
                    <span class="info-box-number display_currency" data-currency_symbol="true">{{ $totalBalanceDue }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="nav-tabs-custom">
        <ul class="nav nav-tabs">
            <li class="active">
                <a href="#tab_suppliers" data-toggle="tab"><i class="fa fa-truck"></i> Supplier Payable Summary ({{ count($summary['suppliers']) }})</a>
            </li>
            <li>
                <a href="#tab_items" data-toggle="tab"><i class="fa fa-cubes"></i> Item Monthly Discount Summary ({{ count($summary['items']) }})</a>
            </li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane active" id="tab_suppliers">
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr class="bg-gray">
                                <th>@lang('purchase.supplier')</th>
                                <th class="text-center">Purchases</th>
                                <th class="text-right">Gross Purchase Total</th>
                                <th class="text-right">Volume Discount Deducted</th>
                                <th class="text-right">Net Payable</th>
                                <th class="text-right">Paid</th>
                                <th class="text-right">Balance Due</th>
                                <th class="text-center">Status</th>
                                <th class="text-center">@lang('messages.action')</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($summary['suppliers'] as $sup)
                                <tr>
                                    <td><strong>{{ $sup['supplier_name'] }}</strong></td>
                                    <td class="text-center">{{ $sup['transaction_count'] }}</td>
                                    <td class="text-right"><span class="display_currency" data-currency_symbol="true">{{ $sup['gross_total'] }}</span></td>
                                    <td class="text-right text-success">- <span class="display_currency" data-currency_symbol="true">{{ $sup['discount_total'] }}</span></td>
                                    <td class="text-right"><strong><span class="display_currency" data-currency_symbol="true">{{ $sup['net_payable'] }}</span></strong></td>
                                    <td class="text-right"><span class="display_currency" data-currency_symbol="true">{{ $sup['total_paid'] }}</span></td>
                                    <td class="text-right">
                                        <strong class="{{ $sup['balance_due'] > 0 ? 'text-danger' : 'text-success' }}">
                                            <span class="display_currency" data-currency_symbol="true">{{ $sup['balance_due'] }}</span>
                                        </strong>
                                    </td>
                                    <td class="text-center">
                                        @if($sup['has_provisional_lines'])
                                            <span class="label label-warning">@lang('lang_v1.provisional')</span>
                                        @elseif($isSettled)
                                            <span class="label label-success">@lang('lang_v1.settled')</span>
                                        @else
                                            <span class="label label-default">No Tiers</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if($sup['has_provisional_lines'])
                                            <span class="text-warning small" title="Confirm and settle this month before making final payment">
                                                <i class="fa fa-lock"></i> Settle Month First
                                            </span>
                                        @elseif($sup['balance_due'] > 0 && auth()->user()->can('purchase.payments'))
                                            <a href="{{ action([\App\Http\Controllers\TransactionPaymentController::class, 'getPayContactDue'], [$sup['contact_id']]) }}?type=purchase"
                                               class="btn btn-xs btn-success pay_purchase_due">
                                                <i class="fas fa-money-bill-alt"></i> @lang('contact.pay_due_amount')
                                            </a>
                                        @elseif($sup['balance_due'] <= 0)
                                            <span class="label label-success"><i class="fa fa-check"></i> Paid</span>
                                        @else
                                            <span class="text-muted">--</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center text-muted">No received purchases found for {{ $month }}.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="tab-pane" id="tab_items">
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr class="bg-gray">
                                <th>@lang('sale.product')</th>
                                <th>@lang('product.sku')</th>
                                <th class="text-right">Monthly Cumulative Qty</th>
                                <th class="text-right">Matched Tier %</th>
                                <th class="text-right">Base Total (Ex. Tax)</th>
                                <th class="text-right">Total Discount Saved</th>
                                <th class="text-right">Final Net Cost (Ex. Tax)</th>
                                <th class="text-center">Status</th>
                                <th class="text-center">Entries</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($summary['items'] as $item)
                                <tr>
                                    <td><strong>{{ $item['product_name'] }}</strong></td>
                                    <td>{{ $item['sku'] }}</td>
                                    <td class="text-right"><strong>{{ rtrim(rtrim(number_format($item['total_qty'], 4, '.', ''), '0'), '.') }}</strong></td>
                                    <td class="text-right">
                                        @if($item['has_tiers'])
                                            <span class="label label-primary">{{ rtrim(rtrim(number_format($item['applied_discount_percentage'], 4, '.', ''), '0'), '.') }}%</span>
                                        @else
                                            <span class="text-muted">No Tiers</span>
                                        @endif
                                    </td>
                                    <td class="text-right"><span class="display_currency" data-currency_symbol="true">{{ $item['base_total'] }}</span></td>
                                    <td class="text-right text-success">- <span class="display_currency" data-currency_symbol="true">{{ $item['discount_total'] }}</span></td>
                                    <td class="text-right"><strong><span class="display_currency" data-currency_symbol="true">{{ $item['net_total'] }}</span></strong></td>
                                    <td class="text-center">
                                        @if($item['settlement_status'] === 'SETTLED')
                                            <span class="label label-success">@lang('lang_v1.settled')</span>
                                        @elseif($item['settlement_status'] === 'PROVISIONAL')
                                            <span class="label label-warning">@lang('lang_v1.provisional')</span>
                                        @else
                                            <span class="label label-default">Standard</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-xs btn-default toggle_item_breakdown" data-target="#item_bd_{{ $item['product_id'] }}">
                                            <i class="fa fa-list"></i> {{ count($item['purchases']) }}
                                        </button>
                                    </td>
                                </tr>
                                <tr id="item_bd_{{ $item['product_id'] }}" class="hide bg-gray-light">
                                    <td colspan="9" style="padding: 8px 16px;">
                                        <table class="table table-condensed table-bordered" style="margin: 0; background: #fff;">
                                            <thead>
                                                <tr>
                                                    <th>Date</th>
                                                    <th>Ref No</th>
                                                    <th>Supplier</th>
                                                    <th class="text-right">Qty</th>
                                                    <th class="text-right">Base Unit Price</th>
                                                    <th class="text-right">Applied %</th>
                                                    <th class="text-right">Final Unit Cost</th>
                                                    <th class="text-right">Line Total</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($item['purchases'] as $p)
                                                    <tr>
                                                        <td>{{ @format_datetime($p['transaction_date']) }}</td>
                                                        <td>{{ $p['ref_no'] }}</td>
                                                        <td>{{ $p['supplier_name'] }}</td>
                                                        <td class="text-right">{{ rtrim(rtrim(number_format($p['quantity'], 4, '.', ''), '0'), '.') }}</td>
                                                        <td class="text-right"><span class="display_currency" data-currency_symbol="true">{{ $p['base_unit_price'] }}</span></td>
                                                        <td class="text-right">{{ rtrim(rtrim(number_format($p['applied_discount_percentage'], 4, '.', ''), '0'), '.') }}%</td>
                                                        <td class="text-right"><span class="display_currency" data-currency_symbol="true">{{ $p['final_unit_cost'] }}</span></td>
                                                        <td class="text-right"><strong><span class="display_currency" data-currency_symbol="true">{{ $p['final_line_total'] }}</span></strong></td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center text-muted">No received purchase items found for {{ $month }}.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<div class="modal fade pay_contact_due_modal" tabindex="-1" role="dialog" aria-labelledby="gridSystemModalLabel"></div>
@endsection

@section('javascript')
<script src="{{ asset('js/payment.js?v=' . $asset_v) }}"></script>
<script type="text/javascript">
$(document).ready(function() {
    $(document).on('click', '.toggle_item_breakdown', function() {
        var target = $(this).data('target');
        $(target).toggleClass('hide');
    });

    $('#confirm_settle_month_btn').on('click', function() {
        swal({
            title: 'Confirm & Settle Month {{ $month }}?',
            text: 'Once settled, all discounts for {{ $month }} are permanently locked as SETTLED and purchases in this month can no longer be added, edited, or deleted.',
            icon: 'warning',
            buttons: true,
            dangerMode: true,
        }).then(function(willSettle) {
            if (willSettle) {
                $('#settle_month_form').submit();
            }
        });
    });
});
</script>
@endsection

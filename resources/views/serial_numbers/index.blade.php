@extends('layouts.app')
@section('title', __('lang_v1.serial_number_lookup'))

@section('content')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        <i class="fa fa-barcode"></i> @lang('lang_v1.serial_number_lookup')
    </h1>
</section>

<section class="content">
    @component('components.filters', ['title' => __('report.filters')])
        {!! Form::open(['url' => action([\App\Http\Controllers\SerialNumberController::class, 'index']), 'method' => 'get']) !!}
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('q', __('lang_v1.search_by') . ' (Serial / Product / SKU):') !!}
                {!! Form::text('q', $search, ['class' => 'form-control', 'placeholder' => 'Scan or enter serial number, SKU...', 'autofocus']) !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('status', __('sale.status') . ':') !!}
                {!! Form::select('status', $statuses, $filters['status'] ?? null, ['class' => 'form-control select2', 'placeholder' => __('messages.all')]) !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('location_id', __('business.location') . ':') !!}
                {!! Form::select('location_id', $locations, $filters['location_id'] ?? null, ['class' => 'form-control select2']) !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('product_id', __('product.product') . ':') !!}
                {!! Form::select('product_id', $products, $filters['product_id'] ?? null, ['class' => 'form-control select2', 'placeholder' => __('messages.all')]) !!}
            </div>
        </div>
        <div class="col-sm-12">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> @lang('messages.search')</button>
            <a href="{{ action([\App\Http\Controllers\SerialNumberController::class, 'index']) }}" class="btn btn-default btn-sm">Reset</a>
        </div>
        {!! Form::close() !!}
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('lang_v1.serial_numbers')])
        <div class="table-responsive">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>@lang('lang_v1.serial_number')</th>
                        <th>@lang('product.product_name')</th>
                        <th>@lang('product.sku')</th>
                        <th>@lang('business.location')</th>
                        <th>@lang('sale.status')</th>
                        <th>Purchase / Supplier</th>
                        <th>Sale / Customer</th>
                        <th>@lang('messages.action')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($serials as $serial)
                        @php
                            $statusBadge = [
                                'in_stock' => 'label-success',
                                'sold' => 'label-primary',
                                'returned_to_supplier' => 'label-warning',
                                'adjusted' => 'label-default',
                            ][$serial->status] ?? 'label-default';
                        @endphp
                        <tr>
                            <td><strong>{{ $serial->serial_number }}</strong></td>
                            <td>
                                {{ optional($serial->product)->name }}
                                @if(optional($serial->product)->type == 'variable' && $serial->variation)
                                    <br><small class="text-muted">{{ $serial->variation->name }}</small>
                                @endif
                            </td>
                            <td>{{ optional($serial->variation)->sub_sku ?? optional($serial->product)->sku }}</td>
                            <td>{{ optional($serial->location)->name ?? '--' }}</td>
                            <td><span class="label {{ $statusBadge }}">{{ ucwords(str_replace('_', ' ', $serial->status)) }}</span></td>
                            <td>
                                @if($serial->purchase_transaction)
                                    #{{ $serial->purchase_transaction->ref_no }}
                                    <br><small class="text-muted">{{ optional($serial->purchase_transaction->contact)->name }} ({{ @format_date($serial->purchase_transaction->transaction_date) }})</small>
                                @else
                                    <span class="text-muted">{{ ucwords(str_replace('_', ' ', $serial->source_type)) }}</span>
                                @endif
                            </td>
                            <td>
                                @if($serial->sell_transaction)
                                    #{{ $serial->sell_transaction->invoice_no }}
                                    <br><small class="text-muted">{{ optional($serial->sell_transaction->contact)->name }} ({{ @format_date($serial->sell_transaction->transaction_date) }})</small>
                                @else
                                    --
                                @endif
                            </td>
                            <td>
                                <a href="{{ action([\App\Http\Controllers\SerialNumberController::class, 'show'], [$serial->id]) }}" class="btn btn-xs btn-info">
                                    <i class="fa fa-eye"></i> @lang('messages.view')
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted">No serial numbers found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="text-right">
            {{ $serials->appends(request()->query())->links() }}
        </div>
    @endcomponent
</section>
@endsection

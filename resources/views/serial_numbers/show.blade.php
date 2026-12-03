@extends('layouts.app')
@section('title', __('lang_v1.serial_number') . ': ' . $serial->serial_number)

@section('content')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        <i class="fa fa-barcode"></i> {{ $serial->serial_number }}
        <a href="{{ action([\App\Http\Controllers\SerialNumberController::class, 'index']) }}" class="btn btn-default btn-sm pull-right">
            <i class="fa fa-arrow-left"></i> @lang('messages.back')
        </a>
    </h1>
</section>

<section class="content">
    <div class="row">
        <div class="col-md-6">
            @component('components.widget', ['class' => 'box-primary', 'title' => __('product.product') . ' & ' . __('sale.status')])
                <table class="table table-condensed">
                    <tr>
                        <th>@lang('lang_v1.serial_number'):</th>
                        <td><strong>{{ $serial->serial_number }}</strong></td>
                    </tr>
                    <tr>
                        <th>@lang('product.product_name'):</th>
                        <td>{{ optional($serial->product)->name }}</td>
                    </tr>
                    <tr>
                        <th>@lang('product.sku'):</th>
                        <td>{{ optional($serial->variation)->sub_sku ?? optional($serial->product)->sku }}</td>
                    </tr>
                    <tr>
                        <th>@lang('business.location'):</th>
                        <td>{{ optional($serial->location)->name ?? '--' }}</td>
                    </tr>
                    <tr>
                        <th>@lang('sale.status'):</th>
                        <td><span class="label label-info">{{ ucwords(str_replace('_', ' ', $serial->status)) }}</span></td>
                    </tr>
                    <tr>
                        <th>Source:</th>
                        <td>{{ ucwords(str_replace('_', ' ', $serial->source_type)) }}</td>
                    </tr>
                </table>
            @endcomponent
        </div>

        <div class="col-md-6">
            @component('components.widget', ['class' => 'box-info', 'title' => 'Purchase, Sale & Warranty Info'])
                <table class="table table-condensed">
                    <tr>
                        <th>Purchase Ref:</th>
                        <td>
                            @if($serial->purchase_transaction)
                                #{{ $serial->purchase_transaction->ref_no }} ({{ @format_date($serial->purchase_transaction->transaction_date) }})
                                <br><small>Supplier: {{ optional($serial->purchase_transaction->contact)->name }}</small>
                            @else
                                --
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Sale Invoice:</th>
                        <td>
                            @if($serial->sell_transaction)
                                #{{ $serial->sell_transaction->invoice_no }} ({{ @format_date($serial->sell_transaction->transaction_date) }})
                            @else
                                Not Sold
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>@lang('contact.customer'):</th>
                        <td>
                            @if($serial->sell_transaction && $serial->sell_transaction->contact)
                                {{ $serial->sell_transaction->contact->name }}
                                @if(!empty($serial->sell_transaction->contact->mobile))
                                    ({{ $serial->sell_transaction->contact->mobile }})
                                @endif
                            @else
                                --
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>@lang('lang_v1.warranty'):</th>
                        <td>
                            @php
                                $warranty = null;
                                if ($serial->sell_line && $serial->sell_line->warranties->isNotEmpty()) {
                                    $warranty = $serial->sell_line->warranties->first();
                                } elseif ($serial->product && $serial->product->warranty) {
                                    $warranty = $serial->product->warranty;
                                }
                            @endphp
                            @if($warranty)
                                {{ $warranty->name }}
                                @if($serial->sell_transaction)
                                    (Ends: {{ @format_date($warranty->getEndDate($serial->sell_transaction->transaction_date)) }})
                                @endif
                            @else
                                --
                            @endif
                        </td>
                    </tr>
                </table>
            @endcomponent
        </div>
    </div>

    @component('components.widget', ['class' => 'box-default', 'title' => 'Serial Movement History'])
        <div class="table-responsive">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>@lang('messages.date')</th>
                        <th>@lang('messages.action')</th>
                        <th>From Status</th>
                        <th>To Status</th>
                        <th>From Location</th>
                        <th>To Location</th>
                        <th>Transaction</th>
                        <th>User</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($serial->histories as $h)
                        <tr>
                            <td>{{ @format_datetime($h->created_at) }}</td>
                            <td><strong>{{ ucwords(str_replace('_', ' ', $h->action)) }}</strong></td>
                            <td>{{ $h->from_status ?? '--' }}</td>
                            <td>{{ $h->to_status ?? '--' }}</td>
                            <td>{{ optional($h->from_location)->name ?? '--' }}</td>
                            <td>{{ optional($h->to_location)->name ?? '--' }}</td>
                            <td>
                                @if($h->transaction)
                                    {{ $h->transaction->invoice_no ?: $h->transaction->ref_no }} ({{ $h->transaction->type }})
                                @else
                                    --
                                @endif
                            </td>
                            <td>{{ optional($h->creator)->user_full_name ?? '--' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted">No history records found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endcomponent
</section>
@endsection

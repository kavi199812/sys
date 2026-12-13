@extends('layouts.app')
@section('title', __('lang_v1.due_offsets'))

@section('content')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        @lang('lang_v1.due_offsets')
        <small class="tw-text-sm md:tw-text-base tw-text-gray-700 tw-font-semibold">Offset Supplier Payable Due against Customer Receivable Due (Both Contacts)</small>
    </h1>
</section>

<section class="content">
    @if(empty($contactDropdown))
        <div class="callout callout-info">
            <h4>No "Both (Supplier &amp; Customer)" Contacts Found</h4>
            <p>To use Due Offsets, edit a Contact under <strong>Contacts &rarr; Suppliers</strong> or <strong>Customers</strong> and set its <strong>Contact type</strong> to <strong>Both (Supplier &amp; Customer)</strong>.</p>
        </div>
    @else
        <div class="row">
            <div class="col-md-4 col-sm-6">
                <div class="info-box">
                    <span class="info-box-icon bg-red"><i class="fa fa-arrow-up"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Supplier Payable Due</span>
                        <span class="info-box-number display_currency" id="do_supplier_due" data-currency_symbol="true">{{ $summary['supplier_due'] ?? 0 }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-4 col-sm-6">
                <div class="info-box">
                    <span class="info-box-icon bg-green"><i class="fa fa-arrow-down"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Customer Receivable Due</span>
                        <span class="info-box-number display_currency" id="do_customer_due" data-currency_symbol="true">{{ $summary['customer_due'] ?? 0 }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-4 col-sm-12">
                <div class="info-box">
                    <span class="info-box-icon bg-aqua"><i class="fa fa-balance-scale"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Max Offset Allowed</span>
                        <span class="info-box-number display_currency" id="do_max_offset" data-currency_symbol="true">{{ $summary['max_offset'] ?? 0 }}</span>
                    </div>
                </div>
            </div>
        </div>

        <div id="do_provisional_warning" class="callout callout-danger @if(empty($summary['provisional_months'])) hide @endif">
            <h4 style="margin-top: 0;"><i class="fa fa-lock"></i> Unsettled PROVISIONAL Purchases Detected</h4>
            <p style="margin-bottom: 0;">
                This supplier has unsettled <strong>PROVISIONAL</strong> monthly volume-discount purchases in:
                <strong id="do_provisional_months_text">{{ implode(', ', $summary['provisional_months'] ?? []) }}</strong>.
                Please go to <a href="{{ route('monthly-settlements.index') }}"><strong>Purchases &rarr; Monthly Settlements</strong></a> and confirm/settle those month(s) first before offsetting.
            </p>
        </div>

        @component('components.widget', ['class' => 'box-primary', 'title' => __('lang_v1.apply_due_offset')])
            <form method="POST" action="{{ route('due-offsets.store') }}" id="due_offset_form">
                @csrf
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="do_contact_id">Contact (Both Supplier &amp; Customer):*</label>
                            {!! Form::select('contact_id', $contactDropdown, $selectedContactId, ['class' => 'form-control select2', 'id' => 'do_contact_id', 'required']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="do_amount">Offset Amount:*</label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0.01" name="amount" id="do_amount"
                                       value="{{ old('amount') }}" class="form-control" placeholder="0.00" required>
                                <span class="input-group-btn">
                                    <button type="button" class="btn btn-info" id="do_fill_max_btn">Use Max</button>
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="do_offset_date">@lang('messages.date'):*</label>
                            <input type="datetime-local" name="offset_date" id="do_offset_date"
                                   value="{{ old('offset_date', $defaultOffsetDate) }}" class="form-control" required>
                        </div>
                    </div>
                    <div class="col-md-2" style="padding-top: 24px;">
                        <button type="button" id="do_submit_btn"
                                class="btn btn-primary btn-block"
                                @if(!empty($summary['provisional_months']) || ($summary['max_offset'] ?? 0) <= 0) disabled @endif>
                            <i class="fa fa-check"></i> Apply Offset
                        </button>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-12">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="do_note">Note (Optional):</label>
                            <input type="text" name="note" id="do_note" value="{{ old('note') }}"
                                   class="form-control" placeholder="e.g. Monthly contra adjustment between supplier purchases & customer sales">
                        </div>
                    </div>
                </div>
            </form>
        @endcomponent
    @endif

    @component('components.widget', ['class' => 'box-primary', 'title' => 'Due Offset History'])
        <div class="table-responsive">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr class="bg-gray">
                        <th>Ref No</th>
                        <th>Date</th>
                        <th>Contact (Both)</th>
                        <th class="text-right">Offset Amount</th>
                        <th>Note</th>
                        <th>Created By</th>
                        <th class="text-center">@lang('messages.action')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($offsets as $offset)
                        <tr>
                            <td><strong>{{ $offset->offset_ref_no }}</strong></td>
                            <td>{{ @format_datetime($offset->offset_date) }}</td>
                            <td>
                                @if($offset->contact)
                                    <a href="{{ action([\App\Http\Controllers\ContactController::class, 'show'], [$offset->contact_id]) }}?view=ledger">
                                        {{ $offset->contact->name }}
                                    </a>
                                @else
                                    --
                                @endif
                            </td>
                            <td class="text-right"><strong><span class="display_currency" data-currency_symbol="true">{{ $offset->amount }}</span></strong></td>
                            <td>{{ $offset->note ?: '--' }}</td>
                            <td>{{ optional($offset->created_by_user)->user_full_name ?? '--' }}</td>
                            <td class="text-center">
                                <form method="POST" action="{{ route('due-offsets.destroy', [$offset->id]) }}" class="delete_offset_form" style="display: inline;">
                                    @csrf
                                    @method('DELETE')
                                    <button type="button" class="btn btn-xs btn-danger btn_delete_offset">
                                        <i class="fa fa-undo"></i> Reverse / Delete
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted">No contra due offsets recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="text-right">
            {{ $offsets->links() }}
        </div>
    @endcomponent
</section>
@endsection

@section('javascript')
<script type="text/javascript">
$(document).ready(function() {
    var currentMaxOffset = {{ (float) ($summary['max_offset'] ?? 0) }};

    function refreshContactSummary(contactId) {
        if (!contactId) return;
        $.get("{{ url('due-offsets/summary') }}/" + contactId, function(res) {
            if (!res.success) return;
            currentMaxOffset = parseFloat(res.max_offset || 0);

            $('#do_supplier_due').text(__currency_trans_from_en(res.supplier_due, true));
            $('#do_customer_due').text(__currency_trans_from_en(res.customer_due, true));
            $('#do_max_offset').text(__currency_trans_from_en(currentMaxOffset, true));

            var hasProvisional = res.provisional_months && res.provisional_months.length > 0;
            if (hasProvisional) {
                $('#do_provisional_months_text').text(res.provisional_months.join(', '));
                $('#do_provisional_warning').removeClass('hide');
            } else {
                $('#do_provisional_warning').addClass('hide');
            }

            $('#do_submit_btn').prop('disabled', hasProvisional || currentMaxOffset <= 0);
        });
    }

    $('#do_contact_id').on('change', function() {
        $('#do_amount').val('');
        refreshContactSummary($(this).val());
    });

    $('#do_fill_max_btn').on('click', function() {
        if (currentMaxOffset > 0) {
            $('#do_amount').val(currentMaxOffset.toFixed(2));
        }
    });

    $('#do_submit_btn').on('click', function() {
        var amt = parseFloat($('#do_amount').val() || 0);
        if (amt <= 0 || amt > currentMaxOffset + 0.0001) {
            toastr.error('Please enter a valid offset amount up to ' + currentMaxOffset.toFixed(2));
            return;
        }
        swal({
            title: 'Confirm Contra Due Offset?',
            text: 'This will reduce both Supplier Payable Due and Customer Receivable Due by ' + amt.toFixed(2) + ' without affecting Cash/Bank.',
            icon: 'warning',
            buttons: true,
        }).then(function(ok) {
            if (ok) {
                $('#due_offset_form').submit();
            }
        });
    });

    $(document).on('click', '.btn_delete_offset', function() {
        var form = $(this).closest('form');
        swal({
            title: 'Reverse & Delete Due Offset?',
            text: 'Both Supplier and Customer contra payments for this offset will be deleted and bill statuses recalculated.',
            icon: 'warning',
            buttons: true,
            dangerMode: true,
        }).then(function(ok) {
            if (ok) {
                form.submit();
            }
        });
    });
});
</script>
@endsection

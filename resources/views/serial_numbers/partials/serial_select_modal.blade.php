<div class="modal fade" id="sell_serial_select_modal" tabindex="-1" role="dialog" aria-labelledby="sellSerialSelectLabel">
    <div class="modal-dialog modal-md" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
                <h4 class="modal-title" id="sellSerialSelectLabel">
                    <i class="fa fa-barcode"></i> @lang('lang_v1.select_serial_numbers')
                </h4>
            </div>
            <div class="modal-body">
                <div class="well well-sm" style="margin-bottom: 12px;">
                    <strong>Product:</strong> <span id="ssm_product_name">-</span>
                    <span class="pull-right">
                        <strong>Selected:</strong>
                        <span id="ssm_count_badge" class="label label-warning">0 / 0</span>
                    </span>
                </div>

                <div class="form-group">
                    <label for="ssm_scan_input">Scan Serial Barcode (press Enter to auto-select):</label>
                    <div class="input-group">
                        <input type="text" id="ssm_scan_input" class="form-control" placeholder="Scan or type serial number and press Enter..." autocomplete="off">
                        <span class="input-group-btn">
                            <button type="button" id="ssm_scan_btn" class="btn btn-primary">Select</button>
                        </span>
                    </div>
                </div>

                <div class="form-group">
                    <input type="text" id="ssm_filter_input" class="form-control input-sm" placeholder="Filter available serials...">
                </div>

                <div id="ssm_error_alert" class="alert alert-danger hide" style="padding: 8px 12px; margin-bottom: 10px;"></div>

                <div id="ssm_list_container" style="max-height: 240px; overflow-y: auto; border: 1px solid #ddd; border-radius: 4px; padding: 8px; background: #fafafa;">
                    <span class="text-muted small">Loading available serials...</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
                <button type="button" id="ssm_apply_btn" class="btn btn-success">
                    <i class="fa fa-check"></i> Apply Selection
                </button>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
(function() {
    function initSerialSelectModal() {
        if (window.__sellSerialModalBound || typeof window.jQuery === 'undefined') {
            return;
        }
        window.__sellSerialModalBound = true;
        var $ = window.jQuery;

        var activeRow = null;
        var requiredQty = 0;
        var availableSerials = [];
        var selectedSet = {};

        function getRowRequiredQty(row) {
            var qtyInput = row.find('.pos_quantity, .input_quantity').first();
            var qty = __read_number(qtyInput, false) || 0;
            var mult = parseFloat(row.find('.base_unit_multiplier').val()) || 1;
            return qty * mult;
        }

        // Ensure modal sits at body level above any scrollable container / backdrop
        if ($('#sell_serial_select_modal').length) {
            $('#sell_serial_select_modal').appendTo('body');
        }

        function parseSerials(raw) {
            if (!raw) return [];
            return String(raw)
                .split(/[\r\n,;]+/)
                .map(function(s) { return s.trim(); })
                .filter(function(s) { return s.length > 0; });
        }

        function escapeHtml(str) {
            return $('<div>').text(str).html();
        }

        function getSelectedCount() {
            return Object.keys(selectedSet).length;
        }

        function getTargetCount() {
            return Math.max(0, Math.round(requiredQty));
        }

        function showError(msg) {
            if (msg) {
                $('#ssm_error_alert').text(msg).removeClass('hide');
                if (typeof toastr !== 'undefined') {
                    toastr.error(msg);
                }
            } else {
                $('#ssm_error_alert').text('').addClass('hide');
            }
        }

        function canSelectKey(key) {
            if (selectedSet[key]) {
                return true;
            }
            var target = getTargetCount();
            if (getSelectedCount() >= target) {
                showError('Only ' + target + ' serial number(s) allowed for the current quantity. Uncheck one first to select another.');
                return false;
            }
            return true;
        }

        function updateBadge(row, count, qty) {
            var btn = row.find('.open_sell_serial_modal');
            if (!btn.length) return;
            var target = Math.round(qty);
            btn.find('.sell_serial_count_text').text(count + ' / ' + target);
            btn.removeClass('btn-warning btn-success btn-danger');
            if (target > 0 && count === target) {
                btn.addClass('btn-success');
            } else if (count > target && target > 0) {
                btn.addClass('btn-danger');
            } else {
                btn.addClass('btn-warning');
            }
        }

        function updateModalCount() {
            var count = getSelectedCount();
            var target = Math.round(requiredQty);
            var badge = $('#ssm_count_badge');
            badge.text(count + ' / ' + target);
            badge.removeClass('label-warning label-success label-danger');
            if (target > 0 && count === target) {
                badge.addClass('label-success');
            } else if (count > target) {
                badge.addClass('label-danger');
            } else {
                badge.addClass('label-warning');
            }
        }

        function renderAvailableList() {
            var filter = ($('#ssm_filter_input').val() || '').trim().toLowerCase();
            var container = $('#ssm_list_container');

            if (!availableSerials.length) {
                container.html('<span class="text-danger small">No in-stock serial numbers available at this location.</span>');
                updateModalCount();
                return;
            }

            var html = '<div class="row">';
            var shown = 0;
            for (var i = 0; i < availableSerials.length; i++) {
                var item = availableSerials[i];
                var sn = item.serial_number;
                if (filter && sn.toLowerCase().indexOf(filter) === -1) {
                    continue;
                }
                shown++;
                var key = sn.toLowerCase();
                var checked = selectedSet[key] ? 'checked' : '';
                html += '<div class="col-sm-6" style="margin-bottom: 4px;">' +
                    '<label style="font-weight: normal; cursor: pointer; display: block; margin: 0;">' +
                    '<input type="checkbox" class="ssm_serial_checkbox" data-serial="' + escapeHtml(sn) + '" ' + checked + '> ' +
                    '<span>' + escapeHtml(sn) + '</span>' +
                    '</label>' +
                    '</div>';
            }
            html += '</div>';
            if (shown === 0) {
                html = '<span class="text-muted small">No matching serial numbers.</span>';
            }
            container.html(html);
            updateModalCount();
        }

        function getActiveLocationId() {
            if ($('#select_location_id').length && $('#select_location_id').val()) {
                return $('#select_location_id').val();
            }
            return $('#location_id').val() || '';
        }

        function getActiveSellTransactionId() {
            var form = $('form#edit_pos_sell_form, form#edit_sell_form');
            if (!form.length) return '';
            var action = form.attr('action') || '';
            var m = action.match(/\/(\d+)(?:\?.*)?$/);
            return m ? m[1] : '';
        }

        $(document).on('click', '.open_sell_serial_modal', function() {
            activeRow = $(this).closest('tr');
            var variationId = $(this).data('variation-id');
            var productName = $(this).data('product-name') || 'Product';
            requiredQty = getRowRequiredQty(activeRow);

            selectedSet = {};
            var existing = parseSerials(activeRow.find('.sell_serial_numbers_input').val());
            for (var i = 0; i < existing.length; i++) {
                selectedSet[existing[i].toLowerCase()] = existing[i];
            }

            $('#ssm_product_name').text(productName);
            $('#ssm_scan_input').val('');
            $('#ssm_filter_input').val('');
            showError('');
            $('#ssm_list_container').html('<span class="text-muted small">Loading available serials...</span>');
            updateModalCount();
            $('#sell_serial_select_modal').modal('show');

            $.ajax({
                url: '/serial-numbers/available',
                method: 'GET',
                dataType: 'json',
                data: {
                    location_id: getActiveLocationId(),
                    variation_id: variationId,
                    sell_transaction_id: getActiveSellTransactionId()
                },
                success: function(res) {
                    availableSerials = (res && res.serials) ? res.serials : [];
                    renderAvailableList();
                },
                error: function() {
                    $('#ssm_list_container').html('<span class="text-danger small">Failed to load serial numbers.</span>');
                }
            });
        });

        $('#sell_serial_select_modal').on('show.bs.modal', function() {
            var zIndex = 1060 + (10 * $('.modal:visible').length);
            $(this).css('z-index', zIndex);
            setTimeout(function() {
                $('.modal-backdrop').not('.modal-stack').css('z-index', zIndex - 1).addClass('modal-stack');
            }, 0);
        });

        $('#sell_serial_select_modal').on('shown.bs.modal', function() {
            $('#ssm_scan_input').focus();
        });

        $('#sell_serial_select_modal').on('hidden.bs.modal', function() {
            if ($('.modal:visible').length) {
                $('body').addClass('modal-open');
            }
        });

        $(document).on('change', '.ssm_serial_checkbox', function() {
            var sn = String($(this).data('serial'));
            var key = sn.toLowerCase();
            if ($(this).is(':checked')) {
                if (!canSelectKey(key)) {
                    $(this).prop('checked', false);
                    return;
                }
                selectedSet[key] = sn;
            } else {
                delete selectedSet[key];
            }
            showError('');
            updateModalCount();
        });

        $(document).on('keyup change', '#ssm_filter_input', function() {
            renderAvailableList();
        });

        function selectByScan() {
            var val = ($('#ssm_scan_input').val() || '').trim();
            if (!val) return;
            var key = val.toLowerCase();
            var found = null;
            for (var i = 0; i < availableSerials.length; i++) {
                if (availableSerials[i].serial_number.toLowerCase() === key) {
                    found = availableSerials[i].serial_number;
                    break;
                }
            }
            if (!found) {
                showError('Serial "' + val + '" is not available in stock at this location.');
                $('#ssm_scan_input').select();
                return;
            }
            if (!canSelectKey(key)) {
                $('#ssm_scan_input').select();
                return;
            }
            selectedSet[key] = found;
            showError('');
            $('#ssm_scan_input').val('').focus();
            renderAvailableList();
        }

        $(document).on('keydown', '#ssm_scan_input', function(e) {
            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault();
                selectByScan();
            }
        });

        $(document).on('click', '#ssm_scan_btn', function() {
            selectByScan();
        });

        $(document).on('click', '#ssm_apply_btn', function() {
            if (!activeRow) return;
            requiredQty = getRowRequiredQty(activeRow);
            var target = getTargetCount();
            if (requiredQty <= 0 || Math.abs(requiredQty - target) > 0.0001) {
                showError('Serial-tracked items require a positive whole-number quantity.');
                return;
            }

            var list = Object.keys(selectedSet).map(function(k) { return selectedSet[k]; });
            if (list.length !== target) {
                showError(
                    list.length > target
                        ? 'Too many serial numbers selected (' + list.length + ' / ' + target + '). Please uncheck ' + (list.length - target) + ' serial(s) to match the quantity.'
                        : 'Please select exactly ' + target + ' serial number(s) matching the quantity (currently ' + list.length + ' selected).'
                );
                return;
            }

            showError('');
            activeRow.find('.sell_serial_numbers_input').val(list.join('\n'));
            updateBadge(activeRow, list.length, requiredQty);
            $('#sell_serial_select_modal').modal('hide');
        });

        $(document).on('change keyup input', '.pos_quantity, .input_quantity', function() {
            var row = $(this).closest('tr');
            if (row.find('.open_sell_serial_modal').length) {
                var qty = getRowRequiredQty(row);
                var count = parseSerials(row.find('.sell_serial_numbers_input').val()).length;
                updateBadge(row, count, qty);
            }
        });

        $(document).on('change', 'select.sub_unit', function() {
            var row = $(this).closest('tr');
            if (row.find('.open_sell_serial_modal').length) {
                setTimeout(function() {
                    var qty = getRowRequiredQty(row);
                    var count = parseSerials(row.find('.sell_serial_numbers_input').val()).length;
                    updateBadge(row, count, qty);
                }, 0);
            }
        });
    }

    if (typeof window.jQuery !== 'undefined') {
        initSerialSelectModal();
    } else {
        document.addEventListener('DOMContentLoaded', initSerialSelectModal);
        window.addEventListener('load', initSerialSelectModal);
    }
})();
</script>

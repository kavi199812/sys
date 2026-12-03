<div class="modal fade" id="serial_entry_modal" tabindex="-1" role="dialog" aria-labelledby="serialEntryModalLabel">
    <div class="modal-dialog modal-md" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
                <h4 class="modal-title" id="serialEntryModalLabel">
                    <i class="fa fa-barcode"></i> @lang('lang_v1.enter_serial_numbers')
                </h4>
            </div>
            <div class="modal-body">
                <div class="well well-sm" style="margin-bottom: 12px;">
                    <strong>Product:</strong> <span id="sem_product_name">-</span>
                    <span class="pull-right">
                        <strong>Count:</strong>
                        <span id="sem_count_badge" class="label label-warning">0 / 0</span>
                    </span>
                </div>

                <div class="form-group">
                    <label for="sem_scan_input">Scan Barcode / Enter Single Serial (press Enter):</label>
                    <div class="input-group">
                        <input type="text" id="sem_scan_input" class="form-control" placeholder="Scan or type serial number and press Enter..." autocomplete="off">
                        <span class="input-group-btn">
                            <button type="button" id="sem_add_single_btn" class="btn btn-primary">
                                <i class="fa fa-plus"></i> Add
                            </button>
                        </span>
                    </div>
                </div>

                <div class="form-group">
                    <a href="javascript:void(0);" id="sem_toggle_bulk" class="small">
                        <i class="fa fa-paste"></i> Bulk Paste Serials (one per line or comma-separated)
                    </a>
                    <div id="sem_bulk_box" class="hide" style="margin-top: 8px;">
                        <textarea id="sem_bulk_textarea" class="form-control" rows="4" placeholder="Paste serial numbers separated by new line or comma..."></textarea>
                        <div style="margin-top: 6px;">
                            <button type="button" id="sem_bulk_append_btn" class="btn btn-xs btn-info">Append Pasted</button>
                            <button type="button" id="sem_bulk_replace_btn" class="btn btn-xs btn-default">Replace All with Pasted</button>
                        </div>
                    </div>
                </div>

                <div id="sem_error_alert" class="alert alert-danger hide" style="padding: 8px 12px; margin-bottom: 10px;"></div>

                <div class="form-group" style="margin-bottom: 0;">
                    <div class="clearfix" style="margin-bottom: 6px;">
                        <label class="pull-left">Entered Serials:</label>
                        <button type="button" id="sem_clear_all_btn" class="btn btn-xs btn-danger pull-right">Clear All</button>
                    </div>
                    <div id="sem_serial_list" style="max-height: 220px; overflow-y: auto; border: 1px solid #ddd; border-radius: 4px; padding: 8px; background: #fafafa;">
                        <span class="text-muted small">No serial numbers added yet.</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
                <button type="button" id="sem_apply_btn" class="btn btn-success">
                    <i class="fa fa-check"></i> Apply Serials
                </button>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
(function() {
    function initSerialEntryModal() {
        if (window.__serialEntryModalBound || typeof window.jQuery === 'undefined') {
            return;
        }
        window.__serialEntryModalBound = true;
        var $ = window.jQuery;

        var activeRow = null;
        var requiredQty = 0;
        var currentSerials = [];

        function getRowMultiplier(row) {
            var sel = row.find('select.sub_unit option:selected');
            if (sel.length && sel.data('multiplier')) {
                return parseFloat(sel.data('multiplier')) || 1;
            }
            return 1;
        }

        function getRowRequiredQty(row) {
            var usePageCurrency = $('input#p_decimal').length > 0;
            var qty = __read_number(row.find('.purchase_quantity'), usePageCurrency) || 0;
            return qty * getRowMultiplier(row);
        }

        if ($('#serial_entry_modal').length) {
            $('#serial_entry_modal').appendTo('body');
        }

        function parseSerialString(raw) {
            if (!raw) return [];
            return String(raw)
                .split(/[\r\n,;]+/)
                .map(function(s) { return s.trim(); })
                .filter(function(s) { return s.length > 0; });
        }

        function escapeHtml(str) {
            return $('<div>').text(str).html();
        }

        function showError(msg) {
            if (msg) {
                $('#sem_error_alert').text(msg).removeClass('hide');
            } else {
                $('#sem_error_alert').text('').addClass('hide');
            }
        }

        function updateRowBadge(row, count, qty) {
            var btn = row.find('.open_serial_entry_modal');
            if (!btn.length) return;
            var targetQty = Math.round(qty);
            btn.find('.serial_count_text').text(count + ' / ' + targetQty);
            btn.removeClass('btn-warning btn-success btn-danger');
            if (targetQty > 0 && count === targetQty) {
                btn.addClass('btn-success');
            } else if (count > targetQty && targetQty > 0) {
                btn.addClass('btn-danger');
            } else {
                btn.addClass('btn-warning');
            }
        }

        function renderModalList() {
            var count = currentSerials.length;
            var target = Math.round(requiredQty);
            var badge = $('#sem_count_badge');
            badge.text(count + ' / ' + target);
            badge.removeClass('label-warning label-success label-danger');
            if (target > 0 && count === target) {
                badge.addClass('label-success');
            } else if (count > target) {
                badge.addClass('label-danger');
            } else {
                badge.addClass('label-warning');
            }

            var container = $('#sem_serial_list');
            if (count === 0) {
                container.html('<span class="text-muted small">No serial numbers added yet.</span>');
                return;
            }

            var html = '<ol style="padding-left: 18px; margin-bottom: 0;">';
            for (var i = 0; i < currentSerials.length; i++) {
                html += '<li style="margin-bottom: 4px;">' +
                    '<span class="label label-default" style="font-size: 12px; font-weight: 500;">' + escapeHtml(currentSerials[i]) + '</span> ' +
                    '<a href="javascript:void(0);" class="text-danger sem_remove_item" data-index="' + i + '" title="Remove"><i class="fa fa-times"></i></a>' +
                    '</li>';
            }
            html += '</ol>';
            container.html(html);
        }

        function addSerials(list, replaceAll) {
            showError('');
            var working = replaceAll ? [] : currentSerials.slice();
            var seen = {};
            for (var i = 0; i < working.length; i++) {
                seen[working[i].toLowerCase()] = true;
            }

            var dupes = [];
            for (var j = 0; j < list.length; j++) {
                var s = list[j].trim();
                if (!s) continue;
                var key = s.toLowerCase();
                if (seen[key]) {
                    dupes.push(s);
                } else {
                    seen[key] = true;
                    working.push(s);
                }
            }

            currentSerials = working;
            renderModalList();

            if (dupes.length > 0) {
                showError('Skipped duplicate serial(s): ' + dupes.join(', '));
            }
        }

        $(document).on('click', '.open_serial_entry_modal', function() {
            activeRow = $(this).closest('tr');
            var productName = $(this).data('product-name') || 'Product';
            requiredQty = getRowRequiredQty(activeRow);
            var raw = activeRow.find('.serial_numbers_input').val();
            currentSerials = parseSerialString(raw);

            $('#sem_product_name').text(productName);
            $('#sem_bulk_box').addClass('hide');
            $('#sem_bulk_textarea').val('');
            $('#sem_scan_input').val('');
            showError('');
            renderModalList();

            $('#serial_entry_modal').modal('show');
        });

        $('#serial_entry_modal').on('show.bs.modal', function() {
            var zIndex = 1060 + (10 * $('.modal:visible').length);
            $(this).css('z-index', zIndex);
            setTimeout(function() {
                $('.modal-backdrop').not('.modal-stack').css('z-index', zIndex - 1).addClass('modal-stack');
            }, 0);
        });

        $('#serial_entry_modal').on('shown.bs.modal', function() {
            $('#sem_scan_input').focus();
        });

        $('#serial_entry_modal').on('hidden.bs.modal', function() {
            if ($('.modal:visible').length) {
                $('body').addClass('modal-open');
            }
        });

        $(document).on('keydown', '#sem_scan_input', function(e) {
            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault();
                var val = $(this).val().trim();
                if (val) {
                    addSerials([val], false);
                    $(this).val('').focus();
                }
            }
        });

        $(document).on('click', '#sem_add_single_btn', function() {
            var input = $('#sem_scan_input');
            var val = input.val().trim();
            if (val) {
                addSerials([val], false);
                input.val('').focus();
            }
        });

        $(document).on('click', '#sem_toggle_bulk', function() {
            $('#sem_bulk_box').toggleClass('hide');
        });

        $(document).on('click', '#sem_bulk_append_btn', function() {
            addSerials(parseSerialString($('#sem_bulk_textarea').val()), false);
            $('#sem_bulk_textarea').val('');
        });

        $(document).on('click', '#sem_bulk_replace_btn', function() {
            addSerials(parseSerialString($('#sem_bulk_textarea').val()), true);
            $('#sem_bulk_textarea').val('');
        });

        $(document).on('click', '.sem_remove_item', function() {
            var idx = parseInt($(this).data('index'), 10);
            if (!isNaN(idx)) {
                currentSerials.splice(idx, 1);
                showError('');
                renderModalList();
            }
        });

        $(document).on('click', '#sem_clear_all_btn', function() {
            currentSerials = [];
            showError('');
            renderModalList();
        });

        $(document).on('click', '#sem_apply_btn', function() {
            if (!activeRow) return;
            requiredQty = getRowRequiredQty(activeRow);
            activeRow.find('.serial_numbers_input').val(currentSerials.join('\n'));
            updateRowBadge(activeRow, currentSerials.length, requiredQty);
            $('#serial_entry_modal').modal('hide');
        });

        $(document).on('change keyup input', '.purchase_quantity', function() {
            var row = $(this).closest('tr');
            if (row.find('.open_serial_entry_modal').length) {
                var qty = getRowRequiredQty(row);
                var count = parseSerialString(row.find('.serial_numbers_input').val()).length;
                updateRowBadge(row, count, qty);
            }
        });

        $(document).on('change', 'select.sub_unit', function() {
            var row = $(this).closest('tr');
            if (row.find('.open_serial_entry_modal').length) {
                var qty = getRowRequiredQty(row);
                var count = parseSerialString(row.find('.serial_numbers_input').val()).length;
                updateRowBadge(row, count, qty);
            }
        });

        window.refreshSerialRowBadges = function(container) {
            $(container || document).find('.open_serial_entry_modal').each(function() {
                var row = $(this).closest('tr');
                var qty = getRowRequiredQty(row);
                var count = parseSerialString(row.find('.serial_numbers_input').val()).length;
                updateRowBadge(row, count, qty);
            });
        };
    }

    if (typeof window.jQuery !== 'undefined') {
        initSerialEntryModal();
    } else {
        document.addEventListener('DOMContentLoaded', initSerialEntryModal);
        window.addEventListener('load', initSerialEntryModal);
    }
})();
</script>

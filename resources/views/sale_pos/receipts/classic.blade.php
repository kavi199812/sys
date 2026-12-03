{{-- ============================================================
     S.Y.S COMPUTERS - COMMERCIAL INVOICE LAYOUT
     (SALA style commercial invoice)
============================================================ --}}
<style>
	.sys-inv, .sys-inv * { color: #000 !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
	.sys-inv { font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.35; width: 100%; }
	.sys-inv table { width: 100%; border-collapse: collapse; }
	@page { size: A4; margin: 0 8mm 8mm 8mm; }
	/* Terms + signature block eka kawadawath page dekakata kadenne naha */
	.sys-inv .si-end { break-inside: avoid; page-break-inside: avoid; padding-top: 30px; }
	.sys-inv .si-items thead { display: table-header-group; }
	.sys-inv .si-items tr { break-inside: avoid; page-break-inside: avoid; }
	@media print {
		.sys-inv { width: 186mm !important; max-width: 186mm !important; margin-left: auto !important; margin-right: auto !important; }
	}
	.sys-inv { margin-top: 0 !important; padding-top: 0 !important; }
	.sys-inv .si-banner { margin: 0 !important; padding: 0 !important; }
	.sys-inv .si-banner img { width: 75%; height: auto; display: block; margin: 0 auto; }
	.sys-inv .si-title { text-align: center; margin: 8px 0 6px; }
	.sys-inv .si-title h3 { margin: 0; font-size: 20px; letter-spacing: 1px; font-weight: 600; }
	.sys-inv .si-box { border: 1.5px solid #1b8fd0; }
	.sys-inv .si-box > tbody > tr > td { vertical-align: top; padding: 6px 10px; width: 50%; }
	.sys-inv .si-box > tbody > tr > td + td { border-left: 1.5px solid #1b8fd0; }
	.sys-inv .si-box .si-boxhead td { border-bottom: 1.5px solid #1b8fd0; font-weight: bold; font-size: 13px; }
	.sys-inv .si-kv td { padding: 1px 0; vertical-align: top; font-size: 12px; }
	.sys-inv .si-kv td.k { width: 42%; font-weight: bold; white-space: nowrap; }
	.sys-inv .si-kv td.c { width: 12px; font-weight: bold; }
	.sys-inv .si-meta { margin-top: 6px; }
	.sys-inv .si-meta td { padding: 3px 6px; vertical-align: top; font-size: 12px; }
	.sys-inv .si-meta .l { font-weight: bold; display: block; }
	.sys-inv .si-items { margin-top: 6px; }
	.sys-inv .si-items thead th { background: none !important; padding: 8px 6px; text-align: center; font-size: 13px; font-weight: bold; border: 1px solid #1b8fd0; }
	.sys-inv .si-items tbody td { background: none !important; padding: 6px; vertical-align: top; font-size: 12px; border-left: 1px solid #1b8fd0; border-right: 1px solid #1b8fd0; }
	.sys-inv .si-items tbody tr:last-child td { border-bottom: 1px solid #1b8fd0; }
	.sys-inv .si-items tbody tr.si-filler td { height: 40px; }
	.sys-inv .text-right { text-align: right; }
	.sys-inv .text-center { text-align: center; }
	.sys-inv .si-sn { font-size: 11px; display: block; margin-top: 2px; word-break: break-word; }
	.sys-inv .si-bottom > tbody > tr > td { vertical-align: top; padding-top: 6px; }
	.sys-inv .si-terms { font-size: 10px; line-height: 1.3; }
	.sys-inv .si-term { position: relative; padding-left: 16px; margin-bottom: 1px; }
	.sys-inv .si-term .n { position: absolute; left: 0; top: 0; }
	.sys-inv .si-warr { display: block; font-size: 11px; font-weight: bold; margin-top: 2px; }
	.sys-inv .si-totals td, .sys-inv .si-totals th { padding: 2px 4px; font-size: 12px; }
	.sys-inv .si-totals th { text-align: left; font-weight: bold; }
	.sys-inv .si-totals tr.si-grand th, .sys-inv .si-totals tr.si-grand td { border-top: 1.5px solid #1b8fd0; font-size: 13px; }
	.sys-inv .si-sign td { vertical-align: top; padding: 4px 6px; font-size: 12px; }
	.sys-inv .si-dots { border-bottom: 1px dotted #000; height: 26px; margin: 0 4px; }
	.sys-inv .si-sign .lbl { text-align: center; font-weight: bold; font-size: 11px; }
	.sys-inv .si-company { color: #1b8fd0 !important; font-weight: bold; font-size: 14px; }
	.sys-inv .si-warranty { border: 2px solid #1b8fd0; text-align: center; font-family: 'Times New Roman', serif; font-weight: bold; font-size: 13px; padding: 4px 6px; margin: 4px 10px; }
	.sys-inv .si-collect { font-weight: bold; font-size: 13px; }
	.sys-inv .si-cheque { font-weight: bold; font-size: 13px; margin-top: 6px; }
	.sys-inv .si-footbar { background: #1b8fd0 !important; height: 10px; margin-top: 6px; }
	.sys-inv .si-taxsum th, .sys-inv .si-taxsum td { border: 1px solid #999; padding: 2px 4px; text-align: center; }
</style>

@php
	// Purchaser address - customer_info eken customer name eka ain karala address eka witharak gannawa
	$si_cust_name = $receipt_details->customer_name ?? '';
	$si_cust_addr = '';
	if (!empty($receipt_details->customer_info)) {
		$si_parts = preg_split('/<br\s*\/?>/i', $receipt_details->customer_info);
		$si_parts = array_filter(array_map('trim', $si_parts), function ($p) use ($si_cust_name) {
			return $p !== '' && strip_tags($p) !== $si_cust_name;
		});
		$si_cust_addr = implode('<br>', $si_parts);
		if (empty($si_cust_name)) {
			$si_cust_name = strip_tags(array_shift($si_parts) ?? '');
			$si_cust_addr = implode('<br>', $si_parts);
		}
	}

	// Payment term - payment methods
	$si_pay_methods = [];
	if (!empty($receipt_details->payments)) {
		foreach ($receipt_details->payments as $si_p) {
			if (!empty($si_p['method'])) { $si_pay_methods[] = $si_p['method']; }
		}
	}
	$si_pay_methods = array_unique($si_pay_methods);

	$si_has_disc_price = !empty($receipt_details->discounted_unit_price_label);
	$si_has_item_disc = !empty($receipt_details->item_discount_label);
	$si_cols = 5 + ($si_has_disc_price ? 1 : 0) + ($si_has_item_disc ? 1 : 0);
@endphp

<div class="sys-inv">

	{{-- ================= HEADER BANNER ================= --}}
	<div class="si-banner">
		<img src="https://sys-computers.netspace.dev/uploads/img/1795250237_SY2%20SYS%20Computers%20Distributor%20Banner.webp" alt="S.Y.S Computers">
	</div>

	<div class="si-title">
		<h3>{!! !empty($receipt_details->invoice_heading) ? $receipt_details->invoice_heading : 'COMMERCIAL INVOICE' !!}</h3>
	</div>

	{{-- ================= SUPPLIER / PURCHASER BOX ================= --}}
	<table class="si-box">
		<tbody>
			<tr class="si-boxhead">
				<td>DATE OF INVOICE &nbsp;&nbsp;&nbsp; <span style="font-weight:normal;">{{ $receipt_details->invoice_date }}</span></td>
				<td>INVOICE NO: &nbsp;&nbsp;&nbsp; <span style="font-weight:normal;">{{ $receipt_details->invoice_no }}</span></td>
			</tr>
			<tr>
				<td>
					<table class="si-kv">
						<tr><td class="k">SUPPLIER'S NAME</td><td class="c">:</td><td><b>{{ $receipt_details->display_name ?? '' }}</b></td></tr>
						<tr><td class="k">ADDRESS</td><td class="c">:</td><td>{!! $receipt_details->address ?? '' !!}</td></tr>
						<tr><td class="k">TELEPHONE NO</td><td class="c">:</td><td>{!! $receipt_details->contact ?? '' !!}</td></tr>
						@if(!empty($receipt_details->website))
							<tr><td class="k">WEBSITE</td><td class="c">:</td><td>{{ $receipt_details->website }}</td></tr>
						@endif
					</table>
				</td>
				<td>
					<table class="si-kv">
						<tr><td class="k">PURCHASER'S NAME</td><td class="c">:</td><td><b>{{ $si_cust_name }}</b></td></tr>
						<tr><td class="k">ADDRESS</td><td class="c">:</td><td>{!! $si_cust_addr !!}</td></tr>
						<tr><td class="k">TELEPHONE NO</td><td class="c">:</td><td>{{ $receipt_details->customer_mobile ?? '' }}</td></tr>
						@if(!empty($receipt_details->client_id_label))
							<tr><td class="k">{{ $receipt_details->client_id_label }}</td><td class="c">:</td><td>{{ $receipt_details->client_id }}</td></tr>
						@endif
					</table>
					@if(!empty($receipt_details->customer_custom_fields))
						<div style="margin-top:2px;">{!! $receipt_details->customer_custom_fields !!}</div>
					@endif
				</td>
			</tr>
		</tbody>
	</table>

	{{-- ================= META STRIP ================= --}}
	<table class="si-meta">
		<tr>
			<td style="width:22%;"><span class="l">Date of Supply:</span>{{ $receipt_details->invoice_date }}</td>
			<td style="width:18%;"></td>
			<td style="width:20%;"></td>
			<td style="width:18%;"><span class="l">Place of Supply:</span>{{ $receipt_details->location_name ?? '' }}</td>
			<td style="width:22%;"></td>
		</tr>
		<tr>
			<td><span class="l">Sales Rep</span>{{ $receipt_details->sales_person ?? '' }}</td>
			<td><span class="l">Due Date</span>{{ $receipt_details->due_date ?? '' }}</td>
			<td><span class="l">Payment Term</span>{{ implode(', ', $si_pay_methods) }}</td>
			<td><span class="l">P.O No</span></td>
			<td><span class="l">Payment Reference</span>{{ $receipt_details->invoice_no }}</td>
		</tr>
		@if(!empty($receipt_details->sell_custom_field_1_value) || !empty($receipt_details->sell_custom_field_2_value) || !empty($receipt_details->sell_custom_field_3_value) || !empty($receipt_details->sell_custom_field_4_value) || !empty($receipt_details->types_of_service) || !empty($receipt_details->table) || !empty($receipt_details->service_staff) || !empty($receipt_details->commission_agent))
		<tr>
			<td colspan="5">
				@if(!empty($receipt_details->types_of_service))<b>{!! $receipt_details->types_of_service_label !!}:</b> {{ $receipt_details->types_of_service }} &nbsp; @endif
				@if(!empty($receipt_details->table))<b>{!! $receipt_details->table_label !!}</b> {{ $receipt_details->table }} &nbsp; @endif
				@if(!empty($receipt_details->service_staff))<b>{!! $receipt_details->service_staff_label !!}</b> {{ $receipt_details->service_staff }} &nbsp; @endif
				@if(!empty($receipt_details->commission_agent))<b>{{ $receipt_details->commission_agent_label }}</b> {{ $receipt_details->commission_agent }} &nbsp; @endif
				@for($i = 1; $i <= 4; $i++)
					@php $si_cf_v = 'sell_custom_field_' . $i . '_value'; $si_cf_l = 'sell_custom_field_' . $i . '_label'; @endphp
					@if(!empty($receipt_details->$si_cf_v))<b>{{ $receipt_details->$si_cf_l }}:</b> {!! $receipt_details->$si_cf_v !!} &nbsp; @endif
				@endfor
			</td>
		</tr>
		@endif
	</table>

	@includeIf('sale_pos.receipts.partial.common_repair_invoice')

	{{-- ================= ITEMS TABLE ================= --}}
	<table class="si-items">
		<thead>
			<tr>
				<th style="width:7%;">Item</th>
				<th>Description of Goods and Services</th>
				<th style="width:11%;">Quantity</th>
				<th style="width:13%;">Unit Price</th>
				@if($si_has_disc_price)
					<th style="width:11%;">{{ $receipt_details->discounted_unit_price_label }}</th>
				@endif
				@if($si_has_item_disc)
					<th style="width:10%;">{{ $receipt_details->item_discount_label }}</th>
				@endif
				<th style="width:16%;">Amount Excluding VAT (Rs)</th>
			</tr>
		</thead>
		<tbody>
			@forelse($receipt_details->lines as $line)
				<tr>
					<td class="text-center">{{ $loop->iteration }}</td>
					<td>
						@if(!empty($line['image']))
							<img src="{{ $line['image'] }}" alt="Image" width="40" style="float:left; margin-right:6px;">
						@endif
						@if(!empty($line['sub_sku']))[{{ $line['sub_sku'] }}] @endif
						{{ $line['name'] }} {{ $line['product_variation'] }} {{ $line['variation'] }}
						@if(!empty($line['brand'])), {{ $line['brand'] }} @endif
						@if(!empty($line['cat_code'])), {{ $line['cat_code'] }} @endif
						@if(!empty($line['product_custom_fields'])), {{ $line['product_custom_fields'] }} @endif
						@if(!empty($line['product_description']))
							<small>{!! $line['product_description'] !!}</small>
						@endif
						@if(empty($line['warranty_name']))
							<span class="si-warr">One Year Warranty.</span>
						@endif
						@if(!empty($line['sell_line_note']))
							<span class="si-sn">{!! $line['sell_line_note'] !!}</span>
						@endif
						@if(!empty($line['serial_numbers']))
							<span class="si-sn"><strong>{{ $line['serial_numbers_label'] ?? 'Serial Numbers' }}:</strong> {{ $line['serial_numbers'] }}</span>
						@endif
						@if(!empty($line['lot_number']))<br>{{ $line['lot_number_label'] }}: {{ $line['lot_number'] }} @endif
						@if(!empty($line['product_expiry'])), {{ $line['product_expiry_label'] }}: {{ $line['product_expiry'] }} @endif
						@if(!empty($line['warranty_name']))<br><small>{{ $line['warranty_name'] }}</small>@endif
						@if(!empty($line['warranty_exp_date']))<small> - {{ @format_date($line['warranty_exp_date']) }}</small>@endif
						@if(!empty($line['warranty_description']))<small> {{ $line['warranty_description'] ?? '' }}</small>@endif
						@if($receipt_details->show_base_unit_details && $line['quantity'] && $line['base_unit_multiplier'] !== 1)
							<br><small>
								1 {{ $line['units'] }} = {{ $line['base_unit_multiplier'] }} {{ $line['base_unit_name'] }}<br>
								{{ $line['base_unit_price'] }} x {{ $line['orig_quantity'] }} = {{ $line['line_total'] }}
							</small>
						@endif
					</td>
					<td class="text-right">
						{{ $line['quantity'] }} {{ $line['units'] }}
						@if($receipt_details->show_base_unit_details && $line['quantity'] && $line['base_unit_multiplier'] !== 1)
							<br><small>{{ $line['quantity'] }} x {{ $line['base_unit_multiplier'] }} = {{ $line['orig_quantity'] }} {{ $line['base_unit_name'] }}</small>
						@endif
					</td>
					<td class="text-right">{{ $line['unit_price_before_discount'] }}</td>
					@if($si_has_disc_price)
						<td class="text-right">{{ $line['unit_price_inc_tax'] }}</td>
					@endif
					@if($si_has_item_disc)
						<td class="text-right">
							{{ $line['total_line_discount'] ?? '0.00' }}
							@if(!empty($line['line_discount_percent'])) ({{ $line['line_discount_percent'] }}%) @endif
						</td>
					@endif
					<td class="text-right">{{ $line['line_total'] }}</td>
				</tr>
				@if(!empty($line['modifiers']))
					@foreach($line['modifiers'] as $modifier)
						<tr>
							<td></td>
							<td>
								{{ $modifier['name'] }} {{ $modifier['variation'] }}
								@if(!empty($modifier['sub_sku'])), {{ $modifier['sub_sku'] }} @endif
								@if(!empty($modifier['cat_code'])), {{ $modifier['cat_code'] }} @endif
								@if(!empty($modifier['sell_line_note']))({!! $modifier['sell_line_note'] !!}) @endif
							</td>
							<td class="text-right">{{ $modifier['quantity'] }} {{ $modifier['units'] }}</td>
							<td class="text-right">{{ $modifier['unit_price_inc_tax'] }}</td>
							@if($si_has_disc_price)
								<td class="text-right">{{ $modifier['unit_price_exc_tax'] }}</td>
							@endif
							@if($si_has_item_disc)
								<td class="text-right">0.00</td>
							@endif
							<td class="text-right">{{ $modifier['line_total'] }}</td>
						</tr>
					@endforeach
				@endif
			@empty
				<tr><td colspan="{{ $si_cols }}">&nbsp;</td></tr>
			@endforelse
			<tr class="si-filler">
				@for($i = 0; $i < $si_cols; $i++)<td></td>@endfor
			</tr>
		</tbody>
	</table>

	{{-- ================= TERMS + TOTALS ================= --}}
	<table class="si-bottom">
		<tr>
			<td style="width:60%;"></td>
			<td style="width:40%;">
				<table class="si-totals">
					@if(!empty($receipt_details->total_quantity_label))
						<tr><th>{!! $receipt_details->total_quantity_label !!}</th><td class="text-right">{{ $receipt_details->total_quantity }}</td></tr>
					@endif
					<tr><th>Total Value of Supply</th><td class="text-right">{{ $receipt_details->subtotal }}</td></tr>
					@if(!empty($receipt_details->total_line_discount))
						<tr><th>{!! $receipt_details->line_discount_label !!}</th><td class="text-right">(-) {{ $receipt_details->total_line_discount }}</td></tr>
					@endif
					@if(!empty($receipt_details->discount))
						<tr><th>{!! $receipt_details->discount_label !!}</th><td class="text-right">(-) {{ $receipt_details->discount }}</td></tr>
					@endif
					@if(!empty($receipt_details->reward_point_label))
						<tr><th>{!! $receipt_details->reward_point_label !!}</th><td class="text-right">(-) {{ $receipt_details->reward_point_amount }}</td></tr>
					@endif
					@if(!empty($receipt_details->shipping_charges))
						<tr><th>{!! $receipt_details->shipping_charges_label !!}</th><td class="text-right">(+) {{ $receipt_details->shipping_charges }}</td></tr>
					@endif
					@if(!empty($receipt_details->packing_charge))
						<tr><th>{!! $receipt_details->packing_charge_label !!}</th><td class="text-right">(+) {{ $receipt_details->packing_charge }}</td></tr>
					@endif
					@if(!empty($receipt_details->additional_expenses))
						@foreach($receipt_details->additional_expenses as $key => $val)
							<tr><th>{{ $key }}</th><td class="text-right">(+) {{ $val }}</td></tr>
						@endforeach
					@endif
					<tr><th>VAT</th><td class="text-right">{{ !empty($receipt_details->tax) ? '(+) ' . $receipt_details->tax : '0.00' }}</td></tr>
					@if($receipt_details->round_off_amount > 0)
						<tr><th>{!! $receipt_details->round_off_label !!}</th><td class="text-right">{{ $receipt_details->round_off }}</td></tr>
					@endif
					<tr class="si-grand">
						<th>Total Amount Including VAT</th>
						<td class="text-right"><b>{{ $receipt_details->total }}</b></td>
					</tr>
					@if(!empty($receipt_details->total_in_words))
						<tr><td colspan="2" class="text-right"><small>({{ $receipt_details->total_in_words }})</small></td></tr>
					@endif
					@if(!empty($receipt_details->total_paid))
						<tr><th>{!! $receipt_details->total_paid_label !!}</th><td class="text-right">{{ $receipt_details->total_paid }}</td></tr>
					@endif
					@if(!empty($receipt_details->total_due) && !empty($receipt_details->total_due_label))
						<tr><th>{!! $receipt_details->total_due_label !!}</th><td class="text-right">{{ $receipt_details->total_due }}</td></tr>
					@endif
					@if(!empty($receipt_details->all_due))
						<tr><th>{!! $receipt_details->all_bal_label !!}</th><td class="text-right">{{ $receipt_details->all_due }}</td></tr>
					@endif
				</table>

				@if(empty($receipt_details->hide_price) && !empty($receipt_details->tax_summary_label) && !empty($receipt_details->taxes))
					<table class="si-taxsum" style="margin-top:6px;">
						<tr><th colspan="2">{{ $receipt_details->tax_summary_label }}</th></tr>
						@foreach($receipt_details->taxes as $key => $val)
							<tr><td><b>{{ $key }}</b></td><td>{{ $val }}</td></tr>
						@endforeach
					</table>
				@endif
			</td>
		</tr>
	</table>

	@if(!empty($receipt_details->additional_notes))
		<p style="margin:6px 0 0;">{!! nl2br($receipt_details->additional_notes) !!}</p>
	@endif

	{{-- ===== BOTTOM BLOCK: terms + signatures (page dekakata kadenne naha) ===== --}}
	<div class="si-end">

	{{-- ================= TERMS & CONDITIONS (separate row) ================= --}}
	<div class="si-terms" style="margin-top:8px; padding-bottom:20px;">
		<div class="si-term"><span class="n">1.</span>No warranty for toners,ink cartridges &amp; printer heads.</div>
		<div class="si-term"><span class="n">2.</span>Only 06 months warranty for accessories. (Accessories include : Power Adapter, Cable, Wireless Antenna, Splitter and Any inside battery in WIFI/MIFI Routers ( HOTSPOT - Ex:- )</div>
		<div class="si-term"><span class="n">3.</span>Warranty covers only manufacture's defects, Damage or defects due to other causes such as negligence, misuse, improper operation, power fluctuation, lightening or other natural disaster, sabotage or accident, etc are NOT included under this warranty. Repairs or replacements necessitated by such causes not covered by the warranty are subject to charges for labour, time and material.</div>
		<div class="si-term"><span class="n">4.</span>Goods once sold are not returnable under any circumstances.</div>
		<div class="si-term"><span class="n">5.</span>The Company reserves the right to charge an interest of 3% per month on accounts not settled after the due date.</div>
		<div class="si-term"><span class="n">6.</span><b>Goods will not be delivered.</b></div>
		<div class="si-term"><span class="n">7.</span><b>Repair items will be collected by us and returned after repairs.(only for Dealers)</b></div>
	</div>

	{{-- ================= SIGNATURES ================= --}}
	<table class="si-sign" style="margin-top:10px;">
		<tr>
			<td style="width:36%;">
				<div class="si-company">for {{ $receipt_details->display_name ?? '' }}</div>
				<table style="margin-top:6px;">
					<tr>
						<td style="width:50%;"><div class="si-dots"></div><div class="lbl">(Prepared by)</div></td>
						<td style="width:50%;"><div class="si-dots"></div><div class="lbl">(Checked by)</div></td>
					</tr>
					<tr>
						<td><div class="si-dots"></div><div class="lbl">(Authorised signature)</div></td>
						<td></td>
					</tr>
				</table>
			</td>
			<td style="width:26%;" class="text-center">
				<div class="si-cheque" style="margin-top:0;">Cheque No:</div>
				<div class="si-warranty">PRODUCE INVOICE FOR<br>WARRANTY CLAIMS</div>
				<div class="si-dots" style="margin:10px 20px 0;"></div>
				<div class="lbl">(Issued by)</div>
			</td>
			<td style="width:38%;">
				<div class="si-collect">Goods Collected In Good Order &amp; Condition From: {!! strip_tags($receipt_details->address ?? '', '<br>') !!}</div>
				<div class="si-dots" style="margin-top:8px;"></div>
				<div class="lbl">(Signature of the recipient with)<br>Rubber Stamp</div>
				<div style="margin-top:6px;"><b>Name :</b> ............................................................</div>
				<div style="margin-top:4px;"><b>I.D. No :</b> ............................ <b>Date :</b> ......./......./.........</div>
			</td>
		</tr>
	</table>

	<div class="si-cheque">
		All Cheques to be drawn in favour of " {{ strtoupper($receipt_details->display_name ?? '') }} ":<br>
		and crossed "ACCOUNT PAYEE ONLY"
	</div>

	{{-- ================= FOOTER / BARCODE ================= --}}
	@if(!empty($receipt_details->footer_text) || $receipt_details->show_barcode || $receipt_details->show_qr_code)
		<table style="margin-top:6px;">
			<tr>
				@if(!empty($receipt_details->footer_text))
					<td style="vertical-align:top;">{!! $receipt_details->footer_text !!}</td>
				@endif
				@if($receipt_details->show_barcode || $receipt_details->show_qr_code)
					<td style="width:30%; text-align:center; vertical-align:top;">
						@if($receipt_details->show_barcode)
							<img style="display:block; margin:0 auto;" src="data:image/png;base64,{{ DNS1D::getBarcodePNG($receipt_details->invoice_no, 'C128', 2, 30, array(39, 48, 54), true) }}">
						@endif
						@if($receipt_details->show_qr_code && !empty($receipt_details->qr_code_text))
							<img style="display:block; margin:5px auto 0;" src="data:image/png;base64,{{ DNS2D::getBarcodePNG($receipt_details->qr_code_text, 'QRCODE', 3, 3, [39, 48, 54]) }}">
						@endif
					</td>
				@endif
			</tr>
		</table>
	@endif

	<div class="si-footbar"></div>
	</div>{{-- /si-end --}}
</div>
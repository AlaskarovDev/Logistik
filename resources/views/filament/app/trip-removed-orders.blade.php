@if ($rows->isEmpty())
    <p style="opacity:.7">{{ __('Bu qrupdan heç bir sifariş çıxarılmayıb.') }}</p>
@else
    <div style="overflow-x:auto">
        <table style="width:100%;border-collapse:collapse;font-size:13px">
            <thead>
            <tr style="text-align:left;opacity:.7;font-size:11px;text-transform:uppercase">
                <th style="padding:6px">{{ __('Tarix') }}</th>
                <th style="padding:6px">{{ __('Sənəd №') }}</th>
                <th style="padding:6px">{{ __('Təhvil-təslim sənədi №') }}</th>
                <th style="padding:6px">{{ __('Müştəri') }}</th>
                <th style="padding:6px">{{ __('Qrup statusu') }}</th>
                <th style="padding:6px">{{ __('Çıxaran') }}</th>
                <th style="padding:6px">{{ __('Səbəb') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($rows as $row)
                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                    <td style="padding:6px;white-space:nowrap">{{ $row->created_at?->format('d.m.Y H:i') }}</td>
                    <td style="padding:6px;font-family:ui-monospace,monospace">{{ $row->order_number }}@if ($row->order_type === 'return') <span style="color:#d97706">({{ __('qaytarma') }})</span>@endif</td>
                    <td style="padding:6px;font-family:ui-monospace,monospace">{{ $row->waybill_no ?? '—' }}</td>
                    <td style="padding:6px">{{ $row->customer_name }}</td>
                    <td style="padding:6px">{{ \App\Enums\TripStatus::tryFrom($row->trip_status)?->getLabel() ?? $row->trip_status }}</td>
                    <td style="padding:6px">{{ $row->remover?->name ?? '—' }}</td>
                    <td style="padding:6px">{{ $row->note ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

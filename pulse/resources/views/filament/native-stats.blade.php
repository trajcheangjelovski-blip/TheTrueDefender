<div class="fi-ta-content" style="padding:4px 2px">
    @php $stats = $creative->stats->sortByDesc('impressions'); @endphp
    @if($stats->isEmpty())
        <p style="color:var(--gray-400,#9ca3af);font-size:.9rem">No impressions recorded yet.</p>
    @else
        <table style="width:100%;border-collapse:collapse;font-size:.88rem">
            <thead>
                <tr style="text-align:left;border-bottom:1px solid rgba(127,127,127,.25)">
                    <th style="padding:6px 8px">Placement</th>
                    <th style="padding:6px 8px;text-align:right">Impressions</th>
                    <th style="padding:6px 8px;text-align:right">Clicks</th>
                    <th style="padding:6px 8px;text-align:right">CTR</th>
                </tr>
            </thead>
            <tbody>
                @foreach($stats as $s)
                    <tr style="border-bottom:1px solid rgba(127,127,127,.12)">
                        <td style="padding:6px 8px;font-family:monospace">{{ $s->placement }}</td>
                        <td style="padding:6px 8px;text-align:right">{{ number_format($s->impressions) }}</td>
                        <td style="padding:6px 8px;text-align:right">{{ number_format($s->clicks) }}</td>
                        <td style="padding:6px 8px;text-align:right">{{ $s->ctr() }}%</td>
                    </tr>
                @endforeach
                <tr style="font-weight:700;border-top:2px solid rgba(127,127,127,.3)">
                    <td style="padding:6px 8px">Total</td>
                    <td style="padding:6px 8px;text-align:right">{{ number_format($creative->impressions) }}</td>
                    <td style="padding:6px 8px;text-align:right">{{ number_format($creative->clicks) }}</td>
                    <td style="padding:6px 8px;text-align:right">{{ $creative->ctr() }}%</td>
                </tr>
            </tbody>
        </table>
    @endif
</div>

{{-- STEP 19 Part D: monthly waste bank statement (mPDF). Amounts are decimal strings; ৳ = BDT. --}}
<style>
  body { font-family: dejavusans; font-size: 9pt; color: #1f2937; }
  h1 { font-size: 15pt; color: #1F4A2E; margin: 0; }
  h2 { font-size: 11pt; color: #1F4A2E; margin: 14pt 0 4pt; }
  .muted { color: #6b7280; }
  table.grid { width: 100%; border-collapse: collapse; }
  table.grid th { background: #eef4ec; color: #1F4A2E; text-align: left; padding: 4pt; font-size: 8pt; border-bottom: 1px solid #c9d8c4; }
  table.grid td { padding: 3.5pt 4pt; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  .num, table.grid th.num { text-align: right; white-space: nowrap; }
  .box { border: 1px solid #c9d8c4; background: #f7faf6; padding: 6pt; }
  .big { font-size: 13pt; font-weight: bold; color: #1F4A2E; }
</style>

<table width="100%"><tr>
  <td width="40">
    <svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" viewBox="0 0 48 48"><path d="M24 23C17 18 17 9 24 3c7 6 7 15 0 20z" fill="#1F4A2E"/><path d="M24 23C17 18 17 9 24 3c7 6 7 15 0 20z" fill="#22A045" transform="rotate(120 24 25)"/><path d="M24 23C17 18 17 9 24 3c7 6 7 15 0 20z" fill="#8FB07A" transform="rotate(240 24 25)"/><circle cx="24" cy="25" r="2.4" fill="#F4F2EA"/></svg>
  </td>
  <td><h1>EcoCycle</h1><div class="muted">Waste bank statement · ওয়েস্ট ব্যাংক বিবরণী</div></td>
  <td align="right" class="muted">{{ $month }}<br>Created {{ $created }} (Dhaka)</td>
</tr></table>

<table width="100%" style="margin-top:10pt"><tr>
  <td width="55%" class="box">
    <div class="muted">Account holder</div>
    <div class="big">{{ $bank->user?->name }}</div>
    <div>Account {{ $bank->account_code }}</div>
  </td>
  <td width="3%"></td>
  <td class="box">
    <table width="100%">
      <tr><td>Opening balance</td><td class="num">৳ {{ $d['opening'] }}</td></tr>
      <tr><td>Money in</td><td class="num">+ ৳ {{ $d['in'] }}</td></tr>
      <tr><td>Money out</td><td class="num">− ৳ {{ $d['out'] }}</td></tr>
      <tr><td><b>Closing balance</b></td><td class="num"><b>৳ {{ $d['closing'] }}</b></td></tr>
      <tr><td class="muted">On hold (open payouts, last day)</td><td class="num muted">৳ {{ $d['held'] }}</td></tr>
    </table>
  </td>
</tr></table>

<h2>Entries</h2>
@if (count($d['rows']) === 0)
  <p class="muted">No entries this month.</p>
@else
<table class="grid">
  <thead><tr><th>Date</th><th>Type</th><th>Code</th><th>Materials / center</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th></tr></thead>
  <tbody>
  @foreach (array_reverse($d['rows']) as $r)
    <tr>
      <td>{{ \Carbon\CarbonImmutable::parse($r['date'])->setTimezone($tz)->format('j M, H:i') }}</td>
      <td>{{ $r['type_label'] }}@if ($r['status'] === 'reversed') <span class="muted">(reversed)</span>@endif</td>
      <td>{{ $r['code'] }}</td>
      <td>{{ $r['materials'] }}@if ($r['center'])<br><span class="muted">{{ $r['center'] }}</span>@endif</td>
      <td class="num">{{ $r['amount_in'] ? '৳ '.$r['amount_in'] : '' }}</td>
      <td class="num">{{ $r['amount_out'] ? '৳ '.$r['amount_out'] : '' }}</td>
      <td class="num">৳ {{ $r['balance_after'] }}</td>
    </tr>
  @endforeach
  </tbody>
  <tfoot><tr><td colspan="4"><b>Total</b></td><td class="num"><b>৳ {{ $d['in'] }}</b></td><td class="num"><b>৳ {{ $d['out'] }}</b></td><td></td></tr></tfoot>
</table>
@endif

<h2>Open payout requests on the last day</h2>
@if (count($d['open_requests']) === 0)
  <p class="muted">None.</p>
@else
<table class="grid"><thead><tr><th>Code</th><th>Method</th><th class="num">Amount</th></tr></thead><tbody>
  @foreach ($d['open_requests'] as $o)<tr><td>{{ $o['code'] }}</td><td>{{ $o['method'] }}</td><td class="num">৳ {{ $o['amount'] }}</td></tr>@endforeach
</tbody></table>
@endif

<h2>Recycled this month (accepted kg)</h2>
@if (count($d['kg']) === 0)
  <p class="muted">Nothing recycled this month.</p>
@else
<table class="grid"><thead><tr><th>Material</th><th>Grade</th><th class="num">kg</th></tr></thead><tbody>
  @foreach ($d['kg'] as $k)<tr><td>{{ $k['material'] }}</td><td>{{ $k['grade'] }}</td><td class="num">{{ $k['kg'] }}</td></tr>@endforeach
</tbody></table>
@endif

<h2>Points</h2>
<p>Points earned this month: <b>{{ $d['points'] }}</b>. Points are not money and cannot be changed into BDT.</p>

<p class="muted" style="margin-top:14pt;font-size:8pt">Amounts in Bangladeshi taka (৳ = BDT). Opening balance + money in − money out = closing balance.
Corrections made after this month appear on the statement of the month they were made in. Questions: contact EcoCycle.</p>

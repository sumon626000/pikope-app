<?php
declare(strict_types=1);

namespace App;

final class AdminFinance
{
    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function card(string $label, mixed $value, string $unit = ''): void
    {
        echo '<div class="stat"><b>', self::e(number_format((float) $value, $unit === 'BDT' ? 2 : 0)), '</b><span>',
            self::e(trim($label . ' ' . $unit)), '</span></div>';
    }

    public static function render(string $csrf, string $base, array $period, array $range): void
    {
        $data = Db::transaction(static fn (): array => Finance::summary($range));
        $query = http_build_query(['period'=>$period['period'],'from'=>$period['from'],'to'=>$period['to']]);
        echo '<p>All dates use Bangladesh time. Successful payments require a matching coin credit. Amounts below come from recorded transactions.</p>',
            '<div class="filters">';
        foreach (['all'=>'All time','today'=>'Today','7days'=>'Last 7 days','month'=>'This month','lastmonth'=>'Last month'] as $key=>$label) {
            echo '<a href="',self::e($base),'/admin/finance?period=',$key,'">',$label,'</a>';
        }
        echo '</div><form method="get" action="',self::e($base),'/admin/finance" class="filters">',
            '<input type="hidden" name="period" value="custom">',
            '<label>From<input type="date" name="from" required value="',self::e($period['from']),'"></label>',
            '<label>To (inclusive)<input type="date" name="to" required value="',self::e($period['to']),'"></label><button>Show report</button></form>',
            '<h2>',self::e($period['from']),' to ',self::e($period['to']),'</h2><div class="stats">';
        self::card('Deposits received', $data['deposits']['bdt'], 'BDT');
        self::card('Successful deposits', $data['deposits']['count']);
        self::card('Deposit coins credited (including pack bonus)', $data['deposits']['coins'], 'Piko');
        self::card('Recorded pack bonus included above', $data['deposits']['deposit_bonus'], 'Piko');
        self::card('Crypto deposit value (BDT equivalent, separate)', $data['deposits']['crypto_bdt'], 'BDT');
        self::card('Redeem requests submitted', $data['requests']['bdt'], 'BDT');
        self::card('Redeem requests count', $data['requests']['count']);
        self::card('Redeem paid in period', $data['paid']['bdt'], 'BDT');
        self::card('Paid transactions', $data['paid']['count']);
        self::card('Recorded gateway fees', (int) $data['expenses']['fees']/100, 'BDT');
        self::card('Recorded other expenses', (int) $data['expenses']['costs']/100, 'BDT');
        $cash = (int) $data['deposits']['bdt']*100 - (int) $data['paid']['bdt']*100
            - (int) $data['expenses']['fees'] - (int) $data['expenses']['costs'];
        self::card('Net recorded BDT cash flow', $cash/100, 'BDT');
        echo '</div><p><a href="#deposits">Deposit transactions</a> · <a href="#paid">Paid transactions</a> · <a href="#redeems">Redeem requests</a> · <a href="#bonuses">Coin grants</a> · <a href="#audit">Partner activity</a></p>',
            '<h2>Current status of requests submitted in this period</h2><div class="stats">';
        $requestStatuses = array_column($data['redeemBreakdown'], null, 'state');
        foreach (['pending'=>'Pending', 'approved'=>'Approved / unpaid', 'paid'=>'Paid', 'rejected'=>'Rejected / refunded', 'cancelled'=>'Cancelled / refunded'] as $status=>$label) {
            self::card($label, $requestStatuses[$status]['bdt'] ?? 0, 'BDT');
            self::card($label . ' count', $requestStatuses[$status]['count'] ?? 0);
        }
        echo '</div><p class="hint">Cash flow = recorded BDT deposits minus paid redeems and recorded fees/expenses. It is not a profit calculation or bank balance. Gateway fees must be entered below. Crypto equivalents are excluded from BDT cash flow.</p>',
            '<p class="hint">Manual deposit pack bonus is unavailable for ',(int) $data['deposits']['unknown_bonus'],' payment(s) in this period. Their full coin credit is included. Approved manual payments depend on operator verification.</p>',
            '<section class="section"><h2>Current balances and outstanding redeems</h2><p>Live totals across all dates. Redeemable coins are included within main coins.</p><div class="stats">';
        self::card('Main coins held', $data['balances']['main'], 'Piko');
        self::card('Available redeem coins held', $data['balances']['redeemable'], 'Piko');
        $outstanding = array_column($data['outstanding'], null, 'status');
        foreach (['pending'=>'Pending review', 'approved'=>'Approved, payment outstanding'] as $key=>$label) {
            self::card($label, $outstanding[$key]['bdt'] ?? 0, 'BDT');
            self::card($label . ' requests', $outstanding[$key]['count'] ?? 0);
        }
        echo '</div><p>Legacy approvals have no payment proof and remain outstanding until explicitly marked paid. ',
            '<a href="',self::e($base),'/admin/redeems?status=approved">Review approved requests</a></p></section>',
            '<section class="section"><h2>Bonus and admin credits in selected period</h2><div class="stats">';
        foreach ($data['bonuses'] as $bonus) self::card($bonus['category'], $bonus['coins'], 'Piko');
        if (!$data['bonuses']) echo '<p>No bonus or admin grants in this period.</p>';
        echo '</div><p class="hint">Admin grants and bonuses are coin issuance, not received deposits. Transfers, refund credits and game prizes are excluded from these grant totals.</p></section>';

        echo '<section class="section"><h2>Daily activity (Bangladesh dates)</h2><div class="table-scroll"><table><tr><th>Date<th>BDT deposits<th>Piko credited<th>Paid BDT<th>Costs BDT<th>Net cash flow BDT</tr>';
        foreach (Finance::daily($range) as $day=>$daily) {
            echo '<tr><td>',self::e($day),'<td>',self::e($daily['deposit_bdt']),'<td>',self::e($daily['deposit_coins']),
                '<td>',self::e($daily['paid_bdt']),'<td>',self::e(number_format($daily['cost_cents']/100,2)),
                '<td>',self::e(number_format($daily['deposit_bdt']-$daily['paid_bdt']-$daily['cost_cents']/100,2)),'</tr>';
        }
        echo '</table></div><p>Dates with no activity are omitted.</p></section>',
            '<section class="section"><h2>Deposit reconciliation (all dates)</h2>';
        $anomalies = Finance::reconciliation();
        if (!$anomalies) {
            echo '<p>No missing, duplicate or mismatched coin-credit records found for confirmed deposits.</p>';
        } else {
            echo '<p>Review these confirmed deposits. First 100 exceptions shown. Totals may need reconciliation.</p><div class="table-scroll"><table><tr><th>Source<th>Payment ID<th>User<th>Expected coins<th>Ledger entries<th>Actual coins</tr>';
            foreach ($anomalies as $row) {
                echo '<tr>';
                foreach ($row as $value) echo '<td>',self::e($value),'</td>';
                echo '</tr>';
            }
            echo '</table></div>';
        }
        $references = Finance::duplicateReferences();
        if ($references) {
            echo '<h3>Possible duplicate payment references</h3><p>Review these references across payment channels. Totals retain the recorded transactions until the discrepancy is resolved.</p><div class="table-scroll"><table><tr><th>Reference<th>Payments<th>Records</tr>';
            foreach ($references as $reference) {
                echo '<tr><td>',self::e($reference['reference']),'<td>',self::e($reference['payments']),'<td>',self::e($reference['records']),'</tr>';
            }
            echo '</table></div>';
        }
        echo '</section>';
        echo '<section class="section"><h2>Record gateway fee or expense</h2><form method="post" action="',self::e($base),'/admin/finance/expense">',
            '<input type="hidden" name="csrf" value="',self::e($csrf),'">',
            '<input type="hidden" name="request_key" value="',bin2hex(random_bytes(16)),'">',
            '<div class="grid"><label>Amount (BDT)<input name="amount" type="number" min="0.01" max="999999999.99" step="0.01" required></label>',
            '<label>Category<select name="category"><option value="gateway_fee">Gateway fee</option><option value="expense">Other expense</option></select></label>',
            '<label>Transaction / receipt reference<input name="reference" maxlength="120"></label>',
            '<label>Description<input name="note" maxlength="255" required></label></div><button>Record expense</button></form>',
            '<p>Expenses use the time recorded here. Correct an error by voiding with a reason. The original record is retained.</p></section>';

        foreach (['deposits'=>'Successful deposit details','redeems'=>'Redeem requests submitted in period',
            'paid'=>'Paid redeem details','bonuses'=>'Bonus and admin coin history','expenses'=>'Fees and expenses',
            'audit'=>'Partner and admin activity'] as $kind=>$title) {
            $rows = Finance::rows($kind, $range);
            echo '<section class="section" id="', $kind, '"><h2>',self::e($title),'</h2>',
                '<a href="',self::e($base),'/admin/finance?',$query,'&amp;export=',$kind,'">Download full CSV</a>',
                '<p class="hint">Latest 100 records shown. CSV contains all records in the selected period.</p>';
            if (!$rows) { echo '<p>No records.</p></section>'; continue; }
            echo '<div class="table-scroll"><table><thead><tr>';
            foreach (array_keys($rows[0]) as $column) echo '<th>',self::e(str_replace('_',' ',$column)),'</th>';
            if ($kind === 'expenses') echo '<th>Correction</th>';
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                echo '<tr>';
                foreach ($row as $key=>$value) {
                    if ($key === 'occurred_at' || ($key === 'completed_at' && $value !== null) || ($key === 'voided_at' && $value !== null)) {
                        $value = Finance::localTime((string) $value,$range['offset']);
                    }
                    if ($key === 'amount_cents') $value = number_format((int) $value/100,2) . ' BDT';
                    echo '<td>',self::e($value),'</td>';
                }
                if ($kind === 'expenses') {
                    echo '<td>';
                    if ($row['voided_at'] === null) {
                        echo '<form method="post" action="',self::e($base),'/admin/finance/expense/void">',
                            '<input type="hidden" name="csrf" value="',self::e($csrf),'">',
                            '<input type="hidden" name="id" value="',(int) $row['id'],'">',
                            '<input name="reason" required maxlength="255" placeholder="Correction reason"><button>Void</button></form>';
                    } else echo 'Voided';
                    echo '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div></section>';
        }
        echo '<p class="hint">Activity logging starts with this release. Submitted means the request arrived but completion was not recorded. Shared credentials identify a login, not a physical person. Use separate partner accounts.</p>';
        self::partners($csrf,$base);
    }

    private static function partners(string $csrf, string $base): void
    {
        echo '<section class="section"><h2>Partner accounts</h2><p>Signed in as ',self::e(AdminAuth::actor()),'. Partners can operate the admin panel and financial records. Only the owner manages credentials.</p>';
        if (!AdminAuth::isOwner()) { echo '</section>'; return; }
        echo '<form method="post" action="',self::e($base),'/admin/finance/partner">',
            '<input type="hidden" name="csrf" value="',self::e($csrf),'">',
            '<label>Partner username<input name="username" maxlength="64" pattern="[A-Za-z0-9._-]+" required></label>',
            '<label>New password<input type="password" name="password" minlength="12" maxlength="128" required autocomplete="new-password"></label>',
            '<button>Add partner / reset partner password</button></form>';
        foreach (AdminAuth::partners() as $username=>$entry) {
            echo '<form method="post" action="',self::e($base),'/admin/finance/partner/remove">',
                '<input type="hidden" name="csrf" value="',self::e($csrf),'">',
                '<input type="hidden" name="username" value="',self::e($username),'">',
                '<p>',self::e($username),' <button>Revoke partner login</button></p></form>';
        }
        echo '</section>';
    }
}

<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDOException;

final class Finance
{
    public static function setup(): void
    {
        ZiniPay::ensureTable();
        NowPayments::ensureTable();
        ChaoPaoPay::ensureTable();
        ChaoPaoPayout::ensureTable();
        Economy::ensureRedeemableColumn();
        AdminAudit::setup();
        Db::run("CREATE TABLE IF NOT EXISTS finance_payouts (
            redeem_id BIGINT UNSIGNED PRIMARY KEY,
            provider VARCHAR(24) NOT NULL, reference VARCHAR(120) NOT NULL,
            note VARCHAR(255) NOT NULL, actor VARCHAR(64) NOT NULL,
            paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY payout_reference (provider,reference),
            INDEX payout_date (paid_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::run("CREATE TABLE IF NOT EXISTS finance_expenses (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            request_key CHAR(32) NOT NULL UNIQUE,
            amount_cents BIGINT NOT NULL, category VARCHAR(24) NOT NULL,
            reference VARCHAR(120) NOT NULL, note VARCHAR(255) NOT NULL,
            actor VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            voided_at DATETIME NULL, voided_by VARCHAR(64) NULL, void_reason VARCHAR(255) NULL,
            INDEX expense_date (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Calendar dates are inclusive and interpreted in Bangladesh time. */
    public static function period(array $input, ?DateTimeImmutable $now = null): array
    {
        $tz = new DateTimeZone('Asia/Dhaka');
        $today = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz)->setTime(0, 0);
        $preset = (string) ($input['period'] ?? 'today');
        [$start, $end] = match ($preset) {
            'all' => [new DateTimeImmutable('1970-01-01', $tz), $today],
            '7days' => [$today->modify('-6 days'), $today],
            'month' => [$today->modify('first day of this month'), $today],
            'lastmonth' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            'custom' => [self::date((string) ($input['from'] ?? '')), self::date((string) ($input['to'] ?? ''))],
            default => [$today, $today],
        };
        if ($end < $start || ($preset !== 'all' && $start->diff($end)->days > 366)) {
            throw ApiError::badRequest('Choose a date range of up to 367 days, with the end after the start.');
        }
        return ['period' => $preset, 'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
            'start' => $start, 'end' => $end->modify('+1 day')];
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Dhaka'));
        if (!$date || $date->format('Y-m-d') !== $value) throw ApiError::badRequest('Use valid YYYY-MM-DD dates.');
        return $date;
    }

    public static function cents(string $value): int
    {
        if (!preg_match('/^[0-9]{1,9}(?:[.][0-9]{1,2})?$/D', $value)) throw ApiError::badRequest('Enter a positive BDT amount with up to two decimal places.');
        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
        $amount = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($amount < 1) throw ApiError::badRequest('Amount must be greater than zero.');
        return $amount;
    }

    /** Existing DATETIME entries use the database session clock. */
    public static function range(array $period): array
    {
        $offset = (int) Db::one('SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),NOW()) AS seconds')['seconds'];
        $utc = new DateTimeZone('UTC');
        return [
            'from' => $period['start']->setTimezone($utc)->modify("$offset seconds")->format('Y-m-d H:i:s'),
            'to' => $period['end']->setTimezone($utc)->modify("$offset seconds")->format('Y-m-d H:i:s'),
            'offset' => $offset,
        ];
    }

    public static function localTime(string $value, int $offset): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->modify((string) -$offset . ' seconds')->setTimezone(new DateTimeZone('Asia/Dhaka'))->format('Y-m-d H:i:s');
    }

    /** Each payment row is counted once; a wallet credit must also exist. */
    private static function depositsSql(): string
    {
        return "SELECT 'manual' AS source,d.id,d.user_id,d.provider,d.trx_id AS reference,
                    d.bdt_amount,d.coins,NULL AS bonus_coins,'BDT' AS unit,d.reviewed_at AS occurred_at
                FROM coin_deposit_requests d JOIN users u ON u.id=d.user_id AND u.is_bot=0
                WHERE d.status='approved' AND EXISTS
                    (SELECT 1 FROM wallet_tx t WHERE t.user_id=d.user_id AND t.currency='coins' AND t.amount>0 AND t.reason=CONCAT('deposit:',d.id))
                UNION ALL
                SELECT 'zinipay',d.id,d.user_id,'ZiniPay',COALESCE(d.zini_transaction_id,d.invoice_id,''),
                    d.bdt_amount,d.coins,d.bonus_coins,'BDT',d.completed_at
                FROM zinipay_deposits d JOIN users u ON u.id=d.user_id AND u.is_bot=0
                WHERE d.credited=1 AND EXISTS
                    (SELECT 1 FROM wallet_tx t WHERE t.user_id=d.user_id AND t.currency='coins' AND t.amount>0 AND t.reason=CONCAT('zinipay:',d.id))
                UNION ALL
                SELECT IF(d.order_id LIKE 'PM-%','payme','chaopaopay'),d.id,d.user_id,IF(d.order_id LIKE 'PM-%','Payme','ChaoPaoPay'),COALESCE(d.payment_reference,d.transaction_id,d.order_id),
                    d.bdt_amount,d.coins,d.bonus_coins,'BDT',d.completed_at
                FROM chaopaopay_deposits d JOIN users u ON u.id=d.user_id AND u.is_bot=0
                WHERE d.credited=1 AND EXISTS
                    (SELECT 1 FROM wallet_tx t WHERE t.user_id=d.user_id AND t.currency='coins' AND t.amount>0 AND t.reason=CONCAT('chaopao:',d.id))
                UNION ALL
                SELECT 'crypto',d.id,d.user_id,'NOWPayments',COALESCE(d.payment_id,d.invoice_id,''),
                    d.bdt_amount,d.coins,d.bonus_coins,'BDT equivalent',d.completed_at
                FROM nowpayments_deposits d JOIN users u ON u.id=d.user_id AND u.is_bot=0
                WHERE d.credited=1 AND EXISTS
                    (SELECT 1 FROM wallet_tx t WHERE t.user_id=d.user_id AND t.currency='coins' AND t.amount>0 AND t.reason=CONCAT('nowpay:',d.id))";
    }

    private static function rowsSql(string $kind): string
    {
        return match ($kind) {
            'deposits' => 'SELECT * FROM (' . self::depositsSql() . ') d WHERE occurred_at>=? AND occurred_at<? ORDER BY occurred_at DESC,source,id DESC',
            'redeems' => "SELECT r.id,r.user_id,r.coins,r.bdt_amount,r.wallet_provider,r.wallet_number,
                CASE WHEN p.redeem_id IS NOT NULL THEN 'paid' ELSE r.status END AS status,
                r.admin_note,r.created_at AS occurred_at
                FROM redeem_requests r JOIN users u ON u.id=r.user_id AND u.is_bot=0
                LEFT JOIN finance_payouts p ON p.redeem_id=r.id
                WHERE r.created_at>=? AND r.created_at<? ORDER BY r.created_at DESC,r.id DESC",
            'paid' => "SELECT r.id,r.user_id,r.bdt_amount,r.coins,p.provider,p.reference,p.note,p.actor,p.paid_at AS occurred_at
                FROM finance_payouts p JOIN redeem_requests r ON r.id=p.redeem_id JOIN users u ON u.id=r.user_id AND u.is_bot=0
                WHERE p.paid_at>=? AND p.paid_at<? ORDER BY p.paid_at DESC,r.id DESC",
            'bonuses' => "SELECT t.id,t.user_id,t.amount,t.balance_after,t.reason,t.created_at AS occurred_at
                FROM wallet_tx t JOIN users u ON u.id=t.user_id AND u.is_bot=0
                WHERE t.currency='coins' AND t.amount>0
                AND (t.reason IN ('welcome','daily','daily_bonus','referral') OR t.reason LIKE 'admin:%' OR t.reason LIKE 'bonus:%' OR t.reason LIKE 'promo:%')
                AND t.created_at>=? AND t.created_at<? ORDER BY t.created_at DESC,t.id DESC",
            'expenses' => "SELECT id,amount_cents,category,reference,note,actor,voided_at,voided_by,void_reason,created_at AS occurred_at
                FROM finance_expenses WHERE created_at>=? AND created_at<? ORDER BY created_at DESC,id DESC",
            'audit' => "SELECT id,actor,action,details,outcome,completed_at,created_at AS occurred_at
                FROM admin_audit_log WHERE created_at>=? AND created_at<? ORDER BY created_at DESC,id DESC",
            default => throw ApiError::badRequest('Unknown finance report.'),
        };
    }

    public static function rows(string $kind, array $range, int $limit = 100): array
    {
        return Db::all(self::rowsSql($kind) . ' LIMIT ' . max(1, min(100, $limit)), [$range['from'], $range['to']]);
    }

    public static function summary(array $range): array
    {
        $params = [$range['from'], $range['to']];
        $deposits = Db::one("SELECT COUNT(*) AS count,
            COALESCE(SUM(CASE WHEN source<>'crypto' THEN bdt_amount ELSE 0 END),0) AS bdt,
            COALESCE(SUM(CASE WHEN source='crypto' THEN bdt_amount ELSE 0 END),0) AS crypto_bdt,
            COALESCE(SUM(coins),0) AS coins,
            COALESCE(SUM(bonus_coins),0) AS deposit_bonus,
            COALESCE(SUM(bonus_coins IS NULL),0) AS unknown_bonus
            FROM (" . self::depositsSql() . ') d WHERE occurred_at>=? AND occurred_at<?', $params);
        $requests = Db::one('SELECT COUNT(*) AS count,COALESCE(SUM(r.bdt_amount),0) AS bdt,COALESCE(SUM(r.coins),0) AS coins
            FROM redeem_requests r JOIN users u ON u.id=r.user_id AND u.is_bot=0 WHERE r.created_at>=? AND r.created_at<?', $params);
        $paid = Db::one('SELECT COUNT(*) AS count,COALESCE(SUM(r.bdt_amount),0) AS bdt FROM finance_payouts p
            JOIN redeem_requests r ON r.id=p.redeem_id JOIN users u ON u.id=r.user_id AND u.is_bot=0 WHERE p.paid_at>=? AND p.paid_at<?', $params);
        $expenses = Db::one("SELECT COALESCE(SUM(CASE WHEN category='gateway_fee' THEN amount_cents ELSE 0 END),0) AS fees,
            COALESCE(SUM(CASE WHEN category='expense' THEN amount_cents ELSE 0 END),0) AS costs
            FROM finance_expenses WHERE voided_at IS NULL AND created_at>=? AND created_at<?", $params);
        $bonuses = Db::all("SELECT CASE WHEN reason LIKE 'admin:redeemable:%' THEN 'Admin redeemable grant'
            WHEN reason LIKE 'admin:%' THEN 'Admin main grant' ELSE reason END AS category,
            SUM(amount) AS coins FROM wallet_tx t JOIN users u ON u.id=t.user_id AND u.is_bot=0
            WHERE currency='coins' AND amount>0
            AND (reason IN ('welcome','daily','daily_bonus','referral') OR reason LIKE 'admin:%' OR reason LIKE 'bonus:%' OR reason LIKE 'promo:%')
            AND t.created_at>=? AND t.created_at<? GROUP BY category ORDER BY category", $params);
        $outstanding = Db::all("SELECT r.status,COUNT(*) AS count,SUM(r.bdt_amount) AS bdt FROM redeem_requests r
            JOIN users u ON u.id=r.user_id AND u.is_bot=0 LEFT JOIN finance_payouts p ON p.redeem_id=r.id
            WHERE r.status IN ('pending','approved') AND p.redeem_id IS NULL GROUP BY r.status");
        $balances = Db::one('SELECT COALESCE(SUM(coins),0) AS main,COALESCE(SUM(redeemable_coins),0) AS redeemable FROM users WHERE is_bot=0');
        $redeemBreakdown = Db::all("SELECT CASE WHEN p.redeem_id IS NOT NULL THEN 'paid' ELSE r.status END AS state,
            COUNT(*) AS count,SUM(r.bdt_amount) AS bdt,SUM(r.coins) AS coins
            FROM redeem_requests r JOIN users u ON u.id=r.user_id AND u.is_bot=0
            LEFT JOIN finance_payouts p ON p.redeem_id=r.id
            WHERE r.created_at>=? AND r.created_at<? GROUP BY state", $params);
        return compact('deposits', 'requests', 'paid', 'expenses', 'bonuses', 'outstanding', 'balances', 'redeemBreakdown');
    }

    public static function daily(array $range): array
    {
        $shift = 21600 - (int) $range['offset'];
        $rows = Db::all("SELECT DATE(DATE_ADD(occurred_at, INTERVAL $shift SECOND)) AS day,
            SUM(CASE WHEN source<>'crypto' THEN bdt_amount ELSE 0 END) AS deposit_bdt,
            SUM(coins) AS deposit_coins FROM (" . self::depositsSql() . ")
            d WHERE occurred_at>=? AND occurred_at<? GROUP BY day ORDER BY day", [$range['from'],$range['to']]);
        $days = [];
        foreach ($rows as $row) $days[$row['day']] = ['deposit_bdt'=>(int) $row['deposit_bdt'],'deposit_coins'=>(int) $row['deposit_coins'],'paid_bdt'=>0,'cost_cents'=>0];
        $payments = Db::all("SELECT DATE(DATE_ADD(p.paid_at, INTERVAL $shift SECOND)) AS day,SUM(r.bdt_amount) AS bdt
            FROM finance_payouts p JOIN redeem_requests r ON r.id=p.redeem_id JOIN users u ON u.id=r.user_id AND u.is_bot=0
            WHERE p.paid_at>=? AND p.paid_at<? GROUP BY day", [$range['from'],$range['to']]);
        foreach ($payments as $row) {
            $days[$row['day']] ??= ['deposit_bdt'=>0,'deposit_coins'=>0,'paid_bdt'=>0,'cost_cents'=>0];
            $days[$row['day']]['paid_bdt'] = (int) $row['bdt'];
        }
        $expenses = Db::all("SELECT DATE(DATE_ADD(created_at, INTERVAL $shift SECOND)) AS day,SUM(amount_cents) AS cents
            FROM finance_expenses WHERE voided_at IS NULL AND created_at>=? AND created_at<? GROUP BY day",
            [$range['from'],$range['to']]);
        foreach ($expenses as $row) {
            $days[$row['day']] ??= ['deposit_bdt'=>0,'deposit_coins'=>0,'paid_bdt'=>0,'cost_cents'=>0];
            $days[$row['day']]['cost_cents'] = (int) $row['cents'];
        }
        krsort($days);
        return $days;
    }

    public static function reconciliation(): array
    {
        $candidates = "SELECT 'manual' AS source,id,user_id,coins,CONCAT('deposit:',id) AS reason FROM coin_deposit_requests WHERE status='approved'
            UNION ALL SELECT 'zinipay',id,user_id,coins,CONCAT('zinipay:',id) FROM zinipay_deposits WHERE credited=1
            UNION ALL SELECT 'chaopaopay',id,user_id,coins,CONCAT('chaopao:',id) FROM chaopaopay_deposits WHERE credited=1
            UNION ALL SELECT 'crypto',id,user_id,coins,CONCAT('nowpay:',id) FROM nowpayments_deposits WHERE credited=1";
        return Db::all("SELECT d.source,d.id,d.user_id,d.coins AS expected_coins,COUNT(t.id) AS ledger_entries,
            COALESCE(SUM(t.amount),0) AS actual_coins
            FROM ($candidates) d JOIN users u ON u.id=d.user_id AND u.is_bot=0
            LEFT JOIN wallet_tx t ON t.user_id=d.user_id AND t.currency='coins' AND t.reason=d.reason
            GROUP BY d.source,d.id,d.user_id,d.coins
            HAVING COUNT(t.id)<>1 OR COALESCE(SUM(t.amount),0)<>d.coins LIMIT 100");
    }

    public static function duplicateReferences(): array
    {
        return Db::all("SELECT UPPER(TRIM(reference)) AS reference,COUNT(*) AS payments,
            GROUP_CONCAT(CONCAT(source,':',id) ORDER BY source,id) AS records
            FROM (" . self::depositsSql() . ") d WHERE TRIM(reference)<>''
            GROUP BY UPPER(TRIM(reference)) HAVING COUNT(*)>1 LIMIT 100");
    }

    public static function markPaid(int $id, string $reference, string $note): void
    {
        self::setup();
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 120 || mb_strlen($note) > 255) {
            throw ApiError::badRequest('A transaction reference up to 120 characters and note up to 255 characters are required.');
        }
        try {
            Db::transaction(static function () use ($id, $reference, $note): void {
                $r = Db::one('SELECT r.* FROM redeem_requests r JOIN users u ON u.id=r.user_id AND u.is_bot=0 WHERE r.id=? FOR UPDATE', [$id]);
                if (!$r || $r['status'] !== 'approved') throw ApiError::badRequest('Only an approved request can be marked paid.');
                if (Db::one('SELECT redeem_id FROM chaopaopay_payouts WHERE redeem_id=?',[$id])) {
                    throw ApiError::conflict('This request is managed by the gateway. Check its payout status instead.');
                }
                $existing = Db::one('SELECT reference FROM finance_payouts WHERE redeem_id=?', [$id]);
                if ($existing) {
                    if ($existing['reference'] !== $reference) throw ApiError::conflict('This redeem is already paid with a different reference.');
                    return;
                }
                Db::run('INSERT INTO finance_payouts (redeem_id,provider,reference,note,actor) VALUES (?,?,?,?,?)',
                    [$id, $r['wallet_provider'], $reference, trim($note), AdminAuth::actor()]);
            });
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) throw ApiError::conflict('This payout transaction reference is already recorded.');
            throw $e;
        }
    }

    public static function addExpense(string $amount, string $category, string $reference, string $note, string $key): void
    {
        self::setup();
        $cents = self::cents($amount);
        if (!in_array($category, ['gateway_fee','expense'], true) || !preg_match('/^[a-f0-9]{32}$/D', $key)
            || trim($note) === '' || mb_strlen($note) > 255 || mb_strlen($reference) > 120) {
            throw ApiError::badRequest('Choose a category and add a description up to 255 characters.');
        }
        Db::transaction(static function () use ($key,$cents,$category,$reference,$note): void {
            Db::run('INSERT INTO finance_expenses (request_key,amount_cents,category,reference,note,actor) VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE request_key=request_key', [$key,$cents,$category,trim($reference),trim($note),AdminAuth::actor()]);
            $saved = Db::one('SELECT * FROM finance_expenses WHERE request_key=? FOR UPDATE', [$key]);
            if ((int) $saved['amount_cents'] !== $cents || $saved['category'] !== $category || $saved['reference'] !== trim($reference) || $saved['note'] !== trim($note)) {
                throw ApiError::conflict('This expense form was already used with different details. Reload before recording a new expense.');
            }
        });
    }

    public static function voidExpense(int $id, string $reason): void
    {
        self::setup();
        if (trim($reason) === '' || mb_strlen($reason) > 255) throw ApiError::badRequest('Add a void reason up to 255 characters.');
        Db::run('UPDATE finance_expenses SET voided_at=NOW(),voided_by=?,void_reason=? WHERE id=? AND voided_at IS NULL',
            [AdminAuth::actor(),trim($reason),$id]);
    }

    public static function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        $first = substr(ltrim($text), 0, 1);
        if (in_array($first, ['=', '+', '@'], true) || ($first === '-' && !preg_match('/^-[0-9]+(?:[.][0-9]+)?$/D', $text))) {
            return "'" . $text;
        }
        return $text;
    }

    public static function export(string $kind, array $range): never
    {
        $statement = Db::run(self::rowsSql($kind), [$range['from'], $range['to']]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="finance-' . $kind . '-' . substr($range['from'],0,10) . '.csv"');
        header('Cache-Control: no-store');
        $stream = fopen('php://output', 'wb');
        fwrite($stream, chr(239) . chr(187) . chr(191));
        $header = false;
        while ($row = $statement->fetch()) {
            foreach (['occurred_at', 'completed_at', 'voided_at'] as $timeColumn) {
                if (isset($row[$timeColumn])) $row[$timeColumn] = self::localTime($row[$timeColumn], $range['offset']);
            }
            if (array_key_exists('amount_cents', $row)) {
                $row['amount_bdt'] = number_format((int) $row['amount_cents']/100,2,'.','');
                unset($row['amount_cents']);
            }
            if (!$header) {
                fputcsv($stream,array_keys($row),',','"','');
                $header = true;
            }
            fputcsv($stream,array_map(self::csvCell(...),array_values($row)),',','"','');
        }
        if (!$header) fputcsv($stream,['No records in this period'],',','"','');
        fclose($stream);
        exit;
    }
}

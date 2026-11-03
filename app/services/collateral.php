<?php
/** Guarantees (what a guarantor stands behind) and collateral (valuation history, documents, photographs). */
final class Guarantees
{
    public const DOC_KINDS = ['national_id' => 'National ID / passport', 'proof_of_residence' => 'Proof of residence', 'proof_of_income' => 'Proof of income / business', 'guarantor_form' => 'Signed guarantor form', 'other_kyc' => 'Other document'];
    public const CONSENT_METHODS = ['Signed declaration' => 'Signed declaration', 'In person at the office' => 'In person at the office', 'Phone call with a witness' => 'Phone call with a witness', 'Other' => 'Other'];
    public const LIVE = ['Draft', 'Submitted', 'Under Review', 'Returned for Correction', 'Approved', 'Active', 'Overdue', 'Disbursed'];

    /** What this guarantor currently stands behind: open guarantees, the limits given, what is owed on those loans and how many are overdue. */
    public static function exposure(int $guarantorId): array
    {
        $in = "'" . implode("','", self::LIVE) . "'";
        $r = row("SELECT COUNT(*) AS n, COALESCE(SUM(lg.guarantee_amount),0) AS limit_total,
                         COALESCE(SUM(b.total_out),0) AS owed, COALESCE(SUM(CASE WHEN l.status = 'Overdue' THEN 1 ELSE 0 END),0) AS overdue
                  FROM loan_guarantors lg JOIN loans l ON l.id = lg.loan_id JOIN v_loan_balances b ON b.loan_id = l.id
                  WHERE lg.guarantor_id = ? AND lg.status = 'Active' AND l.status IN ($in)", [$guarantorId]);
        return ['active' => (int)$r['n'], 'limit' => (int)$r['limit_total'], 'owed' => (int)$r['owed'], 'overdue' => (int)$r['overdue']];
    }

    /** The limit on how many loans one person may guarantee at once (0 = no limit). */
    public static function assertCapacity(int $guarantorId): void
    {
        $max = setting_int('guarantor_max_active');
        if ($max > 0) must(self::exposure($guarantorId)['active'] < $max, 'This guarantor already stands behind ' . $max . ' open loan(s), the most the institution allows.');
    }

    public static function recordConsent(int $linkId, string $date, string $method, string $note): void
    {
        require_perm('guarantor.manage');
        $lg = row('SELECT lg.*, l.status AS loan_status, l.branch_id FROM loan_guarantors lg JOIN loans l ON l.id = lg.loan_id WHERE lg.id = ?', [$linkId]);
        must((bool)$lg, 'Guarantor link not found.');
        assert_active_branch((int)$lg['branch_id']);
        must($lg['status'] === 'Active', 'This guarantee has been released.');
        must(isset(self::CONSENT_METHODS[$method]), 'Say how the consent was given.');
        $date = must_date($date, 'Consent date');
        must($date <= reporting_date((int)$lg['branch_id']), 'The consent date cannot be in the future.');
        update('loan_guarantors', ['declaration_accepted' => 1, 'consent_date' => $date, 'consent_method' => $method, 'consent_note' => trim($note) ?: null, 'consent_by' => uid()], 'id = :id', ['id' => $linkId]);
        Workflow::log((int)$lg['loan_id'], 'Guarantors', 'guarantor consent recorded', $method . ' on ' . $date);
        audit('Guarantor consent recorded', 'Guarantors', 'loan_guarantor', $linkId, null, $method . ' on ' . $date, $note);
    }
}

final class Collateral
{
    public const KINDS = ['Estimate', 'Professional valuation', 'Revaluation', 'Insurance valuation'];
    public const DOC_KINDS = ['ownership_doc' => 'Ownership document (title, logbook, receipt)', 'valuation_report' => 'Valuation report', 'security_doc' => 'Other supporting document'];

    /** Record a valuation. The newest one becomes the value the system uses (cover, registers, reports); older ones stay as history. */
    public static function value(int $securityId, array $in): void
    {
        require_perm('security.manage');
        $s = row('SELECT s.*, l.branch_id, l.status AS loan_status FROM securities s JOIN loans l ON l.id = s.loan_id WHERE s.id = ?', [$securityId]);
        must((bool)$s, 'Security not found.');
        assert_active_branch((int)$s['branch_id']);
        must(!in_array($s['status'], ['Released', 'Recovered', 'Sold'], true), 'This security is ' . strtolower($s['status']) . '; it can no longer be valued.');
        $market = parse_money($in['market_value'] ?? '', 'Market value');
        $forced = parse_money($in['forced_sale_value'] ?? '0', 'Forced-sale value', true);
        must($forced <= $market, 'The forced-sale value cannot be above the market value.');
        $kind = $in['kind'] ?? 'Estimate';
        must(in_array($kind, self::KINDS, true), 'Choose the kind of valuation.');
        $on = must_date($in['valued_on'] ?? '', 'Valuation date');
        must($on <= reporting_date((int)$s['branch_id']), 'The valuation date cannot be in the future.');
        $valuer = clean($in['valuer'] ?? '');
        must($kind === 'Estimate' || $valuer !== '', 'Name the valuer for a professional or insurance valuation.');
        tx(function () use ($s, $securityId, $market, $forced, $kind, $on, $valuer, $in) {
            insert('security_valuations', ['security_id' => $securityId, 'valued_on' => $on, 'market_value' => $market, 'forced_sale_value' => $forced, 'kind' => $kind, 'valuer' => $valuer ?: null, 'note' => trim($in['note'] ?? '') ?: null, 'valued_by' => uid(), 'created_at' => now()]);
            update('securities', ['est_value' => $market, 'forced_sale_value' => $forced, 'valuation_date' => $on], 'id = :id', ['id' => $securityId]);
            insert('security_history', ['security_id' => $securityId, 'old_status' => $s['status'], 'new_status' => $s['status'], 'changed_by' => uid(), 'changed_at' => now(), 'note' => $kind . ': market value ' . ugx($market) . ($forced ? ', forced-sale ' . ugx($forced) : '') . ($valuer ? ' (' . $valuer . ')' : '')]);
            audit('Security valued', 'Securities', 'security', $securityId, ugx($s['est_value']), ugx($market), $kind);
            save_upload('doc', 'security', $securityId, 'valuation_report', $kind);
        });
    }

    public static function valuations(int $securityId): array
    {
        return rows('SELECT v.*, u.full_name FROM security_valuations v LEFT JOIN users u ON u.id = v.valued_by WHERE v.security_id = ? ORDER BY v.valued_on DESC, v.id DESC', [$securityId]);
    }

    /** Cover: the value of the accepted security against what the loan still owes (null when nothing is owed). */
    public static function cover(int $loanId): array
    {
        $r = row("SELECT COALESCE(SUM(est_value),0) AS market, COALESCE(SUM(forced_sale_value),0) AS forced FROM securities WHERE loan_id = ? AND status IN ('Accepted','Pledged','Held')", [$loanId]);
        $owed = (int)val('SELECT COALESCE(total_out,0) FROM v_loan_balances WHERE loan_id = ?', [$loanId]);
        return ['market' => (int)$r['market'], 'forced' => (int)$r['forced'], 'owed' => $owed, 'ratio' => $owed > 0 ? (int)round($r['market'] / $owed * 100) : null];
    }
}

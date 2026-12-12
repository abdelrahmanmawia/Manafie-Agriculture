<?php

namespace App\Services;

class PayrollService
{
    /**
     * Constants based on user Excel formulas
     */
    const DEDUCTION_RATE = 0.0674; // (1 - 0.0674)

    // How the payslip splits DEDUCTION_RATE into its two lines — they sum to exactly it.
    const CNSS_RATE = 0.0448;

    const AMO_RATE = 0.0226;

    const STANDARD_WORKDAY_HOURS = 8; // hs_hourly_rate = sal_brut_j / 8

    const CHARGE_RATE = 1.2109;    // sal_brut_j * 1.2109

    const FIXED_CHARGE_1 = 5.62;   // + 5.37

    const FIXED_CHARGE_2 = 3.22;   // + 3.07

    const TAX_ADJUSTMENT = 1.04;   // (...) * 1.04, applies to both the base bracket and the JF/H.S. bracket

    const SERVICE_TAX = 1.2;       // (...) * 1.2 — applies to the WHOLE invoice bracket (base +

    // complement + hs/jf), not only the complement/hs portion; see
    // calculateInvoicing() below.
    const JF_TOTAL_TTC_MULTIPLIER = 1.24; // flat multiplier on a JF-day bonus's contribution to
    // TOTAL TTC — distinct from TAX_ADJUSTMENT*SERVICE_TAX (1.248),
    // per the real spreadsheet formula (see calculateInvoicing()).
    // Not used from OCTOBER_2026_INVOICING_FROM on.

    // Quinzaines starting on/after this date are invoiced with the October 2026 formula (see
    // calculateInvoicing()); earlier ones keep the formula they were invoiced with, so
    // re-exporting a past period never changes its figures.
    const OCTOBER_2026_INVOICING_FROM = '2026-10-01';

    const COMP_INVOICE_RATE = 1.0674; // October 2026 formula: comp * 1.0674 inside NET FACTUR J

    // Quinzaines starting on/after this date bill a J.F. day at the worker's SAL NET/J and an H.S.
    // hour at its net rate * 1.0674 ("P-30112026 PERSEALAND AGRI INTERIM comp.xlsx"), see
    // calculateInvoicing().
    const DECEMBER_2026_INVOICING_FROM = '2026-12-01';

    const SITE_JOURS = 26; // A worker of another site: the month's salary over 26 days, see invoicingSiteSepare()

    const SITE_CHARGE_1 = 7.59;

    const SITE_CHARGE_2 = 4.34;

    /**
     * Calculate a worker's own pay for a single day/record (brut, sal_net_j, hs_pay, total_net).
     *
     * Does NOT compute client-invoicing figures (net_factur_j/total_ttc) — those are period-level,
     * not per-day (see calculateInvoicing() below). An earlier version of this method attempted a
     * per-day approximation of them; it was wrong (missing the JF/H.S. period-spread term) and has
     * been removed rather than left as a second, incorrect source of the same numbers.
     *
     * @param  bool  $worked  Whether the employee actually worked this day (has an operation/bloc).
     *                        A day can be flagged is_jf=true either way: worked+JF pays double
     *                        (the normal day rate PLUS the holiday bonus — the employee showed up on
     *                        a public holiday); a JF day the employee did NOT work still owes them
     *                        one single day's pay (a paid holiday), never the double. See
     *                        PointageController::updateCell() for how a "paid, unworked JF day"
     *                        record (operation_id/bloc_id both null) is created.
     */
    public function calculate($contractType, $brutRate, $hs = 0, $complement = 0, $isJf = false, $invoicedToClient = null, $worked = true)
    {
        // The overtime hourly rate is derived from this division's own standard daily net salary
        // (after the worker deduction, but before any complement/prime — never the raw brut rate,
        // and never inflated by a per-employee complement), divided by an 8h standard workday.
        $standardNetJ = $contractType === 'avec_contrat'
            ? $brutRate * (1 - self::DEDUCTION_RATE)
            : $brutRate;
        $hsHourlyRate = $standardNetJ / self::STANDARD_WORKDAY_HOURS;

        if ($contractType === 'avec_contrat') {
            // AGRIPER logic
            $salNetJ = $standardNetJ + $complement;
            $hsPay = $hs * $hsHourlyRate;
            // JF Pay (Jour Férié) - if active AND actually worked, worker gets another salNetJ
            // on top of the base day rate already in $salNetJ. An unworked paid JF day earns
            // only the base $salNetJ once — no bonus for a day nobody showed up to.
            // A worked JF pays the day twice at the centime, like the fiche's SAL NET/J: doubling
            // the unrounded day (97.44 × 0.9326 + 9.13 = 100.0025) paid 200.01 instead of 200.
            $jfPay = ($isJf && $worked) ? round($salNetJ, 2) : 0;
            $totalWorkerNet = ($jfPay ? $jfPay : $salNetJ) + $hsPay + $jfPay;
        } else {
            // HAFILATY logic
            $salNetJ = $standardNetJ; // sal_net_j = sal_brut_j (no deduction for this contract type)
            $hsPay = $hs * $hsHourlyRate;
            $totalWorkerNet = $salNetJ + $hsPay;
        }

        return [
            'brut' => $brutRate,
            'sal_net_j' => $salNetJ,
            'hs_pay' => $hsPay,
            'total_net' => $totalWorkerNet,
        ];
    }

    /**
     * Client-invoicing figures (net_factur_j, total_ttc) for one employee's WHOLE quinzaine —
     * genuinely period-level, not derivable from a single day in isolation. Formula read directly
     * from the live Excel formula behind the source workbook's own NET FACTUR J/TOTAL TTC columns
     * (2eme Qz Aout 2026 P.L.xlsm, sheet A.I, cols AE/AF — a stronger source of truth than the
     * single-sample reverse-engineering this replaced, which had one bug this exposed: it did NOT
     * multiply comp by 1.0674 the way the worker-pay side does):
     *
     *   net_factur_j = ((brut*1.2109 + 5.62 + 3.22 + comp) * 1.04
     *                   + ((jfDays*brut + hsHours*brut/8) / totalDays) * 1.04) * 1.2
     *   total_ttc    = net_factur_j * totalDays + jfDays * sal_net_j * 1.24
     *
     * The JF/H.S. term inside net_factur_j spreads that period's total overtime/holiday
     * invoicing evenly across every day the employee worked — the earlier per-day `calculate()`
     * approach could never reproduce this since it doesn't know the period's totals.
     *
     * From OCTOBER_2026_INVOICING_FROM on ($periodStart = the quinzaine's start_date), the
     * business adopted the formula of "P-15102026 PERSEALAND AGRI INTERIM.xlsx" (cols AC/AD) as
     * the reference — chosen explicitly over that same period's P.L.xlsm, which still used the
     * formula above:
     *
     *   net_factur_j = ((brut*1.2109 + 5.62 + 3.22 + comp*1.0674) * 1.04
     *                   + ((jfDays + hsHours) * brut / 8 / totalDays) * 1.04) * 1.2
     *   total_ttc    = net_factur_j * totalDays
     *
     * i.e. comp is multiplied by 1.0674, a JF day is invoiced like one H.S. hour (brut/8, not a
     * full brut day), and there is no separate JF bonus in TOTAL TTC. Worker pay (calculate())
     * is unchanged — still NET/J per JF day.
     *
     * From DECEMBER_2026_INVOICING_FROM on, the formula of "P-30112026 PERSEALAND AGRI INTERIM
     * comp.xlsx" (col AC) with its 4 % margin taken once — the workbook multiplied the base
     * bracket by 1.04 twice, which no charge accounts for (1.2109 is the employer's CNSS/AMO/TFP,
     * 1.04 the margin, 1.2 the VAT; checked with the business in December 2026):
     *
     *   net_factur_j = ((brut*1.2109 + 5.62 + 3.22 + comp*1.0674)
     *                   + (jfDays * salNetJ + hsHours * hsNet * 1.0674) / totalDays) * 1.04 * 1.2
     *   total_ttc    = net_factur_j * totalDays
     *
     * salNetJ = round(brut*(1-0.0674), 2) + comp (the fiche's SAL NET/J: what the worker is paid
     * for the holiday), hsNet = round(brut*(1-0.0674)/8, 2) (the fiche's 11.36).
     */
    public function calculateInvoicing($contractType, $brutRate, $complement, $totalDays, $jfDaysCount, $hsHoursTotal, $invoicedToClient = null, $periodStart = null)
    {
        if ($invoicedToClient === null) {
            $invoicedToClient = $contractType === 'avec_contrat';
        }

        if (! $invoicedToClient || $contractType !== 'avec_contrat' || $totalDays <= 0) {
            return ['net_factur_j' => 0, 'total_ttc' => 0];
        }

        $october2026 = $this->usesOctober2026Invoicing($periodStart);
        $december2026 = $this->usesDecember2026Invoicing($periodStart);

        $standardNetJ = $brutRate * (1 - self::DEDUCTION_RATE);
        $salNetJ = $standardNetJ + $complement;

        $baseBracket = $brutRate * self::CHARGE_RATE + self::FIXED_CHARGE_1 + self::FIXED_CHARGE_2
            + $complement * ($october2026 ? self::COMP_INVOICE_RATE : 1);
        $jfHsBracket = match (true) {
            $december2026 => ($jfDaysCount * (round($standardNetJ, 2) + $complement)
                + $hsHoursTotal * round($standardNetJ / self::STANDARD_WORKDAY_HOURS, 2) * self::COMP_INVOICE_RATE) / $totalDays,
            $october2026 => ($jfDaysCount + $hsHoursTotal) * $brutRate / self::STANDARD_WORKDAY_HOURS / $totalDays,
            default => ($jfDaysCount * $brutRate + $hsHoursTotal * $brutRate / self::STANDARD_WORKDAY_HOURS) / $totalDays,
        };

        $netFacturJ = ($baseBracket + $jfHsBracket) * self::TAX_ADJUSTMENT * self::SERVICE_TAX;
        $totalTtc = $netFacturJ * $totalDays
            + ($october2026 ? 0 : $jfDaysCount * $salNetJ * self::JF_TOTAL_TTC_MULTIPLIER);

        return ['net_factur_j' => $netFacturJ, 'total_ttc' => $totalTtc];
    }

    /**
     * A worker's SAL NET/J over a period as their days were actually paid: the most common net of
     * a plain present day (no H.S., J.F. or quantity; the latest wins a tie) — not their current
     * complement, which may have changed since — else what calculate() gives today. Shared by the
     * Excel fiche and the payment sheet so both show the same NET/J.
     */
    public function salNetJFromRecords(string $contractType, $records, $complement, $brutRate): float
    {
        $netJ = collect($records)
            ->filter(fn ($r) => $r->present && $r->quantity === null && ! $r->is_jf && (float) $r->hours == 0)
            ->sortByDesc('date')
            ->map(fn ($r) => number_format($r->net, 2, '.', ''))
            ->countBy()->sortDesc()->keys()->first();
        if ($netJ !== null) {
            return (float) $netJ;
        }

        // Only days with H.S. or a J.F.: what they paid, without the H.S. and the holiday's second
        // NET/J, so a closed period doesn't follow the complement of today either.
        $netJ = collect($records)
            ->filter(fn ($r) => $r->present && $r->quantity === null)
            ->sortByDesc('date')
            ->map(fn ($r) => number_format(((float) $r->net - $this->calculate($contractType, $r->rate, $r->hours)['hs_pay'])
                / ($contractType === 'avec_contrat' && $r->is_jf ? 2 : 1), 2, '.', ''))
            ->countBy()->sortDesc()->keys()->first();

        return $netJ !== null ? (float) $netJ : round($this->calculate($contractType, $brutRate, 0, $complement)['sal_net_j'], 2);
    }

    /**
     * A worker of another site (employees.site_separe, the fiches' "ASSILAH" table) isn't pointed:
     * their fixed monthly salary is invoiced over 26 days, from their monthly gross, by the fiche's
     * own formula (P-30092026 PERSEALAND AGRI INTERIM.xlsx). PointageExport::writeSites() writes it
     * as live Excel formulas: keep the two the same.
     */
    public function invoicingSiteSepare(\App\Models\Employee $employee): array
    {
        $salaire = (float) $employee->salaire_mensuel;
        $brutMensuel = (float) $employee->salaire_brut_mensuel;
        $salNetJ = $brutMensuel * (1 - self::DEDUCTION_RATE) / self::SITE_JOURS;
        $comp = $salaire - round($brutMensuel * (1 - self::DEDUCTION_RATE), 2);
        $brutJ = $salNetJ * self::COMP_INVOICE_RATE;
        $netFacturJ = (($brutJ * self::CHARGE_RATE + self::SITE_CHARGE_1 + self::SITE_CHARGE_2) * self::TAX_ADJUSTMENT
            + $comp / self::SITE_JOURS * self::COMP_INVOICE_RATE * self::TAX_ADJUSTMENT) * self::SERVICE_TAX;

        return [
            'sal_net_j' => $salNetJ,
            'comp' => $comp,
            'net_factur_j' => $netFacturJ,
            'total_ttc' => $netFacturJ * self::SITE_JOURS,
        ];
    }

    /**
     * The workers of another site a closed quinzaine invoiced, as they stood when it closed:
     * [employee id => site, salaire, brut]. Null when today's values apply (it's open, or closed
     * before the snapshot kept them).
     */
    public function sitesFiges(\App\Models\Quinzaine $quinzaine): ?array
    {
        return $quinzaine->is_closed
            ? (\App\Models\QuinzaineSummary::where('quinzaine_id', $quinzaine->id)->first()?->summary_data['sites'] ?? null)
            : null;
    }

    /** A copy of the worker with the values $fige froze, for the fiche and the Grid. Never saved. */
    public function employeFige(\App\Models\Employee $employee, array $fige): \App\Models\Employee
    {
        return (clone $employee)->forceFill(['site_separe' => $fige['site'], 'salaire_mensuel' => $fige['salaire'], 'salaire_brut_mensuel' => $fige['brut']]);
    }

    /** Whether a quinzaine starting on $periodStart is invoiced with the October 2026 formula. */
    public function usesOctober2026Invoicing($periodStart): bool
    {
        return $periodStart !== null
            && \Carbon\Carbon::parse($periodStart)->toDateString() >= self::OCTOBER_2026_INVOICING_FROM;
    }

    /** Whether a quinzaine starting on $periodStart is invoiced with the December 2026 formula. */
    public function usesDecember2026Invoicing($periodStart): bool
    {
        return $periodStart !== null
            && \Carbon\Carbon::parse($periodStart)->toDateString() >= self::DECEMBER_2026_INVOICING_FROM;
    }

    /**
     * Whether TOTAL TTC carries a separate per-JF-day bonus (JF days * sal_net_j * 1.24) — true
     * before October 2026 only. PointageExport's per-day billing breakdown needs this to keep its
     * day columns summing to calculateInvoicing()'s total_ttc.
     */
    public function invoicesJfBonus($periodStart): bool
    {
        return ! $this->usesOctober2026Invoicing($periodStart);
    }

    /**
     * One employee's client invoicing for a whole quinzaine, straight from their records — the
     * single definition of calculateInvoicing()'s inputs, shared by the closing snapshot and the
     * Excel export (which used to count JF days differently from each other). Confirmed with
     * the business against the approved workbook:
     *  - TOTAL J = days actually worked (operation and bloc set). A JF day the employee worked
     *    counts; a paid JF day they did NOT work does not.
     *  - JF = every JF day of the period, worked or not — the same for every worker; what
     *    differs between them is only TOTAL J.
     *  - Piece-rate records (quantity set) are left out entirely: their `rate` is the
     *    operation's per-unit price, not a day rate.
     *  - rate = the period's own frozen day rate (never the enterprise's current one).
     *
     * Returns calculateInvoicing()'s figures plus the inputs used (days/jf/hs/rate), so callers
     * can display them. $periodStart (the quinzaine's start_date) picks the formula — see
     * calculateInvoicing().
     */
    public function invoicingForRecords($contractType, $records, $complement, $invoicedToClient = null, $periodStart = null): array
    {
        // (A worker of another site is billed by the month instead: invoicingSiteSepare().)
        $dayRecords = $records->whereNull('quantity')->filter(fn ($r) => ($r->nature ?? 'jour') === 'jour');
        if ($dayRecords->isEmpty()) {
            return ['net_factur_j' => 0, 'total_ttc' => 0, 'days' => 0, 'jf' => 0, 'hs' => 0, 'rate' => null];
        }

        $inputs = [
            'days' => $dayRecords->where('present', true)->count(),
            'jf' => $dayRecords->filter(fn ($r) => $r->is_jf)->count(),
            'hs' => (float) $dayRecords->sum('hours'),
            'rate' => $dayRecords->first()->rate,
        ];

        return $this->calculateInvoicing(
            $contractType, $inputs['rate'], $complement, $inputs['days'], $inputs['jf'], $inputs['hs'], $invoicedToClient, $periodStart
        ) + $inputs;
    }

    /**
     * Every line of one employee's payslip for one quinzaine. Previously PayrollController and
     * the payslip template each rebuilt this themselves — with the enterprise's CURRENT rate
     * instead of each record's frozen one, a hardcoded 0.0674, unworked JF days counted as a
     * double day, sans_contrat JF days shown as a bonus that's never paid, and piece-rate days
     * priced as day-rate ones — so Gains − Retenues didn't match the net actually paid.
     *
     * Day-rate records are re-run through calculate() with their own frozen rate; piece-rate
     * records (quantity set) are a gain equal to their stored net, with no deduction. The complement
     * is what each record was paid above that rate, never the worker's current one, so a closed
     * period's payslip still says what was paid. An unworked paid J.F. is no day of presence: it has
     * its own line. Without cotisations (a non-declared division) the day shows at its net, with no
     * CNSS/AMO line. total_net is the sum of the records' stored net, same as the Grid/Excel export.
     */
    public function payslipBreakdown(string $contractType, $records, ?float $salaireMensuel = null, bool $cotisations = true): array
    {
        $isAvecContrat = $contractType === 'avec_contrat';
        $avecRetenues = $isAvecContrat && $cotisations;
        $salaire = $records->filter(fn ($r) => ($r->nature ?? 'jour') === 'salaire_mensuel');
        $records = $records->reject(fn ($r) => ($r->nature ?? 'jour') === 'salaire_mensuel');
        // On a fixed monthly salary the days pay nothing (PointageRecordObserver): the salary line is the pay.
        $dayRecords = $salaireMensuel !== null ? collect() : $records->whereNull('quantity');
        $pieceRecords = $records->whereNotNull('quantity');

        $base = 0;
        $days = 0;
        $jfChomes = 0;
        $jfChomePay = 0;
        $hsPay = 0;
        $jfPay = 0;
        $jfDays = 0;
        $complementPay = 0;
        foreach ($dayRecords as $record) {
            $worked = $record->present;
            $jfTravaille = $isAvecContrat && $record->is_jf && $worked;
            $calc = $this->calculate($contractType, $record->rate, $record->hours, 0, $record->is_jf, null, $worked);
            $complement = $isAvecContrat ? ((float) $record->net - $calc['total_net']) / ($jfTravaille ? 2 : 1) : 0;
            $journee = $avecRetenues ? $calc['brut'] : $calc['sal_net_j'];

            if ($worked) {
                $base += $journee;
                $days++;
            } else {
                $jfChomePay += $journee;
                $jfChomes++;
            }
            $hsPay += $calc['hs_pay'];
            $complementPay += $complement;
            // Mirrors calculate(): only avec_contrat pays a JF bonus, and only on a worked JF day.
            if ($jfTravaille) {
                $jfPay += $calc['sal_net_j'] + $complement;
                $jfDays++;
            }
        }

        $dayRate = $dayRecords->last()?->rate;
        $rateCalc = $dayRate !== null ? $this->calculate($contractType, $dayRate, 1, 0) : null;
        $joursPayes = $days + $jfChomes;
        $piecePay = (float) $pieceRecords->sum('net');
        $assiette = $base + $jfChomePay;
        $cnss = $avecRetenues ? $assiette * self::CNSS_RATE : 0;
        $amo = $avecRetenues ? $assiette * self::AMO_RATE : 0;

        return [
            'days' => $days,
            'day_rate' => $rateCalc ? ($avecRetenues ? $rateCalc['brut'] : $rateCalc['sal_net_j']) : null,
            'base' => $base,
            'jf_chomes' => $jfChomes,
            'jf_chome_pay' => $jfChomePay,
            'hs_hours' => (float) $dayRecords->sum('hours'),
            'hs_hourly_rate' => $rateCalc['hs_pay'] ?? 0,
            'hs_pay' => $hsPay,
            'jf_days' => $jfDays,
            'jf_day_rate' => $jfDays > 0 ? $jfPay / $jfDays : 0,
            'jf_pay' => $jfPay,
            'jours_payes' => $joursPayes,
            'complement' => $joursPayes > 0 ? $complementPay / $joursPayes : 0,
            'complement_pay' => $complementPay,
            'piece_days' => $pieceRecords->count(),
            'piece_pay' => $piecePay,
            'cnss' => $cnss,
            'amo' => $amo,
            'salaire_fixe' => (float) $salaire->sum('net'),
            'days_present' => $records->filter(fn ($r) => $r->present ?? true)->count(),
            'total_gains' => $base + $jfChomePay + $hsPay + $jfPay + $complementPay + $piecePay + (float) $salaire->sum('net'),
            'total_retenues' => $cnss + $amo,
            'total_net' => (float) $records->sum('net') + (float) $salaire->sum('net'),
        ];
    }

    /**
     * Generate a snapshot of totals for a closed quinzaine
     */
    /**
     * PointageRecord.rate/brut/net are a denormalized snapshot of calculate()'s output, written
     * once by PointageController::updateCell() at the moment a cell is entered. If the
     * enterprise's default_brut_rate or contract_type changes afterward, every record entered
     * before that change is left stale — invisible until compared against a fresh calculate()
     * call (e.g. in a payslip PDF, which always recomputes live). Closed quinzaines are excluded:
     * their numbers are historically frozen in QuinzaineSummary and must not be rewritten.
     */
    public function recalculateOpenRecordsForEnterprise(\App\Models\Enterprise $enterprise): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($enterprise) {
            $openIds = $this->lockOpenQuinzaines(
                \App\Models\Quinzaine::where('enterprise_id', $enterprise->id)
            );

            \App\Models\PointageRecord::whereIn('quinzaine_id', $openIds)
                ->whereNull('quantity')->where('nature', \App\Models\PointageRecord::NATURE_JOUR)->with('employee')->get()->each(function ($record) use ($enterprise) {
                    $calc = $this->calculate(
                        $enterprise->contract_type,
                        $enterprise->default_brut_rate,
                        $record->hours,
                        $record->employee->complement,
                        $record->is_jf,
                        null,
                        $record->present
                    );

                    $record->update([
                        'rate' => $enterprise->default_brut_rate,
                        'brut' => $calc['brut'],
                        'net' => $calc['total_net'],
                    ]);
                });
        });
    }

    /**
     * Locks (FOR UPDATE, in id order) the still-open quinzaines a recalculation is about to
     * rewrite, and returns their ids. EnterpriseController::closeQuinzaine() locks the same rows,
     * so a close can't snapshot a period halfway through a recalculation, nor can a recalculation
     * rewrite a period's records after it has closed.
     */
    private function lockOpenQuinzaines($query)
    {
        return $query->where('is_closed', false)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Same staleness problem as recalculateOpenRecordsForEnterprise(), triggered by an edit to
     * a single employee's complement instead of the enterprise's rate.
     */
    public function recalculateOpenRecordsForEmployee(\App\Models\Employee $employee): void
    {
        $employee->loadMissing('enterprise');

        \Illuminate\Support\Facades\DB::transaction(function () use ($employee) {
            $openIds = $this->lockOpenQuinzaines(
                \App\Models\Quinzaine::whereHas('pointageRecords', fn ($q) => $q->where('employee_id', $employee->id))
            );

            \App\Models\PointageRecord::where('employee_id', $employee->id)
                ->whereIn('quinzaine_id', $openIds)
                ->whereNull('quantity')
                ->where('nature', \App\Models\PointageRecord::NATURE_JOUR)
                ->get()
                ->each(function ($record) use ($employee) {
                    $calc = $this->calculate(
                        $employee->enterprise->contract_type,
                        $employee->enterprise->default_brut_rate,
                        $record->hours,
                        $employee->complement,
                        $record->is_jf,
                        null,
                        $record->present
                    );

                    $record->update([
                        'rate' => $employee->enterprise->default_brut_rate,
                        'brut' => $calc['brut'],
                        'net' => $calc['total_net'],
                    ]);
                });
        });
    }

    public function generateSnapshot(\App\Models\Quinzaine $quinzaine)
    {
        $quinzaine->load(['enterprise', 'pointageRecords.employee', 'pointageRecords.operation', 'pointageRecords.bloc']);

        $totalNet = 0;
        $totalTtc = 0;
        $totalBrut = 0;
        $totalHours = 0;
        $employeeNets = [];
        $opCosts = [];
        $blocCosts = [];
        $employees = [];
        $sites = [];

        foreach ($quinzaine->pointageRecords as $record) {
            // Read straight from this record's own frozen rate/brut/net — never recompute via
            // calculate(), which would use the enterprise's CURRENT default_brut_rate instead
            // of whatever was actually in effect when this day was entered. This snapshot is
            // meant to freeze the quinzaine's numbers at close time; recomputing live defeats
            // that if it's ever regenerated after the rate has since changed (see
            // PointageExport.php's own comment on the same principle).
            $totalNet += $record->net;
            $totalBrut += $record->brut;
            $totalHours += $record->hours;

            // Breakdown by Employee
            $employeeId = $record->employee_id;
            $employeeNets[$employeeId] = ($employeeNets[$employeeId] ?? 0) + $record->net;
            $employees[$employeeId] = $record->employee_id;

            // Breakdown by Operation/Bloc — an unworked paid JF day has neither, so it's
            // deliberately left out of both breakdowns (its net is still in totalNet above).
            if ($record->operation) {
                $opName = $record->operation->name;
                $opCosts[$opName] = ($opCosts[$opName] ?? 0) + $record->net;
            }
            if ($record->bloc) {
                $blocName = $record->bloc->name;
                $blocCosts[$blocName] = ($blocCosts[$blocName] ?? 0) + $record->net;
            }
        }

        // Same TOTAL J / JF / H.S. counting as the Excel export — see invoicingForRecords().
        foreach ($quinzaine->pointageRecords->groupBy('employee_id') as $employeeRecords) {
            $invoicing = $this->invoicingForRecords(
                $quinzaine->enterprise->contract_type,
                $employeeRecords,
                $employeeRecords->first()->employee->complement,
                $quinzaine->enterprise->invoiced_to_client,
                $quinzaine->start_date
            );
            $totalTtc += $invoicing['total_ttc'];

            $employee = $employeeRecords->first()->employee;
            if ($employee->site_separe !== null && $invoicing['net_factur_j'] == 0 && $employeeRecords->contains('nature', \App\Models\PointageRecord::NATURE_SALAIRE) && \App\Exports\PointageExport::ficheFor($quinzaine->enterprise) === \App\Exports\PointageExport::FICHE_FACTURE) {
                $totalTtc += $this->invoicingSiteSepare($employee)['total_ttc'];
                $sites[$employee->id] = ['site' => $employee->site_separe, 'salaire' => (float) $employee->salaire_mensuel, 'brut' => (float) $employee->salaire_brut_mensuel];
            }
        }

        // Format opCosts and blocCosts for Analytics-like output
        $formattedOpCosts = [];
        foreach ($opCosts as $name => $total) {
            $formattedOpCosts[] = ['name' => $name, 'total_net' => $total];
        }
        usort($formattedOpCosts, fn ($a, $b) => $b['total_net'] <=> $a['total_net']);

        $formattedBlocCosts = [];
        foreach ($blocCosts as $name => $total) {
            $formattedBlocCosts[] = ['name' => $name, 'total_net' => $total];
        }

        return \App\Models\QuinzaineSummary::updateOrCreate(
            ['quinzaine_id' => $quinzaine->id],
            [
                'total_net' => $totalNet,
                'total_ttc' => $totalTtc,
                'total_brut' => $totalBrut,
                'total_hours' => $totalHours,
                'employee_count' => count($employees),
                'summary_data' => [
                    'employee_nets' => $employeeNets,
                    'op_costs' => $formattedOpCosts,
                    'bloc_costs' => $formattedBlocCosts,
                    'sites' => $sites,
                ],
            ]
        );
    }
}

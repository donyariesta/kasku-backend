<?php

namespace App\Services;

use App\Models\FundsAccount;
use App\Models\Group;
use App\Models\Member;
use App\Models\PaymentMember;
use Carbon\Carbon;

class OverdueReportService
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly FundsAccountMonthlyTargetService $monthlyTargets,
        private readonly CollectionTargetService $collectionTargets,
    ) {
    }

    /**
     * Active members that have no payment for a period, from the collection start
     * date up to the last period before the current one. Periods covered by a
     * vacant or whitelisted range are skipped, as are periods whose collection
     * target is 0%.
     *
     * @return array<int, array<string, mixed>>
     */
    public function build(string $tenantId, ?string $groupId = null): array
    {
        $start = $this->dashboard->collectionStartDate($tenantId);
        $now = Carbon::now();
        $current = $this->dashboard->periodKey($now->year, $now->month);

        if (!$start) {
            return [];
        }

        $first = $this->dashboard->periodKey($start->year, $start->month);
        $last = $current - 1;
        if ($first > $last) {
            return [];
        }

        $members = Member::query()
            ->where('tenantId', $tenantId)
            ->where('status', 'active')
            ->whereNotNull('groupId')
            ->when($groupId, fn ($q) => $q->where('groupId', $groupId))
            ->get(['id', 'name', 'houseNumber', 'groupId']);

        if ($members->isEmpty()) {
            return [];
        }

        $groupNames = Group::query()->where('tenantId', $tenantId)->pluck('name', 'id');
        $vacant = $this->dashboard->whitelistRanges($tenantId, true);
        $whitelisted = $this->dashboard->whitelistRanges($tenantId, false);
        $paid = $this->paidPeriods($tenantId, $first, $last);
        $accounts = FundsAccount::query()
            ->where('tenantId', $tenantId)
            ->where('active', true)
            ->where('isSystem', false)
            ->get();

        $targetedPeriods = [];
        for ($period = $first; $period <= $last; $period++) {
            $config = $this->collectionTargets->resolveForPeriod(
                $tenantId,
                $this->dashboard->periodYear($period),
                $this->dashboard->periodMonth($period)
            );
            if ($config->target > 0) {
                $targetedPeriods[] = $period;
            }
        }

        $dueCache = [];
        $rows = [];

        foreach ($members as $member) {
            $periods = [];
            $totalDue = 0.0;

            foreach ($targetedPeriods as $period) {
                $lastDate = $this->dashboard->periodEnd($period);
                if ($this->dashboard->covers($vacant[$member->id] ?? [], $lastDate)
                    || $this->dashboard->covers($whitelisted[$member->id] ?? [], $lastDate)
                    || isset($paid[$member->id][$period])) {
                    continue;
                }

                $key = $member->groupId . '|' . $period;
                $dueCache[$key] ??= $this->amountDue($accounts, $member->groupId, $period);
                $periods[] = $period;
                $totalDue += $dueCache[$key];
            }

            if ($periods === []) {
                continue;
            }

            $rows[] = [
                'id' => $member->id,
                'name' => $member->name,
                'houseNumber' => $member->houseNumber,
                'groupName' => $groupNames[$member->groupId] ?? '',
                'overduePeriods' => array_map(fn (int $p) => $this->label($p), $periods),
                'numberOfOverduePeriods' => count($periods),
                'totalDue' => round($totalDue, 2),
            ];
        }

        usort($rows, fn ($a, $b) => [$a['groupName'], $a['houseNumber'], $a['name']] <=> [$b['groupName'], $b['houseNumber'], $b['name']]);

        return $rows;
    }

    /** Sum of effective monthly targets of the accounts that apply to the group. */
    private function amountDue($accounts, ?string $groupId, int $period): float
    {
        $applicable = $accounts->filter(fn (FundsAccount $a) => $a->appliesToGroup($groupId));
        $amounts = $this->monthlyTargets->amountsForPeriod(
            $applicable,
            $this->dashboard->periodMonth($period),
            $this->dashboard->periodYear($period)
        );

        return (float) array_sum($amounts);
    }

    /** @return array<string, array<int, true>> memberId => [period => true] */
    private function paidPeriods(string $tenantId, int $from, int $to): array
    {
        $result = [];
        PaymentMember::query()
            ->where('tenantId', $tenantId)
            ->whereRaw('(year * 12 + month) BETWEEN ? AND ?', [$from, $to])
            ->get(['memberId', 'year', 'month'])
            ->each(function ($row) use (&$result) {
                $result[$row->memberId][$this->dashboard->periodKey((int) $row->year, (int) $row->month)] = true;
            });

        return $result;
    }

    private function label(int $period): string
    {
        return Carbon::create($this->dashboard->periodYear($period), $this->dashboard->periodMonth($period), 1)
            ->locale('id')
            ->translatedFormat('M Y');
    }
}

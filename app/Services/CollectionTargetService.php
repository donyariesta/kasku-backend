<?php

namespace App\Services;

use App\Models\CollectionTarget;
use App\Models\Setting;
use App\Repositories\CollectionTargetRepository;
use App\Repositories\SettingRepository;
use App\Support\CollectionTargetConfig;
use App\Support\Constants;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CollectionTargetService
{
    private const BASIS_POINTS = 10000;

    /** @var array<string, array<int, array{date: string, target: float, rounding: string}>> */
    private array $cache = [];

    public function __construct(
        private readonly CollectionTargetRepository $repository,
        private readonly SettingRepository $settings,
    ) {}

    public function financialPeriod(string $tenantId): string
    {
        $value = $this->settings->getSetting($tenantId, Constants::SETTING_FINANCIAL_PERIOD);

        return in_array($value, Constants::FINANCIAL_PERIODS, true) ? $value : Constants::FINANCIAL_PERIOD_NONE;
    }

    public function resolve(string $tenantId, string $date): CollectionTargetConfig
    {
        $match = null;
        foreach ($this->records($tenantId) as $record) {
            if ($record['date'] <= $date) {
                $match = $record;
            } else {
                break;
            }
        }

        return $this->toConfig($match);
    }

    public function resolveForPeriod(string $tenantId, int $year, int $month): CollectionTargetConfig
    {
        return $this->resolve($tenantId, sprintf('%04d-%02d-01', $year, $month));
    }

    /** @return array<int, CollectionTargetConfig> keyed by month 1..12 */
    public function resolveForYear(string $tenantId, int $year): array
    {
        $configs = [];
        for ($month = 1; $month <= 12; $month++) {
            $configs[$month] = $this->resolveForPeriod($tenantId, $year, $month);
        }

        return $configs;
    }

    public function targetMembers(int $members, CollectionTargetConfig $config): int
    {
        if ($members <= 0) {
            return 0;
        }

        $scaled = $members * (int) round($config->target * 100);

        return $config->roundingPreference === CollectionTarget::ROUNDING_UP
            ? intdiv($scaled + self::BASIS_POINTS - 1, self::BASIS_POINTS)
            : intdiv($scaled, self::BASIS_POINTS);
    }

    public function list(string $tenantId): array
    {
        $records = $this->repository->forTenant($tenantId);
        $current = $this->resolve($tenantId, now()->toDateString());

        return [
            'financialPeriod' => $this->financialPeriod($tenantId),
            'items' => $records->map(fn (CollectionTarget $r) => [
                'id' => $r->id,
                'effectiveDate' => $r->isBaseline() ? null : $r->effectiveDate->toDateString(),
                'target' => $r->target,
                'roundingPreference' => $r->roundingPreference,
                'isCurrent' => $current->effectiveDate === $r->effectiveDate->toDateString(),
            ])->values()->all(),
        ];
    }

    public function create(string $tenantId, array $data): CollectionTarget
    {
        $this->assertSupportedTenant($tenantId);

        return DB::transaction(function () use ($tenantId, $data) {
            $date = $this->normalizeDate($tenantId, $data['effectiveDate'] ?? null);
            $this->assertDateAvailable($tenantId, $date);

            $record = $this->repository->create([
                'tenantId' => $tenantId,
                'effectiveDate' => $date,
                'target' => $data['target'],
                'roundingPreference' => $data['roundingPreference'],
            ]);
            unset($this->cache[$tenantId]);

            return $record;
        });
    }

    public function update(CollectionTarget $record, array $data): CollectionTarget
    {
        $tenantId = $record->tenantId;
        $this->assertSupportedTenant($tenantId);

        return DB::transaction(function () use ($record, $tenantId, $data) {
            $date = $this->normalizeDate($tenantId, $data['effectiveDate'] ?? null);
            $this->assertDateAvailable($tenantId, $date, $record->id);

            $this->repository->update($record, [
                'effectiveDate' => $date,
                'target' => $data['target'],
                'roundingPreference' => $data['roundingPreference'],
            ]);
            unset($this->cache[$tenantId]);

            return $record->refresh();
        });
    }

    public function delete(CollectionTarget $record): void
    {
        $this->assertSupportedTenant($record->tenantId);
        $this->repository->delete($record);
        unset($this->cache[$record->tenantId]);
    }

    public function changeFinancialPeriod(string $tenantId, string $period): string
    {
        $this->assertSupportedTenant($tenantId);

        DB::transaction(function () use ($tenantId, $period): void {
            $records = $this->repository->forTenant($tenantId);
            $dated = $records->reject(fn (CollectionTarget $r) => $r->isBaseline());

            $conflict = match ($period) {
                Constants::FINANCIAL_PERIOD_MONTHLY => $dated->contains(fn ($r) => $r->effectiveDate->day !== 1)
                    ? 'Some targets are not dated on the first day of a month. Fix or delete them first.' : null,
                Constants::FINANCIAL_PERIOD_YEARLY => $dated->contains(fn ($r) => $r->effectiveDate->day !== 1 || $r->effectiveDate->month !== 1)
                    ? 'Some targets are not dated on 1 January. Fix or delete them first.' : null,
                default => $records->count() > 1
                    ? 'Only one target may exist without a financial period. Delete the extra targets first.' : null,
            };

            if ($conflict) {
                throw ValidationException::withMessages(['financialPeriod' => [$conflict]]);
            }

            Setting::updateOrCreate(
                ['tenantId' => $tenantId, 'fieldId' => Constants::SETTING_FINANCIAL_PERIOD],
                ['stringValue' => $period]
            );
        });

        return $period;
    }

    private function normalizeDate(string $tenantId, ?string $date): string
    {
        $mode = $this->financialPeriod($tenantId);

        if ($mode === Constants::FINANCIAL_PERIOD_NONE) {
            return CollectionTarget::BASELINE_DATE;
        }

        if (!$date) {
            throw ValidationException::withMessages(['effectiveDate' => ['Effective date is required.']]);
        }

        $parsed = \Carbon\Carbon::parse($date);
        $valid = $mode === Constants::FINANCIAL_PERIOD_MONTHLY
            ? $parsed->day === 1
            : ($parsed->day === 1 && $parsed->month === 1);

        if (!$valid) {
            $message = $mode === Constants::FINANCIAL_PERIOD_MONTHLY
                ? 'Effective date must be the first day of a month.'
                : 'Effective date must be 1 January.';
            throw ValidationException::withMessages(['effectiveDate' => [$message]]);
        }

        return $parsed->toDateString();
    }

    private function assertDateAvailable(string $tenantId, string $date, ?string $ignoreId = null): void
    {
        if ($this->repository->existsOnDate($tenantId, $date, $ignoreId)) {
            $message = $date === CollectionTarget::BASELINE_DATE
                ? 'A target already exists. Edit it instead of adding another.'
                : 'A target already exists for this effective date.';
            throw ValidationException::withMessages(['effectiveDate' => [$message]]);
        }
    }

    private function assertSupportedTenant(string $tenantId): void
    {
        $type = $this->settings->getSetting($tenantId, Constants::SETTING_TENANT_TYPE);
        if ($type === Constants::TENANT_TYPE_EVENT) {
            throw ValidationException::withMessages(['tenantId' => ['Collection targets are not available for event tenants.']]);
        }
    }

    private function records(string $tenantId): array
    {
        return $this->cache[$tenantId] ??= $this->repository->forTenant($tenantId)
            ->map(fn (CollectionTarget $r) => [
                'date' => $r->effectiveDate->toDateString(),
                'target' => $r->target,
                'rounding' => $r->roundingPreference,
            ])->all();
    }

    private function toConfig(?array $record): CollectionTargetConfig
    {
        if (!$record) {
            return new CollectionTargetConfig(
                CollectionTarget::MISSING_TARGET,
                CollectionTarget::MISSING_ROUNDING,
                CollectionTargetConfig::SOURCE_NONE,
            );
        }

        return new CollectionTargetConfig(
            $record['target'],
            $record['rounding'],
            CollectionTargetConfig::SOURCE_CONFIGURED,
            $record['date'],
        );
    }
}

<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BackfillHaulingHistory extends Command
{
    private array $permitteePoolsByDate = [];

    private array $permitIdsByQuarryAndDate = [];

    private const MATERIAL_POOL = [
        'Sand',
        'Sand',
        'Sand',
        'Coarse Sand',
        'Coarse Sand',
        'Fine Sand',
        'Fine Sand',
        'River Sand',
        'Gravel',
        'Gravel',
        'Crushed Rock',
        'Crushed Rock',
        'Boulders',
        'Base Coarse',
    ];

    protected $signature = 'geosand:backfill-hauling-history
        {--from=2025-02 : First month to generate (YYYY-MM)}
        {--to=2026-11 : Last month to generate (YYYY-MM)}
        {--template=2025-01 : Month whose verified records are used as the template (YYYY-MM)}
        {--force : Run without an interactive confirmation}';

    protected $description = 'Create idempotent verified hauling history from a monthly template';

    public function handle(): int
    {
        try {
            $from = $this->parseMonth((string) $this->option('from'));
            $to = $this->parseMonth((string) $this->option('to'));
            $templateMonth = $this->parseMonth((string) $this->option('template'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->error('The --from month must not be later than the --to month.');

            return self::FAILURE;
        }

        $templates = $this->loadTemplates($templateMonth);

        if ($templates->isEmpty()) {
            $this->error("No verified hauling records were found in {$templateMonth->format('F Y')}.");

            return self::FAILURE;
        }

        $months = $this->monthsBetween($from, $to);
        $candidateCount = $templates->count() * $months->count();

        $this->info(sprintf(
            'Template: %s (%s verified records); target: %s through %s (%s months).',
            $templateMonth->format('F Y'),
            number_format($templates->count()),
            $from->format('F Y'),
            $to->format('F Y'),
            number_format($months->count()),
        ));

        if (! $this->option('force') && ! $this->confirm(
            'Generate up to '.number_format($candidateCount).' hauling records and matching verifications?',
        )) {
            $this->warn('Historical hauling backfill cancelled.');

            return self::SUCCESS;
        }

        $permitsByQuarry = DB::table('quarry_permits')
            ->orderByDesc('issued_at')
            ->get()
            ->groupBy('quarry_id');

        [$recordsInserted, $verificationsInserted] = DB::transaction(
            fn (): array => $this->generateHistory($months, $templates, $permitsByQuarry),
        );

        $this->info('Historical hauling backfill completed.');
        $this->table(
            ['Result', 'Count'],
            [
                ['Hauling records inserted', number_format($recordsInserted)],
                ['Checkpoint verifications inserted', number_format($verificationsInserted)],
            ],
        );

        return self::SUCCESS;
    }

    private function parseMonth(string $value): CarbonImmutable
    {
        $month = CarbonImmutable::createFromFormat('!Y-m', $value, 'UTC');

        if ($month === false || $month->format('Y-m') !== $value) {
            throw new InvalidArgumentException("Invalid month '{$value}'; expected YYYY-MM.");
        }

        return $month;
    }

    /**
     * @return Collection<int, object>
     */
    private function loadTemplates(CarbonImmutable $templateMonth): Collection
    {
        return DB::table('hauling_records as hauling')
            ->join('checkpoint_verifications as verification', 'verification.hauling_record_id', '=', 'hauling.id')
            ->where('hauling.status', 'verified')
            ->where('verification.status', 'verified')
            ->where('hauling.hauled_at', '>=', $templateMonth->startOfMonth())
            ->where('hauling.hauled_at', '<', $templateMonth->addMonth()->startOfMonth())
            ->where('hauling.tracking_code', 'not like', 'GS-HIST-%')
            ->orderBy('hauling.id')
            ->select([
                'hauling.*',
                'verification.checkpoint_id as verification_checkpoint_id',
                'verification.officer_id as verification_officer_id',
            ])
            ->get();
    }

    /**
     * @return Collection<int, CarbonImmutable>
     */
    private function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $months = collect();

        for ($month = $from; $month->lessThanOrEqualTo($to); $month = $month->addMonth()) {
            $months->push($month);
        }

        return $months;
    }

    /**
     * @param  Collection<int, CarbonImmutable>  $months
     * @param  Collection<int, object>  $templates
     * @param  Collection<int|string, Collection<int, object>>  $permitsByQuarry
     * @return array{int, int}
     */
    private function generateHistory(Collection $months, Collection $templates, Collection $permitsByQuarry): array
    {
        $recordsInserted = 0;
        $verificationsInserted = 0;

        foreach ($months as $month) {
            $rowsByCode = $templates->mapWithKeys(function (object $template) use ($month, $permitsByQuarry): array {
                $hauledAt = $this->targetDate($template->hauled_at, $month);
                $trackingCode = sprintf('GS-HIST-%s-%06d', $month->format('Ym'), $template->id);
                $permittee = $this->randomizedPermittee($trackingCode, $hauledAt);

                return [$trackingCode => [
                    'tracking_code' => $trackingCode,
                    'quarry_id' => $permittee['quarry_id'] ?? $template->quarry_id,
                    'permit_id' => $permittee['permit_id'] ?? $this->permitFor($template->quarry_id, $hauledAt, $permitsByQuarry),
                    'operator_id' => $permittee['operator_id'] ?? $template->operator_id,
                    'truck_plate_number' => $template->truck_plate_number,
                    'volume_cubic_meters' => $this->randomizedVolume(
                        $trackingCode,
                        (float) $template->volume_cubic_meters,
                        $month,
                    ),
                    'material_type' => $this->randomizedMaterial($trackingCode),
                    'destination' => $template->destination,
                    'source' => $permittee['address'] ?? $template->source,
                    'hauler_operator_name' => $template->hauler_operator_name,
                    'delivery_receipt_number' => $template->delivery_receipt_number,
                    'notes' => $this->historicalNotes($template->notes, $month),
                    'status' => 'verified',
                    'hauled_at' => $hauledAt,
                    'created_at' => $hauledAt,
                    'updated_at' => $hauledAt,
                    '_template_id' => $template->id,
                    '_checkpoint_id' => $template->verification_checkpoint_id,
                    '_officer_id' => $template->verification_officer_id,
                ]];
            });

            $existingByCode = DB::table('hauling_records')
                ->whereIn('tracking_code', $rowsByCode->keys())
                ->pluck('id', 'tracking_code');

            $newRows = $rowsByCode
                ->except($existingByCode->keys())
                ->map(fn (array $row): array => collect($row)->except([
                    '_template_id',
                    '_checkpoint_id',
                    '_officer_id',
                ])->all())
                ->values();

            foreach ($newRows->chunk(500) as $chunk) {
                DB::table('hauling_records')->insert($chunk->all());
                $recordsInserted += $chunk->count();
            }

            $generatedByCode = DB::table('hauling_records')
                ->whereIn('tracking_code', $rowsByCode->keys())
                ->pluck('id', 'tracking_code');

            $verifiedRecordIds = DB::table('checkpoint_verifications')
                ->whereIn('hauling_record_id', $generatedByCode->values())
                ->pluck('hauling_record_id')
                ->flip();

            $verificationRows = $rowsByCode
                ->map(function (array $row, string $trackingCode) use ($generatedByCode, $verifiedRecordIds): ?array {
                    $haulingRecordId = $generatedByCode->get($trackingCode);

                    if ($haulingRecordId === null || $verifiedRecordIds->has($haulingRecordId)) {
                        return null;
                    }

                    return [
                        'hauling_record_id' => $haulingRecordId,
                        'checkpoint_id' => $row['_checkpoint_id'],
                        'officer_id' => $row['_officer_id'],
                        'status' => 'verified',
                        'remarks' => "Historical record generated from monthly verification template; source hauling ID {$row['_template_id']}.",
                        'permit_photo_path' => null,
                        'verified_at' => $row['hauled_at'],
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at'],
                    ];
                })
                ->filter()
                ->values();

            foreach ($verificationRows->chunk(500) as $chunk) {
                DB::table('checkpoint_verifications')->insert($chunk->all());
                $verificationsInserted += $chunk->count();
            }
        }

        return [$recordsInserted, $verificationsInserted];
    }

    private function targetDate(string $templateDate, CarbonImmutable $month): CarbonImmutable
    {
        $template = CarbonImmutable::parse($templateDate, 'UTC');

        return $month
            ->day(min($template->day, $month->daysInMonth))
            ->setTime($template->hour, $template->minute, $template->second);
    }

    /**
     * @param  Collection<int|string, Collection<int, object>>  $permitsByQuarry
     */
    private function permitFor(int $quarryId, CarbonImmutable $hauledAt, Collection $permitsByQuarry): ?int
    {
        $permit = $permitsByQuarry->get($quarryId, collect())->first(function (object $permit) use ($hauledAt): bool {
            $date = $hauledAt->toDateString();

            return $date >= $permit->issued_at && $date <= $permit->expires_at;
        });

        return $permit?->id;
    }

    private function historicalNotes(?string $notes, CarbonImmutable $month): string
    {
        return collect([
            $notes,
            "Historical record generated from January 2025 template for {$month->format('F Y')}.",
        ])->filter(fn (?string $line): bool => filled($line))->implode("\n");
    }

    private function randomizedMaterial(string $trackingCode): string
    {
        return self::MATERIAL_POOL[$this->hashModulo("material:{$trackingCode}", count(self::MATERIAL_POOL))];
    }

    /**
     * Pick a real quarry, permit, and operator combination valid on the
     * generated hauling date. Stable hashing keeps reruns consistent.
     *
     * @return array{quarry_id: int, permit_id: int, operator_id: int, address: ?string}|null
     */
    private function randomizedPermittee(string $trackingCode, CarbonImmutable $hauledAt): ?array
    {
        $date = $hauledAt->toDateString();
        $eligible = $this->permitteePoolsByDate[$date] ??= DB::table('quarries')
                ->join('users', function ($join): void {
                    $join->on('users.quarry_id', '=', 'quarries.id')
                        ->where('users.role', '=', 'quarry_operator')
                        ->where('users.is_active', '=', true);
                })
                ->where('quarries.status', '=', 'active')
                ->where('quarries.name', '<>', 'Demo Permittee')
                ->orderBy('quarries.id')
                ->orderBy('users.id')
                ->get([
                    'quarries.id as quarry_id',
                    'quarries.address',
                    'users.id as operator_id',
                ]);

        if ($eligible->isEmpty()) {
            return null;
        }

        $selected = $eligible[$this->hashModulo("permittee:{$trackingCode}", $eligible->count())];

        return [
            'quarry_id' => (int) $selected->quarry_id,
            'permit_id' => $this->permitIdsByQuarryAndDate[$date.':'.$selected->quarry_id] ??= DB::table('quarry_permits')
                ->where('quarry_id', $selected->quarry_id)
                ->whereDate('issued_at', '<=', $date)
                ->whereDate('expires_at', '>=', $date)
                ->orderByDesc('issued_at')
                ->value('id'),
            'operator_id' => (int) $selected->operator_id,
            'address' => $selected->address,
        ];
    }

    private function randomizedVolume(
        string $trackingCode,
        float $templateVolume,
        CarbonImmutable $month,
    ): float {
        // Deterministic hashes keep reruns idempotent while producing visibly
        // different totals from month to month and trip to trip.
        $monthFactor = 0.75 + ($this->hashModulo('month-volume:'.$month->format('Ym'), 51) / 100);
        $recordFactor = 0.85 + ($this->hashModulo("record-volume:{$trackingCode}", 31) / 100);
        $volume = round($templateVolume * $monthFactor * $recordFactor * 2) / 2;

        return max(3, min(30, $volume));
    }

    private function hashModulo(string $value, int $modulus): int
    {
        $unsignedHash = (int) sprintf('%u', crc32($value));

        return $unsignedHash % $modulus;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\SmsDestinationRate;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ImportSmsPricing extends Command
{
    protected $signature = 'sms:import-pricing {file?}';

    protected $description = 'Import SMS pricing by ISO country and keep the highest rate per ISO code.';

    public function handle(): int
    {
        $path = $this->argument('file') ?: storage_path('app/sms-pricing/SMSPricing.csv');
        if (!is_string($path) || trim($path) === '' || !is_file($path)) {
            $this->error('Pricing CSV file not found.');

            return self::FAILURE;
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            $this->error('Unable to open pricing CSV file.');

            return self::FAILURE;
        }

        $header = fgetcsv($handle);
        if (!is_array($header)) {
            fclose($handle);
            $this->error('The pricing CSV is empty.');

            return self::FAILURE;
        }

        $headerMap = [];
        foreach ($header as $index => $column) {
            $headerMap[trim((string) $column)] = $index;
        }

        foreach (['ISO', 'Country', 'Price / msg'] as $requiredColumn) {
            if (!array_key_exists($requiredColumn, $headerMap)) {
                fclose($handle);
                $this->error("Missing required CSV column: {$requiredColumn}");

                return self::FAILURE;
            }
        }

        $rowsParsed = 0;
        $rowsSkipped = 0;
        $grouped = [];

        while (($row = fgetcsv($handle)) !== false) {
            $rowsParsed++;

            $iso = strtoupper(trim((string) ($row[$headerMap['ISO']] ?? '')));
            if ($iso === '') {
                $rowsSkipped++;
                continue;
            }

            $countryName = trim((string) ($row[$headerMap['Country']] ?? $iso));
            $sourcePrice = (float) trim((string) ($row[$headerMap['Price / msg']] ?? '0'));

            if (!array_key_exists($iso, $grouped) || $sourcePrice > $grouped[$iso]['source_price_gbp']) {
                $grouped[$iso] = [
                    'country_name' => $countryName !== '' ? $countryName : $iso,
                    'source_price_gbp' => $sourcePrice,
                ];
            }
        }

        fclose($handle);

        $importedAt = Carbon::now();
        $upsertPayload = [];

        foreach ($grouped as $isoCode => $data) {
            $upsertPayload[] = [
                'iso_code' => $isoCode,
                'country_name' => $data['country_name'],
                'rate_pence_per_segment' => (int) round($data['source_price_gbp'] * 100),
                'source_price_gbp' => number_format((float) $data['source_price_gbp'], 6, '.', ''),
                'imported_at' => $importedAt,
                'updated_at' => $importedAt,
                'created_at' => $importedAt,
            ];
        }

        if ($upsertPayload !== []) {
            SmsDestinationRate::query()->upsert(
                $upsertPayload,
                ['iso_code'],
                ['country_name', 'rate_pence_per_segment', 'source_price_gbp', 'imported_at', 'updated_at']
            );
        }

        $this->info(sprintf(
            'SMS pricing import complete. rows_parsed=%d countries_upserted=%d rows_skipped=%d',
            $rowsParsed,
            count($upsertPayload),
            $rowsSkipped
        ));

        return self::SUCCESS;
    }
}

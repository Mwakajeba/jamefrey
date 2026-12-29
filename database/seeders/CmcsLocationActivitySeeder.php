<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Cmcs\Activity;
use App\Models\Cmcs\Location;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;

class CmcsLocationActivitySeeder extends Seeder
{
    /**
     * Seed CMCS activities, locations, and location assignments from localhost.
     */
    public function run(): void
    {
        $company = Company::query()->where('name', 'JAMEFREY COMPANY LIMITED')->first()
            ?? Company::query()->orderBy('id')->first();

        if (! $company) {
            $this->command?->error('No company found. Create the company before seeding CMCS locations.');

            return;
        }

        $branch = Branch::query()
            ->where('company_id', $company->id)
            ->where('name', 'Main Branch')
            ->first()
            ?? Branch::query()->where('company_id', $company->id)->orderBy('id')->first();

        $createdBy = User::query()->where('company_id', $company->id)->orderBy('id')->value('id');

        $activityIds = [];
        foreach ($this->activities() as $activity) {
            $record = Activity::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'code' => $activity['code'],
                ],
                [
                    'branch_id' => $branch?->id,
                    'created_by' => $createdBy,
                    'description' => $activity['description'],
                    'unit_price' => $activity['unit_price'],
                    'unit_cost' => $activity['unit_cost'],
                ]
            );
            $activityIds[$activity['code']] = $record->id;
        }

        $locationIds = [];
        foreach ($this->locations() as $name) {
            $record = Location::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'name' => $name,
                ],
                [
                    'branch_id' => $branch?->id,
                    'created_by' => $createdBy,
                ]
            );
            $locationIds[$name] = $record->id;
        }

        $sync = [];
        foreach ($this->assignments() as $assignment) {
            $locationId = $locationIds[$assignment['location']] ?? null;
            $activityId = $activityIds[$assignment['activity']] ?? null;
            if (! $locationId || ! $activityId) {
                continue;
            }
            $sync[$locationId][$activityId] = [
                'frequency_per_month' => $assignment['frequency_per_month'],
                'distance_metres' => $assignment['distance_metres'],
            ];
        }

        foreach ($sync as $locationId => $activities) {
            Location::query()->find($locationId)?->activities()->sync($activities);
        }

        $this->command?->info('Seeded '.count($activityIds).' CMCS activities, '.count($locationIds).' locations, and '.count($this->assignments()).' assignments.');
    }

    /**
     * @return list<array{code: string, description: string, unit_price: string, unit_cost: null}>
     */
    private function activities(): array
    {
        return [
            [
                'code' => '1000',
                'description' => 'Skim oil and transfer it to the designated waste oil storage tank',
                'unit_price' => '10000.00',
                'unit_cost' => null,
            ],
            [
                'code' => '1001',
                'description' => 'Remove sludge from the ditch and dispose of it in the designated skip bin',
                'unit_price' => '2000.00',
                'unit_cost' => null,
            ],
            [
                'code' => '1002',
                'description' => 'Clean the ditch/drainage and walls of the separators',
                'unit_price' => '1000.00',
                'unit_cost' => null,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function locations(): array
    {
        return [
            'LT WORKSHOP AND AUXILIARY WORKSHOP (LOT 1)',
            'LV WORKSHOP (LOT 2)',
            'REBUILD WORKSHOP (LOT 3)',
            'WASHING BAY HME (LOT 4)',
            'SMS WORKSHOP (LOT 5)',
            'NEW HME MESS OIL MANHOLE CHAMBERS (LOT 6)',
            'HME FIELD SERVICE BAY WORKSHOP AND OIL WATER SEPARATOR (LOT 7)',
            'CAPITAL DRILL (LOT 8)',
            'WELDING BAY WORKSHOP (LOT 9)',
            'LV (LME) WASHING BAY (LOT 10)',
            'INTERCEPTOR NO.2 (LOT 11.1) - PUMA',
            'OIL DRUM YARD (LOT 11.2) - PUMA',
            'WASTE OIL AREA (LOT 11.3) - PUMA',
            'TANK FARM INTERCEPTOR NO.1 (11.4) - PUMA',
            'OFFLOADING AREA INTERCEPTOR NO.2 (LOT 11.5) - PUMA',
            'EMPTY DRUM AREA (LOT 11.6) - PUMA',
            'TYRE BAY WORKSHOP (LOT 12)',
            'INFRASTRUCTURE AND PROJECT YARD (LOT 13)',
            'MCHAURU VILLAGE KITCHEN (LOT 14)',
            'MCHAURU VILLAGE LAPA (LOT 15)',
            'KASCCO YARD (LOT 16)',
            'PRO MINING YARD (LOT 17)',
            'STAR AND COMET GENERATOR BUNDS AND WASH BAY (LO 18)',
            'ORICA YARD (LOT 19)',
            'HME BIO-FARM (LOT 20)',
            'STAR AND COMET WASH BAY (LOT 21)',
            'HME FIELD SERVICE TRUCK PARKING (LOT 22)',
            'SERVICE BAY DT SICKLINE (LOT 23)',
            'MANTRAC (LOT 24)',
            'AUMS WORKSHOP (LOT 25)',
            'GGM CAR PARKING GENERAL TYRE (LOT 26)',
            'AUMS/MOOLMAN CAMP KITCHEN MESS (LOT 27)',
            'WATSILA OIL REMOVAL POINT (LOT 28)',
            'NYANKANGA PIT STATION NO.1145 (LOT 29)',
            'NUNGWE BAY GENERATOR OIL SEPARATOR (LOT 30)',
            'GPL TANK AND WATER SEPARATOR (LOT 31)',
            'PROCESS PLANT WORKSHOPS, OIL STORAGES AND INCINERATOR HOUSE (LOT 32)',
            'DTP FUEL STATION PUMA (LOT 33)',
            'BENCH STAR AND COMET (LOT 34)',
            'LV WORKSHOP STAR AND COMET (LOT 35)',
            'HME MESS DRAINAGE WALL (LOT 36)',
            'CUT 2 NYANKANGA PIT (LOT 37)',
            'SGS LAB (LOT 38)',
            'NEW NYAMULILIMA OIL WATER SEPARATOR (LOT 39)',
            'GH EMULSION BAY (ORICA TAG BOARD) (LOT 40)',
            'NEW PUMA OIL WATER SEPARATOR (LOT 41)',
            'GS NO.2 AT HME MESS (LOT 42)',
            'CAPITAL DRILL NYAMULILIMA (LOT 43)',
            'WP 114 NYAMULILIMA (LOT 44)',
            'GEITA HILL ORICA (LOT 45)',
            'NYAMULILIMA GEN SET (LOT 46)',
            'RIDGE 8 (LOT 47)',
        ];
    }

    /**
     * @return list<array{location: string, activity: string, frequency_per_month: int, distance_metres: int}>
     */
    private function assignments(): array
    {
        return [
            [
                'location' => 'LT WORKSHOP AND AUXILIARY WORKSHOP (LOT 1)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 47,
            ],
            [
                'location' => 'LT WORKSHOP AND AUXILIARY WORKSHOP (LOT 1)',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 47,
            ],
            [
                'location' => 'LT WORKSHOP AND AUXILIARY WORKSHOP (LOT 1)',
                'activity' => '1002',
                'frequency_per_month' => 4,
                'distance_metres' => 47,
            ],
            [
                'location' => 'LV WORKSHOP (LOT 2)',
                'activity' => '1000',
                'frequency_per_month' => 7,
                'distance_metres' => 126,
            ],
            [
                'location' => 'LV WORKSHOP (LOT 2)',
                'activity' => '1001',
                'frequency_per_month' => 0,
                'distance_metres' => 126,
            ],
            [
                'location' => 'LV WORKSHOP (LOT 2)',
                'activity' => '1002',
                'frequency_per_month' => 0,
                'distance_metres' => 126,
            ],
            [
                'location' => 'REBUILD WORKSHOP (LOT 3)',
                'activity' => '1000',
                'frequency_per_month' => 8,
                'distance_metres' => 137,
            ],
            [
                'location' => 'REBUILD WORKSHOP (LOT 3)',
                'activity' => '1001',
                'frequency_per_month' => 5,
                'distance_metres' => 137,
            ],
            [
                'location' => 'REBUILD WORKSHOP (LOT 3)',
                'activity' => '1002',
                'frequency_per_month' => 4,
                'distance_metres' => 137,
            ],
            [
                'location' => 'WASHING BAY HME (LOT 4)',
                'activity' => '1000',
                'frequency_per_month' => 8,
                'distance_metres' => 427,
            ],
            [
                'location' => 'WASHING BAY HME (LOT 4)',
                'activity' => '1001',
                'frequency_per_month' => 8,
                'distance_metres' => 427,
            ],
            [
                'location' => 'WASHING BAY HME (LOT 4)',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 427,
            ],
            [
                'location' => 'SMS WORKSHOP (LOT 5)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 173,
            ],
            [
                'location' => 'SMS WORKSHOP (LOT 5)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 173,
            ],
            [
                'location' => 'NEW HME MESS OIL MANHOLE CHAMBERS (LOT 6)',
                'activity' => '1000',
                'frequency_per_month' => 9,
                'distance_metres' => 620,
            ],
            [
                'location' => 'NEW HME MESS OIL MANHOLE CHAMBERS (LOT 6)',
                'activity' => '1001',
                'frequency_per_month' => 9,
                'distance_metres' => 620,
            ],
            [
                'location' => 'NEW HME MESS OIL MANHOLE CHAMBERS (LOT 6)',
                'activity' => '1002',
                'frequency_per_month' => 9,
                'distance_metres' => 620,
            ],
            [
                'location' => 'HME FIELD SERVICE BAY WORKSHOP AND OIL WATER SEPARATOR (LOT 7)',
                'activity' => '1000',
                'frequency_per_month' => 9,
                'distance_metres' => 460,
            ],
            [
                'location' => 'HME FIELD SERVICE BAY WORKSHOP AND OIL WATER SEPARATOR (LOT 7)',
                'activity' => '1001',
                'frequency_per_month' => 9,
                'distance_metres' => 460,
            ],
            [
                'location' => 'HME FIELD SERVICE BAY WORKSHOP AND OIL WATER SEPARATOR (LOT 7)',
                'activity' => '1002',
                'frequency_per_month' => 13,
                'distance_metres' => 460,
            ],
            [
                'location' => 'CAPITAL DRILL (LOT 8)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 370,
            ],
            [
                'location' => 'CAPITAL DRILL (LOT 8)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 370,
            ],
            [
                'location' => 'CAPITAL DRILL (LOT 8)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 370,
            ],
            [
                'location' => 'WELDING BAY WORKSHOP (LOT 9)',
                'activity' => '1000',
                'frequency_per_month' => 9,
                'distance_metres' => 304,
            ],
            [
                'location' => 'WELDING BAY WORKSHOP (LOT 9)',
                'activity' => '1001',
                'frequency_per_month' => 9,
                'distance_metres' => 304,
            ],
            [
                'location' => 'WELDING BAY WORKSHOP (LOT 9)',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 304,
            ],
            [
                'location' => 'LV (LME) WASHING BAY (LOT 10)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 97,
            ],
            [
                'location' => 'LV (LME) WASHING BAY (LOT 10)',
                'activity' => '1001',
                'frequency_per_month' => 4,
                'distance_metres' => 97,
            ],
            [
                'location' => 'LV (LME) WASHING BAY (LOT 10)',
                'activity' => '1002',
                'frequency_per_month' => 8,
                'distance_metres' => 97,
            ],
            [
                'location' => 'INTERCEPTOR NO.2 (LOT 11.1) - PUMA',
                'activity' => '1000',
                'frequency_per_month' => 5,
                'distance_metres' => 92,
            ],
            [
                'location' => 'INTERCEPTOR NO.2 (LOT 11.1) - PUMA',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 92,
            ],
            [
                'location' => 'INTERCEPTOR NO.2 (LOT 11.1) - PUMA',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 92,
            ],
            [
                'location' => 'OIL DRUM YARD (LOT 11.2) - PUMA',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 95,
            ],
            [
                'location' => 'WASTE OIL AREA (LOT 11.3) - PUMA',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 93,
            ],
            [
                'location' => 'TANK FARM INTERCEPTOR NO.1 (11.4) - PUMA',
                'activity' => '1000',
                'frequency_per_month' => 5,
                'distance_metres' => 93,
            ],
            [
                'location' => 'TANK FARM INTERCEPTOR NO.1 (11.4) - PUMA',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 93,
            ],
            [
                'location' => 'TANK FARM INTERCEPTOR NO.1 (11.4) - PUMA',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 93,
            ],
            [
                'location' => 'OFFLOADING AREA INTERCEPTOR NO.2 (LOT 11.5) - PUMA',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 81,
            ],
            [
                'location' => 'OFFLOADING AREA INTERCEPTOR NO.2 (LOT 11.5) - PUMA',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 81,
            ],
            [
                'location' => 'OFFLOADING AREA INTERCEPTOR NO.2 (LOT 11.5) - PUMA',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 81,
            ],
            [
                'location' => 'EMPTY DRUM AREA (LOT 11.6) - PUMA',
                'activity' => '1002',
                'frequency_per_month' => 4,
                'distance_metres' => 89,
            ],
            [
                'location' => 'TYRE BAY WORKSHOP (LOT 12)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 296,
            ],
            [
                'location' => 'TYRE BAY WORKSHOP (LOT 12)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 296,
            ],
            [
                'location' => 'TYRE BAY WORKSHOP (LOT 12)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 296,
            ],
            [
                'location' => 'INFRASTRUCTURE AND PROJECT YARD (LOT 13)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 310,
            ],
            [
                'location' => 'INFRASTRUCTURE AND PROJECT YARD (LOT 13)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 310,
            ],
            [
                'location' => 'INFRASTRUCTURE AND PROJECT YARD (LOT 13)',
                'activity' => '1002',
                'frequency_per_month' => 1,
                'distance_metres' => 310,
            ],
            [
                'location' => 'MCHAURU VILLAGE KITCHEN (LOT 14)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 4225,
            ],
            [
                'location' => 'MCHAURU VILLAGE KITCHEN (LOT 14)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 4225,
            ],
            [
                'location' => 'MCHAURU VILLAGE KITCHEN (LOT 14)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 4225,
            ],
            [
                'location' => 'MCHAURU VILLAGE LAPA (LOT 15)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 4795,
            ],
            [
                'location' => 'MCHAURU VILLAGE LAPA (LOT 15)',
                'activity' => '1001',
                'frequency_per_month' => 4,
                'distance_metres' => 4795,
            ],
            [
                'location' => 'MCHAURU VILLAGE LAPA (LOT 15)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 4795,
            ],
            [
                'location' => 'KASCCO YARD (LOT 16)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 189,
            ],
            [
                'location' => 'KASCCO YARD (LOT 16)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 189,
            ],
            [
                'location' => 'KASCCO YARD (LOT 16)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 189,
            ],
            [
                'location' => 'PRO MINING YARD (LOT 17)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 704,
            ],
            [
                'location' => 'PRO MINING YARD (LOT 17)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 704,
            ],
            [
                'location' => 'PRO MINING YARD (LOT 17)',
                'activity' => '1002',
                'frequency_per_month' => 1,
                'distance_metres' => 704,
            ],
            [
                'location' => 'STAR AND COMET GENERATOR BUNDS AND WASH BAY (LO 18)',
                'activity' => '1000',
                'frequency_per_month' => 8,
                'distance_metres' => 13566,
            ],
            [
                'location' => 'STAR AND COMET GENERATOR BUNDS AND WASH BAY (LO 18)',
                'activity' => '1001',
                'frequency_per_month' => 8,
                'distance_metres' => 13566,
            ],
            [
                'location' => 'STAR AND COMET GENERATOR BUNDS AND WASH BAY (LO 18)',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 13566,
            ],
            [
                'location' => 'ORICA YARD (LOT 19)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 629,
            ],
            [
                'location' => 'ORICA YARD (LOT 19)',
                'activity' => '1001',
                'frequency_per_month' => 4,
                'distance_metres' => 629,
            ],
            [
                'location' => 'ORICA YARD (LOT 19)',
                'activity' => '1002',
                'frequency_per_month' => 4,
                'distance_metres' => 629,
            ],
            [
                'location' => 'HME BIO-FARM (LOT 20)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 705,
            ],
            [
                'location' => 'HME BIO-FARM (LOT 20)',
                'activity' => '1001',
                'frequency_per_month' => 4,
                'distance_metres' => 705,
            ],
            [
                'location' => 'STAR AND COMET WASH BAY (LOT 21)',
                'activity' => '1000',
                'frequency_per_month' => 9,
                'distance_metres' => 17493,
            ],
            [
                'location' => 'STAR AND COMET WASH BAY (LOT 21)',
                'activity' => '1001',
                'frequency_per_month' => 7,
                'distance_metres' => 17493,
            ],
            [
                'location' => 'STAR AND COMET WASH BAY (LOT 21)',
                'activity' => '1002',
                'frequency_per_month' => 7,
                'distance_metres' => 17493,
            ],
            [
                'location' => 'HME FIELD SERVICE TRUCK PARKING (LOT 22)',
                'activity' => '1000',
                'frequency_per_month' => 9,
                'distance_metres' => 1114,
            ],
            [
                'location' => 'HME FIELD SERVICE TRUCK PARKING (LOT 22)',
                'activity' => '1002',
                'frequency_per_month' => 9,
                'distance_metres' => 1114,
            ],
            [
                'location' => 'SERVICE BAY DT SICKLINE (LOT 23)',
                'activity' => '1000',
                'frequency_per_month' => 19,
                'distance_metres' => 928,
            ],
            [
                'location' => 'SERVICE BAY DT SICKLINE (LOT 23)',
                'activity' => '1001',
                'frequency_per_month' => 13,
                'distance_metres' => 928,
            ],
            [
                'location' => 'SERVICE BAY DT SICKLINE (LOT 23)',
                'activity' => '1002',
                'frequency_per_month' => 19,
                'distance_metres' => 928,
            ],
            [
                'location' => 'MANTRAC (LOT 24)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 321,
            ],
            [
                'location' => 'AUMS WORKSHOP (LOT 25)',
                'activity' => '1000',
                'frequency_per_month' => 5,
                'distance_metres' => 506,
            ],
            [
                'location' => 'AUMS WORKSHOP (LOT 25)',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 506,
            ],
            [
                'location' => 'AUMS WORKSHOP (LOT 25)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 506,
            ],
            [
                'location' => 'GGM CAR PARKING GENERAL TYRE (LOT 26)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 3582,
            ],
            [
                'location' => 'AUMS/MOOLMAN CAMP KITCHEN MESS (LOT 27)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 2253,
            ],
            [
                'location' => 'AUMS/MOOLMAN CAMP KITCHEN MESS (LOT 27)',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 2253,
            ],
            [
                'location' => 'AUMS/MOOLMAN CAMP KITCHEN MESS (LOT 27)',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 2253,
            ],
            [
                'location' => 'WATSILA OIL REMOVAL POINT (LOT 28)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 260,
            ],
            [
                'location' => 'WATSILA OIL REMOVAL POINT (LOT 28)',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 260,
            ],
            [
                'location' => 'WATSILA OIL REMOVAL POINT (LOT 28)',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 260,
            ],
            [
                'location' => 'NYANKANGA PIT STATION NO.1145 (LOT 29)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 2217,
            ],
            [
                'location' => 'NUNGWE BAY GENERATOR OIL SEPARATOR (LOT 30)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 24330,
            ],
            [
                'location' => 'NUNGWE BAY GENERATOR OIL SEPARATOR (LOT 30)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 24330,
            ],
            [
                'location' => 'NUNGWE BAY GENERATOR OIL SEPARATOR (LOT 30)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 24330,
            ],
            [
                'location' => 'GPL TANK AND WATER SEPARATOR (LOT 31)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 2307,
            ],
            [
                'location' => 'GPL TANK AND WATER SEPARATOR (LOT 31)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 2307,
            ],
            [
                'location' => 'GPL TANK AND WATER SEPARATOR (LOT 31)',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 2307,
            ],
            [
                'location' => 'PROCESS PLANT WORKSHOPS, OIL STORAGES AND INCINERATOR HOUSE (LOT 32)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 667,
            ],
            [
                'location' => 'PROCESS PLANT WORKSHOPS, OIL STORAGES AND INCINERATOR HOUSE (LOT 32)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 667,
            ],
            [
                'location' => 'PROCESS PLANT WORKSHOPS, OIL STORAGES AND INCINERATOR HOUSE (LOT 32)',
                'activity' => '1002',
                'frequency_per_month' => 1,
                'distance_metres' => 667,
            ],
            [
                'location' => 'DTP FUEL STATION PUMA (LOT 33)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 68,
            ],
            [
                'location' => 'DTP FUEL STATION PUMA (LOT 33)',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 68,
            ],
            [
                'location' => 'BENCH STAR AND COMET (LOT 34)',
                'activity' => '1000',
                'frequency_per_month' => 4,
                'distance_metres' => 20072,
            ],
            [
                'location' => 'BENCH STAR AND COMET (LOT 34)',
                'activity' => '1002',
                'frequency_per_month' => 4,
                'distance_metres' => 20072,
            ],
            [
                'location' => 'LV WORKSHOP STAR AND COMET (LOT 35)',
                'activity' => '1000',
                'frequency_per_month' => 8,
                'distance_metres' => 19566,
            ],
            [
                'location' => 'LV WORKSHOP STAR AND COMET (LOT 35)',
                'activity' => '1001',
                'frequency_per_month' => 3,
                'distance_metres' => 19566,
            ],
            [
                'location' => 'LV WORKSHOP STAR AND COMET (LOT 35)',
                'activity' => '1002',
                'frequency_per_month' => 6,
                'distance_metres' => 19566,
            ],
            [
                'location' => 'HME MESS DRAINAGE WALL (LOT 36)',
                'activity' => '1002',
                'frequency_per_month' => 5,
                'distance_metres' => 628,
            ],
            [
                'location' => 'CUT 2 NYANKANGA PIT (LOT 37)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 5715,
            ],
            [
                'location' => 'CUT 2 NYANKANGA PIT (LOT 37)',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 5715,
            ],
            [
                'location' => 'SGS LAB (LOT 38)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 715,
            ],
            [
                'location' => 'SGS LAB (LOT 38)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 715,
            ],
            [
                'location' => 'NEW NYAMULILIMA OIL WATER SEPARATOR (LOT 39)',
                'activity' => '1000',
                'frequency_per_month' => 7,
                'distance_metres' => 17246,
            ],
            [
                'location' => 'NEW NYAMULILIMA OIL WATER SEPARATOR (LOT 39)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 17246,
            ],
            [
                'location' => 'NEW NYAMULILIMA OIL WATER SEPARATOR (LOT 39)',
                'activity' => '1002',
                'frequency_per_month' => 10,
                'distance_metres' => 17246,
            ],
            [
                'location' => 'GH EMULSION BAY (ORICA TAG BOARD) (LOT 40)',
                'activity' => '1000',
                'frequency_per_month' => 2,
                'distance_metres' => 744,
            ],
            [
                'location' => 'GH EMULSION BAY (ORICA TAG BOARD) (LOT 40)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 744,
            ],
            [
                'location' => 'GH EMULSION BAY (ORICA TAG BOARD) (LOT 40)',
                'activity' => '1002',
                'frequency_per_month' => 2,
                'distance_metres' => 744,
            ],
            [
                'location' => 'NEW PUMA OIL WATER SEPARATOR (LOT 41)',
                'activity' => '1000',
                'frequency_per_month' => 3,
                'distance_metres' => 94,
            ],
            [
                'location' => 'NEW PUMA OIL WATER SEPARATOR (LOT 41)',
                'activity' => '1002',
                'frequency_per_month' => 3,
                'distance_metres' => 94,
            ],
            [
                'location' => 'GS NO.2 AT HME MESS (LOT 42)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 620,
            ],
            [
                'location' => 'GS NO.2 AT HME MESS (LOT 42)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 620,
            ],
            [
                'location' => 'CAPITAL DRILL NYAMULILIMA (LOT 43)',
                'activity' => '1000',
                'frequency_per_month' => 10,
                'distance_metres' => 22330,
            ],
            [
                'location' => 'CAPITAL DRILL NYAMULILIMA (LOT 43)',
                'activity' => '1001',
                'frequency_per_month' => 2,
                'distance_metres' => 22330,
            ],
            [
                'location' => 'CAPITAL DRILL NYAMULILIMA (LOT 43)',
                'activity' => '1002',
                'frequency_per_month' => 1,
                'distance_metres' => 22330,
            ],
            [
                'location' => 'WP 114 NYAMULILIMA (LOT 44)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 1755,
            ],
            [
                'location' => 'GEITA HILL ORICA (LOT 45)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 1755,
            ],
            [
                'location' => 'NYAMULILIMA GEN SET (LOT 46)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 22645,
            ],
            [
                'location' => 'NYAMULILIMA GEN SET (LOT 46)',
                'activity' => '1001',
                'frequency_per_month' => 1,
                'distance_metres' => 22645,
            ],
            [
                'location' => 'RIDGE 8 (LOT 47)',
                'activity' => '1000',
                'frequency_per_month' => 1,
                'distance_metres' => 20385,
            ],
        ];
    }
}
